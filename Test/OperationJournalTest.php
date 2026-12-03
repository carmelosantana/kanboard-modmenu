<?php

use Kanboard\Plugin\ModMenu\Exception\ModMenuException;
use Kanboard\Plugin\ModMenu\Model\JournalDamaged;
use Kanboard\Plugin\ModMenu\Model\OperationJournal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pimple\Container;

class OperationJournalTest extends TestCase
{
    private const ID = '0123456789abcdef';
    private const LOCKS = ['Legacy', 'Successor'];
    private const REMOVE = ['op' => 'remove_copy', 'name' => 'Successor', 'role' => 'disabled', 'activated' => false];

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
            ['op' => 'restore_previous', 'name' => 'Successor', 'parked' => null],
            ['op' => 'move', 'name' => 'Legacy', 'from' => 'disabled', 'to' => 'active'],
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

    /** @dataProvider hostileRecords */
    #[DataProvider('hostileRecords')]
    public function testLoadRejectsHostileRecords(string $id, string $json): void
    {
        // Mutations: drop a schema, name, id or role check and its fixture loads.
        mkdir($this->dir, 0700);
        $file = $this->dir.'/'.$id.'.json';
        file_put_contents($file, $json);
        chmod($file, 0600);

        $this->expectException(JournalDamaged::class);
        OperationJournal::load($this->dir, $id);
    }

    public static function hostileRecords(): iterable
    {
        $id = self::ID;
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

        $badSteps = [
            'unknown op' => ['op' => 'delete'],
            'absolute op' => ['op' => '/tmp/foreign'],
            'relative plugin path' => ['name' => '../x'] + self::REMOVE,
            'absolute plugin path' => ['name' => '/tmp/foreign'] + self::REMOVE,
            'absolute role' => ['role' => '/tmp'] + self::REMOVE,
            'unknown role' => ['role' => 'other'] + self::REMOVE,
            'active rmdir' => ['op' => 'rmdir_if_empty', 'role' => 'active'],
            'extra field' => self::REMOVE + ['path' => '/tmp/foreign'],
            'missing field' => ['op' => 'remove_copy', 'role' => 'disabled', 'name' => 'Successor'],
            'non-boolean activated' => ['activated' => 0] + self::REMOVE,
            'absolute activated' => ['activated' => '/tmp/foreign'] + self::REMOVE,
            'absolute move source' => ['op' => 'move', 'name' => 'Legacy', 'from' => '/tmp', 'to' => 'active'],
            'absolute move destination' => ['op' => 'move', 'name' => 'Legacy', 'from' => 'active', 'to' => '/tmp'],
            'absolute parked id' => ['op' => 'restore_previous', 'name' => 'Successor', 'parked' => '/tmp/foreign'],
            'short parked id' => ['op' => 'restore_previous', 'name' => 'Successor', 'parked' => 'abcd'],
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
