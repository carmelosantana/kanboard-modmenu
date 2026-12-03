<?php

use Kanboard\Plugin\ModMenu\Exception\JournalDamaged;
use Kanboard\Plugin\ModMenu\Exception\ModMenuException;
use Kanboard\Plugin\ModMenu\Model\OperationJournal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pimple\Container;

class OperationJournalTest extends TestCase
{
    private const ID = '0123456789abcdef';
    private const LOCKS = ['Legacy', 'Successor'];
    private const REMOVE = ['op' => 'remove_copy', 'name' => 'Successor', 'role' => 'disabled', 'activated' => false];
    private const COMMIT = ['op' => 'commit'];

    private string $root;
    private string $dir;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/modmenu-journal-'.bin2hex(random_bytes(8));
        $this->dir = $this->root.'/journal';
        mkdir($this->root, 0700);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->dir)) {
            foreach (new FilesystemIterator($this->dir) as $entry) {
                unlink($entry->getPathname());
            }
            rmdir($this->dir);
        }
        rmdir($this->root);
    }

    public function testJournalDamagedCanBeAutoloaded(): void
    {
        // Mutation: declare the exception in the journal model instead of its own file.
        $this->assertInstanceOf(ModMenuException::class, new JournalDamaged());
    }

    public function testRecordsSurviveAReload(): void
    {
        // Mutations: omit a write on record/update, or omit the unlink on close.
        $container = new Container(['modMenuPrivateStateDir' => $this->root]);
        $this->assertSame($this->dir, OperationJournal::defaultDir($container));
        $this->assertSame([], OperationJournal::pending($this->dir));

        $journal = OperationJournal::begin($this->dir, self::LOCKS);
        $ids = OperationJournal::pending($this->dir);
        $this->assertCount(1, $ids);
        [$id] = $ids;
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{16}\z/', $id);
        $this->assertJsonStringEqualsJsonString(
            self::document($id, []),
            file_get_contents($this->dir.'/'.$id.'.json')
        );

        $steps = [
            ['op' => 'rmdir_if_empty', 'role' => 'disabled'],
            self::REMOVE,
            ['op' => 'restore_previous', 'name' => 'Successor', 'parked' => 'fedcba9876543210'],
            ['op' => 'move', 'name' => 'Legacy', 'from' => 'disabled', 'to' => 'active', 'aside' => 'fedcba9876543210'],
            ['op' => 'move', 'name' => 'Successor', 'from' => 'active', 'to' => 'disabled', 'aside' => '0123456789abcdef'],
            ['op' => 'finalize', 'name' => 'Successor', 'version' => '1.2.3-rc.1+meta'],
        ];
        foreach ($steps as $step) {
            $journal->record($step);
        }

        $reloaded = OperationJournal::load($this->dir, $id);
        $this->assertSame(self::LOCKS, $reloaded->locks);
        $this->assertSame($steps, $reloaded->steps());

        $steps[1]['activated'] = true;
        $reloaded->update(1, $steps[1]);
        $this->assertSame($steps, $reloaded->steps());
        $this->assertSame($steps, OperationJournal::load($this->dir, $id)->steps());

        $reloaded->close();
        $this->assertFileDoesNotExist($this->dir.'/'.$id.'.json');
        $this->assertSame([], OperationJournal::pending($this->dir));
    }

    public function testWriteIsAtomic(): void
    {
        // Mutation: write directly to .json instead of replacing it with .tmp.
        $journal = OperationJournal::begin($this->dir, self::LOCKS);
        [$id] = OperationJournal::pending($this->dir);
        $file = $this->dir.'/'.$id.'.json';
        $old = fopen($file, 'rb');
        try {
            $journal->record(self::REMOVE);
            $this->assertJsonStringEqualsJsonString(self::document($id, []), stream_get_contents($old));
        } finally {
            fclose($old);
        }

        file_put_contents($file.'.tmp', '{');
        $this->assertSame([$id], OperationJournal::pending($this->dir));
        $this->assertSame([self::REMOVE], OperationJournal::load($this->dir, $id)->steps());
    }

    /** @dataProvider commitRecords */
    #[DataProvider('commitRecords')]
    public function testIsCommitted(array $steps, bool $committed): void
    {
        $journal = OperationJournal::begin($this->dir, self::LOCKS);
        [$id] = OperationJournal::pending($this->dir);
        foreach ($steps as $step) {
            $journal->record($step);
        }
        $this->assertSame($committed, $journal->isCommitted());
        $this->assertSame($committed, OperationJournal::load($this->dir, $id)->isCommitted());
    }

    public static function commitRecords(): iterable
    {
        yield 'empty journal' => [[], false];
        yield 'undo only' => [[self::REMOVE], false];
        yield 'commit only' => [[self::COMMIT], true];
        yield 'commit after undo' => [[self::REMOVE, self::COMMIT], true];
    }

    /** @dataProvider hostileRecords */
    #[DataProvider('hostileRecords')]
    public function testLoadRejectsHostileRecords(string $id, ?string $json, int $mode = 0600): void
    {
        // Mutations: drop a schema, name, lock, id, role or file mode check and its fixture loads.
        mkdir($this->dir, 0700);
        if ($json !== null) {
            $file = $this->dir.'/'.$id.'.json';
            file_put_contents($file, $json);
            chmod($file, $mode);
        }

        $this->expectException(JournalDamaged::class);
        OperationJournal::load($this->dir, $id);
    }

    public static function hostileRecords(): iterable
    {
        $id = self::ID;
        yield 'missing file' => [$id, null];
        yield 'group and world readable file' => [$id, self::document($id, []), 0644];
        yield 'owner read-only file' => [$id, self::document($id, []), 0400];
        yield 'bad JSON' => [$id, '{'];
        yield 'wrong schema version' => [$id, self::document($id, [], ['v' => 2])];
        yield 'string schema version' => [$id, self::document($id, [], ['v' => '1'])];
        yield 'unknown document field' => [$id, self::document($id, [], ['url' => '/tmp/foreign'])];
        yield 'non-hex filename' => ['nonhex', self::document('nonhex', [])];
        yield 'absolute document id' => [$id, self::document('/tmp/foreign', [])];
        yield 'mismatched id' => [$id, self::document('fedcba9876543210', [])];
        yield 'object instead of step list' => [$id, self::document($id, [], ['steps' => (object) []])];
        yield 'object instead of lock list' => [$id, self::document($id, [], ['locks' => (object) ['0' => 'Legacy']])];
        yield 'absolute lock name' => [$id, self::document($id, [], ['locks' => ['/tmp/foreign']])];
        yield 'numeric lock name' => [$id, self::document($id, [], ['locks' => [123]])];
        yield 'empty lock list' => [$id, self::document($id, [], ['locks' => []])];
        yield 'empty lock name' => [$id, self::document($id, [], ['locks' => ['']])];
        yield 'duplicate lock name' => [$id, self::document($id, [], ['locks' => ['Legacy', 'Legacy']])];
        yield 'duplicate lock name with different case' => [$id, self::document($id, [], ['locks' => ['Legacy', 'legacy']])];
        yield 'commit before undo' => [$id, self::document($id, [self::COMMIT, self::REMOVE])];
        yield 'two commits' => [$id, self::document($id, [self::COMMIT, self::COMMIT])];

        $badSteps = [
            'unknown op' => ['op' => 'delete'],
            'absolute op' => ['op' => '/tmp/foreign'],
            'relative plugin path' => ['name' => '../x'] + self::REMOVE,
            'absolute plugin path' => ['name' => '/tmp/foreign'] + self::REMOVE,
            'absolute role' => ['role' => '/tmp'] + self::REMOVE,
            'unknown role' => ['role' => 'other'] + self::REMOVE,
            'active rmdir' => ['op' => 'rmdir_if_empty', 'role' => 'active'],
            'active remove' => ['role' => 'active'] + self::REMOVE,
            'remove ModMenu' => ['name' => 'ModMenu'] + self::REMOVE,
            'restore ModMenu' => ['op' => 'restore_previous', 'name' => 'modMENU', 'parked' => $id],
            'finalize ModMenu' => ['op' => 'finalize', 'name' => 'modMENU', 'version' => '1.0.0'],
            'repair swap for ModMenu' => ['op' => 'repair_swap', 'name' => 'modMENU'],
            'repair swap with a path in the name' => ['op' => 'repair_swap', 'name' => '../Successor'],
            'repair swap with an extra field' => ['op' => 'repair_swap', 'name' => 'Successor', 'version' => '1.0.0'],
            'disable ModMenu' => ['op' => 'move', 'name' => 'modMENU', 'from' => 'active', 'to' => 'disabled', 'aside' => $id],
            'extra field' => self::REMOVE + ['path' => '/tmp/foreign'],
            'missing field' => ['op' => 'remove_copy', 'role' => 'disabled', 'name' => 'Successor'],
            'non-boolean activated' => ['activated' => 0] + self::REMOVE,
            'absolute activated' => ['activated' => '/tmp/foreign'] + self::REMOVE,
            'absolute move source' => ['op' => 'move', 'name' => 'Legacy', 'from' => '/tmp', 'to' => 'active', 'aside' => $id],
            'absolute move destination' => ['op' => 'move', 'name' => 'Legacy', 'from' => 'active', 'to' => '/tmp', 'aside' => $id],
            'missing aside id' => ['op' => 'move', 'name' => 'Legacy', 'from' => 'active', 'to' => 'disabled'],
            'absolute aside id' => ['op' => 'move', 'name' => 'Legacy', 'from' => 'active', 'to' => 'disabled', 'aside' => '/tmp/foreign'],
            'short aside id' => ['op' => 'move', 'name' => 'Legacy', 'from' => 'active', 'to' => 'disabled', 'aside' => 'abcd'],
            'null aside id' => ['op' => 'move', 'name' => 'Legacy', 'from' => 'active', 'to' => 'disabled', 'aside' => null],
            'non-boolean new copy' => ['op' => 'move', 'name' => 'Legacy', 'from' => 'active', 'to' => 'disabled', 'aside' => $id, 'new_copy' => 1],
            'new copy restoring active' => ['op' => 'move', 'name' => 'Legacy', 'from' => 'disabled', 'to' => 'active', 'aside' => $id, 'new_copy' => true],
            'absolute parked id' => ['op' => 'restore_previous', 'name' => 'Successor', 'parked' => '/tmp/foreign'],
            'short parked id' => ['op' => 'restore_previous', 'name' => 'Successor', 'parked' => 'abcd'],
            'null parked id' => ['op' => 'restore_previous', 'name' => 'Successor', 'parked' => null],
            'missing parked id' => ['op' => 'restore_previous', 'name' => 'Successor'],
            'extra commit field' => self::COMMIT + ['name' => 'Successor'],
            'absolute version' => ['op' => 'finalize', 'name' => 'Successor', 'version' => '/tmp/foreign'],
            'long version' => ['op' => 'finalize', 'name' => 'Successor', 'version' => str_repeat('1', 33)],
        ];
        foreach ($badSteps as $name => $step) {
            yield $name => [$id, self::document($id, [$step])];
        }
    }

    public function testInvalidInputDoesNotChangeTheJournal(): void
    {
        // Mutations: skip validation before writing or let update add a step.
        $this->assertRejected(fn () => OperationJournal::begin($this->dir, ['/tmp/foreign']));
        $this->assertSame([], OperationJournal::pending($this->dir));

        $journal = OperationJournal::begin($this->dir, self::LOCKS);
        [$id] = OperationJournal::pending($this->dir);
        $journal->record(self::REMOVE);
        $this->assertRejected(fn () => $journal->record(['role' => '/tmp'] + self::REMOVE));
        $this->assertRejected(fn () => $journal->update(1, self::REMOVE));
        $this->assertRejected(fn () => $journal->update(0, ['path' => '/tmp'] + self::REMOVE));
        $this->assertSame([self::REMOVE], $journal->steps());
        $this->assertSame([self::REMOVE], OperationJournal::load($this->dir, $id)->steps());
    }

    public function testCommitSealsJournalWrites(): void
    {
        $journal = OperationJournal::begin($this->dir, self::LOCKS);
        [$id] = OperationJournal::pending($this->dir);
        $journal->record(self::REMOVE);
        $this->assertRejected(fn () => $journal->update(0, self::COMMIT));
        $journal->record(self::COMMIT);
        $this->assertRejected(fn () => $journal->record(self::REMOVE));
        $this->assertRejected(fn () => $journal->record(self::COMMIT));
        $this->assertRejected(fn () => $journal->update(0, self::COMMIT));
        $this->assertRejected(fn () => $journal->update(1, self::REMOVE));
        $this->assertSame([self::REMOVE, self::COMMIT], OperationJournal::load($this->dir, $id)->steps());
    }

    public function testFilesAreOwnerOnly(): void
    {
        // Mutation: use the caller's permissive umask to write the directory or file.
        $mask = umask(0000);
        try {
            $journal = OperationJournal::begin($this->dir, self::LOCKS);
            $this->assertSame(0700, fileperms($this->dir) & 0777);
            [$id] = OperationJournal::pending($this->dir);
            $file = $this->dir.'/'.$id.'.json';
            $this->assertSame(0600, fileperms($file) & 0777);
            $journal->record(self::REMOVE);
            clearstatcache(true, $file);
            $this->assertSame(0600, fileperms($file) & 0777);
        } finally {
            umask($mask);
        }
    }

    public function testCloseReportsAnUnlinkFailure(): void
    {
        // Mutation: ignore a failed unlink and report success.
        $journal = OperationJournal::begin($this->dir, self::LOCKS);
        [$id] = OperationJournal::pending($this->dir);
        $path = $this->dir.'/'.$id.'.json';
        unlink($path);
        mkdir($path, 0700);

        try {
            $this->expectException(ModMenuException::class);
            $this->expectExceptionMessage('ModMenu could not close its operation journal.');
            $journal->close();
        } finally {
            rmdir($path);
        }
    }

    private static function document(string $id, array $steps, array $overrides = []): string
    {
        return json_encode($overrides + ['v' => 1, 'id' => $id, 'locks' => self::LOCKS, 'steps' => $steps], JSON_THROW_ON_ERROR);
    }

    private function assertRejected(callable $write): void
    {
        try {
            $write();
            $this->fail('Invalid journal write was accepted');
        } catch (ModMenuException $e) {
            $this->assertInstanceOf(ModMenuException::class, $e);
        }
    }
}
