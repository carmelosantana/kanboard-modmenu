<?php

namespace Kanboard\Plugin\ModMenu\Model;

use FilesystemIterator;
use Kanboard\Plugin\ModMenu\Exception\JournalDamaged;
use Kanboard\Plugin\ModMenu\Exception\ModMenuException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pimple\Container;
use Throwable;

function link(string $target, string $link): bool
{
    return OperationJournalTest::$failLink ? false : \link($target, $link);
}

function usleep(int $microseconds): void
{
    if (OperationJournalTest::$onKeyRetry !== null) {
        (OperationJournalTest::$onKeyRetry)();
    }
    \usleep($microseconds);
}

function fsync($handle): bool
{
    $path = stream_get_meta_data($handle)['uri'];
    if ($path === OperationJournalTest::$failSyncFor) {
        return false;
    }
    $synced = \fsync($handle);
    if (OperationJournalTest::$afterSync !== null) {
        (OperationJournalTest::$afterSync)($path);
    }
    return $synced;
}

function fopen(string $path, string $mode, ...$args)
{
    if (OperationJournalTest::$beforeOpen !== null) {
        (OperationJournalTest::$beforeOpen)($path, $mode);
    }
    return \fopen($path, $mode, ...$args);
}

class OperationJournalTest extends TestCase
{
    private const FIXTURE_KEY = '0123456789abcdef0123456789abcdef';
    private const KEY_GUARD = "<?php exit; ?>\n";
    private const TOMBSTONE = self::KEY_GUARD.'xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx';
    private const ID = '0123456789abcdef';
    private const NONCE = '0123456789abcdef0123456789abcdef';
    private const LOCKS = ['Legacy', 'Successor'];
    private const REMOVE = ['op' => 'remove_copy', 'name' => 'Successor', 'role' => 'disabled', 'activated' => false];
    private const COMMIT = ['op' => 'commit'];

    private string $root;
    private string $dir;
    private string $keyFile;

    public static bool $failLink = false;
    public static ?\Closure $onKeyRetry = null;
    public static ?\Closure $afterSync = null;
    public static ?string $failSyncFor = null;
    public static ?\Closure $beforeOpen = null;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/modmenu-journal-'.bin2hex(random_bytes(8));
        $this->dir = $this->root.'/journal';
        $this->keyFile = $this->root.'/.modmenu-journal-key.php';
        mkdir($this->root, 0700);
    }

    protected function tearDown(): void
    {
        self::$failLink = false;
        self::$onKeyRetry = null;
        self::$afterSync = null;
        self::$failSyncFor = null;
        self::$beforeOpen = null;
        if (is_dir($this->dir)) {
            foreach (new FilesystemIterator($this->dir) as $entry) {
                unlink($entry->getPathname());
            }
            rmdir($this->dir);
        }
        foreach (new FilesystemIterator($this->root) as $entry) {
            unlink($entry->getPathname());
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

        $journal = OperationJournal::begin($this->dir, self::LOCKS, $this->keyFile);
        $ids = OperationJournal::pending($this->dir);
        $this->assertCount(1, $ids);
        [$id] = $ids;
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{16}\z/', $id);
        $this->assertJsonStringEqualsJsonString(
            self::document($id, [], key: $this->readFixtureKey(), nonce: $this->readFixtureNonce($id)),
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

        $reloaded = OperationJournal::load($this->dir, $id, $this->keyFile);
        $this->assertSame(self::LOCKS, $reloaded->locks);
        $this->assertSame($steps, $reloaded->steps());

        $steps[1]['activated'] = true;
        $reloaded->update(1, $steps[1]);
        $this->assertSame($steps, $reloaded->steps());
        $this->assertSame($steps, OperationJournal::load($this->dir, $id, $this->keyFile)->steps());

        $reloaded->close();
        $this->assertFileDoesNotExist($this->dir.'/'.$id.'.json');
        $this->assertFileDoesNotExist($this->markerFile($id));
        $this->assertSame([], OperationJournal::pending($this->dir));
    }

    public function testWriteIsAtomic(): void
    {
        // Mutation: write directly to .json instead of replacing it with .tmp.
        $journal = OperationJournal::begin($this->dir, self::LOCKS, $this->keyFile);
        [$id] = OperationJournal::pending($this->dir);
        $file = $this->dir.'/'.$id.'.json';
        $old = fopen($file, 'rb');
        try {
            $journal->record(self::REMOVE);
            $this->assertJsonStringEqualsJsonString(
                self::document($id, [], key: $this->readFixtureKey(), nonce: $this->readFixtureNonce($id)),
                stream_get_contents($old)
            );
        } finally {
            fclose($old);
        }

        file_put_contents($file.'.tmp', '{');
        $this->assertSame([$id], OperationJournal::pending($this->dir));
        $this->assertSame([self::REMOVE], OperationJournal::load($this->dir, $id, $this->keyFile)->steps());
    }

    /** @dataProvider commitRecords */
    #[DataProvider('commitRecords')]
    public function testIsCommitted(array $steps, bool $committed): void
    {
        $journal = OperationJournal::begin($this->dir, self::LOCKS, $this->keyFile);
        [$id] = OperationJournal::pending($this->dir);
        foreach ($steps as $step) {
            $journal->record($step);
        }
        $this->assertSame($committed, $journal->isCommitted());
        $this->assertSame($committed, OperationJournal::load($this->dir, $id, $this->keyFile)->isCommitted());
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
        $this->writeFixtureKey();
        $marker = $this->markerFile($id);
        file_put_contents($marker, self::KEY_GUARD.self::NONCE);
        chmod($marker, 0600);
        if ($json !== null) {
            $file = $this->dir.'/'.$id.'.json';
            file_put_contents($file, $json);
            chmod($file, $mode);
        }

        $this->expectException(JournalDamaged::class);
        OperationJournal::load($this->dir, $id, $this->keyFile);
    }

    public static function hostileRecords(): iterable
    {
        $id = self::ID;
        yield 'missing file' => [$id, null];
        yield 'group and world readable file' => [$id, self::document($id, []), 0644];
        yield 'owner read-only file' => [$id, self::document($id, []), 0400];
        yield 'bad JSON' => [$id, '{'];
        yield 'wrong schema version' => [$id, self::document($id, [], ['v' => 1])];
        $legacy = ['v' => 2, 'id' => $id, 'locks' => self::LOCKS, 'steps' => []];
        $legacy['mac'] = hash_hmac('sha256', json_encode($legacy, JSON_THROW_ON_ERROR), self::FIXTURE_KEY);
        yield 'signed v2 without a nonce' => [$id, json_encode($legacy, JSON_THROW_ON_ERROR)];
        yield 'string schema version' => [$id, self::document($id, [], ['v' => '3'])];
        yield 'unknown document field' => [$id, self::document($id, [], ['url' => '/tmp/foreign'])];
        yield 'absolute nonce' => [$id, self::document($id, [], ['nonce' => '/tmp/foreign'])];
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
        $this->assertRejected(fn () => OperationJournal::begin($this->dir, ['/tmp/foreign'], $this->keyFile));
        $this->assertSame([], OperationJournal::pending($this->dir));

        $journal = OperationJournal::begin($this->dir, self::LOCKS, $this->keyFile);
        [$id] = OperationJournal::pending($this->dir);
        $journal->record(self::REMOVE);
        $this->assertRejected(fn () => $journal->record(['role' => '/tmp'] + self::REMOVE));
        $this->assertRejected(fn () => $journal->update(1, self::REMOVE));
        $this->assertRejected(fn () => $journal->update(0, ['path' => '/tmp'] + self::REMOVE));
        $this->assertSame([self::REMOVE], $journal->steps());
        $this->assertSame([self::REMOVE], OperationJournal::load($this->dir, $id, $this->keyFile)->steps());
    }

    public function testCommitSealsJournalWrites(): void
    {
        $journal = OperationJournal::begin($this->dir, self::LOCKS, $this->keyFile);
        [$id] = OperationJournal::pending($this->dir);
        $journal->record(self::REMOVE);
        $this->assertRejected(fn () => $journal->update(0, self::COMMIT));
        $journal->record(self::COMMIT);
        $this->assertRejected(fn () => $journal->record(self::REMOVE));
        $this->assertRejected(fn () => $journal->record(self::COMMIT));
        $this->assertRejected(fn () => $journal->update(0, self::COMMIT));
        $this->assertRejected(fn () => $journal->update(1, self::REMOVE));
        $this->assertSame([self::REMOVE, self::COMMIT], OperationJournal::load($this->dir, $id, $this->keyFile)->steps());
    }

    public function testFilesAreOwnerOnly(): void
    {
        // Mutation: use the caller's permissive umask to write the directory or file.
        $mask = umask(0000);
        try {
            $journal = OperationJournal::begin($this->dir, self::LOCKS, $this->keyFile);
            $this->assertSame(0700, fileperms($this->dir) & 0777);
            $this->assertSame(0600, fileperms($this->keyFile) & 07777);
            [$id] = OperationJournal::pending($this->dir);
            $this->assertSame(0600, fileperms($this->markerFile($id)) & 07777);
            $file = $this->dir.'/'.$id.'.json';
            $this->assertSame(0600, fileperms($file) & 0777);
            $journal->record(self::REMOVE);
            clearstatcache(true, $file);
            $this->assertSame(0600, fileperms($file) & 0777);
        } finally {
            umask($mask);
        }
    }

    public function testPublishedKeyHasAnExactPhpGuardAndLowercaseHexPayload(): void
    {
        // Mutation: publish the random key as raw bytes or omit the PHP guard.
        OperationJournal::begin($this->dir, self::LOCKS, $this->keyFile);
        $contents = file_get_contents($this->keyFile);
        $this->assertStringStartsWith(self::KEY_GUARD, $contents);
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', substr($contents, strlen(self::KEY_GUARD)));
    }

    public function testOpenMarkerHasAnExactPhpGuardAndJournalNonce(): void
    {
        // Mutations: omit marker creation, guard, or the nonce in the document.
        OperationJournal::begin($this->dir, self::LOCKS, $this->keyFile);
        [$id] = OperationJournal::pending($this->dir);
        $document = json_decode(file_get_contents($this->dir.'/'.$id.'.json'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $document['nonce'] ?? '');
        $this->assertSame(self::KEY_GUARD.$document['nonce'], file_get_contents($this->markerFile($id)));
    }

    /** @dataProvider journalRetirementInterruptions */
    #[DataProvider('journalRetirementInterruptions')]
    public function testJournalRetirementCannotReplayAfterInterruption(bool $quarantine, string $stage): void
    {
        // Mutations: skip syncing the tombstone or unlink the marker before syncing it.
        $disabled = $this->root.'/disabled';
        mkdir($disabled, 0700);
        mkdir($disabled.'/Legacy', 0700);
        try {
            $journal = OperationJournal::begin($this->dir, self::LOCKS, $this->keyFile);
            $journal->record(['op' => 'move', 'name' => 'Legacy', 'from' => 'disabled', 'to' => 'active', 'aside' => self::ID]);
            [$id] = OperationJournal::pending($this->dir);
            $path = $this->dir.'/'.$id.'.json';
            $snapshot = file_get_contents($path);
            $marker = $this->markerFile($id);
            $interrupted = new \RuntimeException('Simulated interruption after sync');
            $stopAfterSyncing = match ($stage) {
                'tombstone' => $marker,
                'marker removed' => $this->root,
                'journal removed' => $this->dir,
            };
            self::$afterSync = static function (string $syncedPath) use ($stopAfterSyncing, $interrupted): void {
                if ($syncedPath === $stopAfterSyncing) {
                    throw $interrupted;
                }
            };
            try {
                if ($quarantine) {
                    OperationJournal::quarantine($this->dir, $id, $this->keyFile);
                } else {
                    $journal->close();
                }
                $this->fail('Expected the journal change to stop at the selected sync.');
            } catch (\RuntimeException $e) {
                $this->assertSame($interrupted, $e);
            } finally {
                self::$afterSync = null;
            }

            if ($stage === 'tombstone') {
                $this->assertSame(self::TOMBSTONE, file_get_contents($marker));
            } else {
                $this->assertFileDoesNotExist($marker);
            }
            $this->assertSame($stage === 'journal removed' ? [] : [$id], OperationJournal::pending($this->dir));
            $invalid = $this->dir.'/'.$id.'.invalid';
            $this->assertFileDoesNotExist($invalid);
            file_put_contents($path, $snapshot);
            chmod($path, 0600);
            $container = new Container(['modMenuPrivateStateDir' => $this->root]);
            $manager = (new PluginManager($container))->setDirectories($this->root, $disabled);
            $this->assertSame(['A damaged ModMenu journal was set aside: '.$id], $manager->recoverInterrupted());
            $this->assertSame($snapshot, file_get_contents($invalid));
            $this->assertFileDoesNotExist($path);
            $this->assertFileDoesNotExist($marker);
            $this->assertDirectoryExists($disabled.'/Legacy');
            $this->assertDirectoryDoesNotExist($this->root.'/Legacy');
        } finally {
            @rmdir($this->root.'/Legacy');
            @rmdir($disabled.'/Legacy');
            rmdir($disabled);
        }
    }

    public static function journalRetirementInterruptions(): iterable
    {
        yield 'close after tombstone sync' => [false, 'tombstone'];
        yield 'close after marker removal' => [false, 'marker removed'];
        yield 'close after journal removal' => [false, 'journal removed'];
        yield 'quarantine after tombstone sync' => [true, 'tombstone'];
        yield 'quarantine after marker removal' => [true, 'marker removed'];
    }

    public function testFailedMarkerSyncLeavesTheJournalRecoverable(): void
    {
        // Mutations: ignore fsync failure or leave the tombstone in place on failure.
        $journal = OperationJournal::begin($this->dir, self::LOCKS, $this->keyFile);
        $journal->record(self::REMOVE);
        [$id] = OperationJournal::pending($this->dir);
        $marker = $this->markerFile($id);
        $liveMarker = file_get_contents($marker);
        self::$failSyncFor = $marker;
        try {
            $journal->close();
            $this->fail('Expected marker sync failure to stop close.');
        } catch (ModMenuException $e) {
            $this->assertSame('ModMenu could not close its operation journal.', $e->getMessage());
        } finally {
            self::$failSyncFor = null;
        }

        $this->assertSame($liveMarker, file_get_contents($marker));
        $this->assertSame([self::REMOVE], OperationJournal::load($this->dir, $id, $this->keyFile)->steps());
        $journal->close();
        $this->assertFileDoesNotExist($marker);
        $this->assertSame([], OperationJournal::pending($this->dir));
    }

    public function testRetirementRefusesAMarkerSwappedBeforeOpen(): void
    {
        // Mutation: trust lstat without comparing it to the opened inode.
        $journal = OperationJournal::begin($this->dir, self::LOCKS, $this->keyFile);
        [$id] = OperationJournal::pending($this->dir);
        $marker = $this->markerFile($id);
        $liveMarker = file_get_contents($marker);
        self::$beforeOpen = static function (string $path, string $mode) use ($marker, $liveMarker): void {
            if ($path === $marker && $mode === 'r+b') {
                rename($marker, $marker.'.original');
                file_put_contents($marker, $liveMarker);
                chmod($marker, 0600);
            }
        };
        try {
            $journal->close();
            $this->fail('Expected the replaced marker to stop close.');
        } catch (ModMenuException $e) {
            $this->assertSame('ModMenu could not close its operation journal.', $e->getMessage());
        } finally {
            self::$beforeOpen = null;
        }

        $this->assertSame($liveMarker, file_get_contents($marker.'.original'));
        $this->assertSame($liveMarker, file_get_contents($marker));
        $this->assertSame([$id], OperationJournal::pending($this->dir));
    }

    /** @dataProvider markerCleanupCases */
    #[DataProvider('markerCleanupCases')]
    public function testRecoveryContinuesAfterDamagedJournalMarkers(int $mode, bool $failSync): void
    {
        // Mutations: refuse to unlink unsafe markers, follow a marker symlink, or propagate a retirement failure.
        $disabled = $this->root.'/disabled';
        mkdir($disabled, 0700);
        mkdir($disabled.'/Legacy', 0700);
        try {
            for ($i = 0; $i < 3; $i++) {
                OperationJournal::begin($this->dir, self::LOCKS, $this->keyFile);
            }
            [$damaged, $linked, $valid] = OperationJournal::pending($this->dir);
            $damagedPath = $this->dir.'/'.$damaged.'.json';
            file_put_contents($damagedPath, '{');
            $marker = $this->markerFile($damaged);
            $original = file_get_contents($marker);
            chmod($marker, $mode);

            $symlink = $this->markerFile($linked);
            $target = $symlink.'.target';
            $targetContents = file_get_contents($symlink);
            rename($symlink, $target);
            symlink($target, $symlink);

            OperationJournal::load($this->dir, $valid, $this->keyFile)
                ->record(['op' => 'move', 'name' => 'Legacy', 'from' => 'disabled', 'to' => 'active', 'aside' => self::ID]);
            $orphan = $this->markerFile(self::ID);
            file_put_contents($orphan, self::TOMBSTONE);
            chmod($orphan, 0600);
            touch($orphan, time() - 7200);

            if ($failSync) {
                self::$failSyncFor = $marker;
            }
            $container = new Container(['modMenuPrivateStateDir' => $this->root]);
            $manager = (new PluginManager($container))->setDirectories($this->root, $disabled);
            $this->assertSame([
                ($failSync ? 'ModMenu could not set aside a damaged operation journal: ' : 'A damaged ModMenu journal was set aside: ').$damaged,
                'A damaged ModMenu journal was set aside: '.$linked,
                'An interrupted ModMenu change was rolled back: Legacy, Successor.',
            ], $manager->recoverInterrupted());

            $this->assertSame($failSync ? [$damaged] : [], OperationJournal::pending($this->dir));
            if ($failSync) {
                $this->assertSame($original, file_get_contents($marker));
            } else {
                $this->assertFileDoesNotExist($marker);
                $this->assertFileExists($this->dir.'/'.$damaged.'.invalid');
            }
            $this->assertFalse(is_link($symlink));
            $this->assertSame($targetContents, file_get_contents($target));
            $this->assertFileExists($this->dir.'/'.$linked.'.invalid');
            $this->assertDirectoryExists($this->root.'/Legacy');
            $this->assertDirectoryDoesNotExist($disabled.'/Legacy');
            $this->assertFileDoesNotExist($orphan);
        } finally {
            @rmdir($this->root.'/Legacy');
            @rmdir($disabled.'/Legacy');
            rmdir($disabled);
        }
    }

    public static function markerCleanupCases(): iterable
    {
        yield 'group-readable marker' => [0644, false];
        yield 'owner-only marker with the wrong mode' => [0400, false];
        yield 'marker retirement fails to sync' => [0600, true];
    }

    public function testSweepRemovesAnOrphanedTombstone(): void
    {
        // Mutation: limit the orphan sweep to markers with a valid nonce.
        $marker = $this->markerFile(self::ID);
        file_put_contents($marker, self::TOMBSTONE);
        chmod($marker, 0600);
        touch($marker, time() - 7200);

        OperationJournal::removeStaleMarkers($this->dir, $this->keyFile);

        $this->assertFileDoesNotExist($marker);
    }

    /** @dataProvider unsafeMarkers */
    #[DataProvider('unsafeMarkers')]
    public function testLoadRejectsUnsafeOrMismatchedOpenMarkers(string $case): void
    {
        // Mutation: trust the signed journal without checking the guarded marker.
        OperationJournal::begin($this->dir, self::LOCKS, $this->keyFile);
        [$id] = OperationJournal::pending($this->dir);
        $marker = $this->markerFile($id);
        $this->assertFileExists($marker);
        switch ($case) {
            case 'missing':
                unlink($marker);
                break;
            case 'symlink':
                rename($marker, $marker.'.target');
                symlink($marker.'.target', $marker);
                break;
            case 'wrong mode':
                chmod($marker, 0644);
                break;
            case 'wrong nonce':
                $contents = file_get_contents($marker);
                $last = substr($contents, -1) === '0' ? '1' : '0';
                file_put_contents($marker, substr($contents, 0, -1).$last);
                break;
            case 'tombstone':
                file_put_contents($marker, self::TOMBSTONE);
                break;
        }

        $this->expectException(JournalDamaged::class);
        OperationJournal::load($this->dir, $id, $this->keyFile);
    }

    public static function unsafeMarkers(): iterable
    {
        foreach (['missing', 'symlink', 'wrong mode', 'wrong nonce', 'tombstone'] as $case) {
            yield $case => [$case];
        }
    }

    public function testNonceIsCoveredByTheMac(): void
    {
        // Mutation: match the marker but exclude the nonce from the MAC.
        OperationJournal::begin($this->dir, self::LOCKS, $this->keyFile);
        [$id] = OperationJournal::pending($this->dir);
        $path = $this->dir.'/'.$id.'.json';
        $document = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $this->assertArrayHasKey('nonce', $document);
        $last = substr($document['nonce'], -1) === '0' ? '1' : '0';
        $document['nonce'] = substr($document['nonce'], 0, -1).$last;
        file_put_contents($path, json_encode($document, JSON_THROW_ON_ERROR));
        file_put_contents($this->markerFile($id), self::KEY_GUARD.$document['nonce']);

        $this->expectException(JournalDamaged::class);
        OperationJournal::load($this->dir, $id, $this->keyFile);
    }

    public function testOversizeJournalIsDamaged(): void
    {
        // Mutation: let JSON decoding accept arbitrarily large files.
        OperationJournal::begin($this->dir, self::LOCKS, $this->keyFile);
        [$id] = OperationJournal::pending($this->dir);
        file_put_contents($this->dir.'/'.$id.'.json', str_repeat(' ', 256 * 1024), FILE_APPEND);

        $this->expectException(JournalDamaged::class);
        OperationJournal::load($this->dir, $id, $this->keyFile);
    }

    public function testBeginReportsAnUnsafeExistingKey(): void
    {
        // Mutation: report an existing unsafe key as a creation failure.
        $this->writeFixtureKey();
        chmod($this->keyFile, 0644);
        $this->expectException(ModMenuException::class);
        $this->expectExceptionMessage(t("ModMenu's journal key in the plugins folder is unsafe (it must be a 0600 file owned by the web server user). Fix its permissions or delete it, then try again."));
        OperationJournal::begin($this->dir, self::LOCKS, $this->keyFile);
    }

    public function testBeginRetriesAPartiallyPublishedKey(): void
    {
        // Mutation: reject short reads immediately while another worker publishes.
        $key = self::KEY_GUARD.bin2hex(self::FIXTURE_KEY);
        $partial = substr($key, 0, -10);
        file_put_contents($this->keyFile, $partial);
        chmod($this->keyFile, 0600);
        self::$onKeyRetry = function () use ($key, $partial): void {
            file_put_contents($this->keyFile, substr($key, strlen($partial)), FILE_APPEND);
            self::$onKeyRetry = null;
        };

        OperationJournal::begin($this->dir, self::LOCKS, $this->keyFile);
        $this->assertNull(self::$onKeyRetry);
        [$id] = OperationJournal::pending($this->dir);
        $this->assertSame(self::LOCKS, OperationJournal::load($this->dir, $id, $this->keyFile)->locks);
    }

    /** @dataProvider keyTempSweepEntryPoints */
    #[DataProvider('keyTempSweepEntryPoints')]
    public function testKeyAccessRemovesOnlyStaleKeyTemps(string $entryPoint): void
    {
        // Mutations: omit the sweep, sweep only on creation, or remove fresh temps.
        if ($entryPoint === 'load') {
            OperationJournal::begin($this->dir, self::LOCKS, $this->keyFile);
            [$id] = OperationJournal::pending($this->dir);
        }
        $stale = $this->root.'/.modmenu-journal-key.0123456789abcdef.tmp.php';
        $fresh = $this->root.'/.modmenu-journal-key.fedcba9876543210.tmp.php';
        $unrelated = $this->root.'/.modmenu-journal-key.unrelated.tmp.php';
        $guardedKey = self::KEY_GUARD.bin2hex(self::FIXTURE_KEY);
        foreach ([$stale, $fresh, $unrelated] as $file) {
            file_put_contents($file, $guardedKey);
            chmod($file, 0600);
            touch($file, time() - ($file === $fresh ? 1800 : 7200));
        }

        if ($entryPoint === 'load') {
            OperationJournal::load($this->dir, $id, $this->keyFile);
        } else {
            OperationJournal::begin($this->dir, self::LOCKS, $this->keyFile);
        }

        $this->assertFileDoesNotExist($stale);
        $this->assertFileExists($fresh);
        $this->assertFileExists($unrelated);
    }

    public static function keyTempSweepEntryPoints(): iterable
    {
        yield 'creating a key' => ['begin'];
        yield 'reading a key' => ['load'];
    }

    public function testCloseReportsAnUnlinkFailure(): void
    {
        // Mutation: ignore a failed unlink and report success.
        $journal = OperationJournal::begin($this->dir, self::LOCKS, $this->keyFile);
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

    /** @dataProvider unsafeKeys */
    #[DataProvider('unsafeKeys')]
    public function testUnsafeKeysAreRefusedForWritingAndLoading(string $case): void
    {
        // Mutation: omit key file type, mode, size, ownership, guard or hex validation.
        $journal = OperationJournal::begin($this->dir, self::LOCKS, $this->keyFile);
        $journal->record(self::REMOVE);
        [$id] = OperationJournal::pending($this->dir);
        $before = file_get_contents($this->dir.'/'.$id.'.json');
        $key = file_get_contents($this->keyFile);

        switch ($case) {
            case 'symlink':
                rename($this->keyFile, $this->keyFile.'.target');
                symlink($this->keyFile.'.target', $this->keyFile);
                break;
            case 'wrong mode':
                chmod($this->keyFile, 0400);
                break;
            case 'wrong size':
                file_put_contents($this->keyFile, $key.'x');
                break;
            case 'unguarded key':
                file_put_contents($this->keyFile, self::FIXTURE_KEY);
                break;
            case 'wrong guard':
                file_put_contents($this->keyFile, '!'.substr($key, 1));
                break;
            case 'non-hex key':
                file_put_contents($this->keyFile, substr($key, 0, -1).'g');
                break;
            case 'uppercase hex':
                file_put_contents($this->keyFile, substr($key, 0, -1).'A');
                break;
            case 'wrong owner':
                if (! function_exists('posix_geteuid') || posix_geteuid() !== 0 || ! @chown($this->keyFile, 65534)) {
                    $this->markTestSkipped('Changing key ownership requires root with chown permission.');
                }
                break;
        }

        $this->assertRejected(fn () => OperationJournal::begin($this->dir, self::LOCKS, $this->keyFile));
        $this->assertSame([$id], OperationJournal::pending($this->dir));
        $this->assertSame($before, file_get_contents($this->dir.'/'.$id.'.json'));
        $this->expectException(JournalDamaged::class);
        OperationJournal::load($this->dir, $id, $this->keyFile);
    }

    public static function unsafeKeys(): iterable
    {
        foreach (['symlink', 'wrong mode', 'wrong size', 'unguarded key', 'wrong guard', 'non-hex key', 'uppercase hex', 'wrong owner'] as $case) {
            yield $case => [$case];
        }
    }

    /** @dataProvider keyPublicationMethods */
    #[DataProvider('keyPublicationMethods')]
    public function testConcurrentFirstWritesShareOneKey(bool $failLink): void
    {
        // Mutation: publish the key with an overwriting rename or use a losing worker's key.
        if (! function_exists('pcntl_fork') || ! function_exists('pcntl_exec')) {
            $this->markTestSkipped('pcntl is not available.');
        }
        self::$failLink = $failLink;
        $gate = $this->root.'/start';
        $parent = fopen($gate, 'x');
        flock($parent, LOCK_EX);
        $pid = pcntl_fork();
        $this->assertGreaterThanOrEqual(0, $pid);
        if ($pid === 0) {
            try {
                fclose($parent);
                $child = fopen($gate, 'r');
                flock($child, LOCK_EX);
                fclose($child);
                OperationJournal::begin($this->dir, ['Child'], $this->keyFile);
                pcntl_exec('/bin/true');
            } catch (Throwable) {
                pcntl_exec('/bin/false');
            }
            exit(1);
        }

        fclose($parent);
        try {
            OperationJournal::begin($this->dir, ['Parent'], $this->keyFile);
        } finally {
            pcntl_waitpid($pid, $status);
            unlink($gate);
        }

        $this->assertTrue(pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0);
        $locks = [];
        $files = ['.', '..', basename($this->keyFile), 'journal'];
        foreach (OperationJournal::pending($this->dir) as $id) {
            $locks[] = OperationJournal::load($this->dir, $id, $this->keyFile)->locks;
            $files[] = basename($this->markerFile($id));
        }
        $this->assertEqualsCanonicalizing([['Parent'], ['Child']], $locks);
        $this->assertEqualsCanonicalizing($files, scandir($this->root));
    }

    public static function keyPublicationMethods(): iterable
    {
        yield 'hard link' => [false];
        yield 'exclusive create fallback' => [true];
    }

    public function testSignatureCoversJournalRecords(): void
    {
        // Mutation: omit steps from the signature or skip verifying it.
        $journal = OperationJournal::begin($this->dir, self::LOCKS, $this->keyFile);
        $journal->record(self::REMOVE);
        [$id] = OperationJournal::pending($this->dir);
        $file = $this->dir.'/'.$id.'.json';
        $document = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        $document['steps'][0]['activated'] = true;
        file_put_contents($file, json_encode($document, JSON_THROW_ON_ERROR));

        $this->expectException(JournalDamaged::class);
        OperationJournal::load($this->dir, $id, $this->keyFile);
    }

    private function writeFixtureKey(): void
    {
        file_put_contents($this->keyFile, self::KEY_GUARD.bin2hex(self::FIXTURE_KEY));
        chmod($this->keyFile, 0600);
    }

    private function markerFile(string $id): string
    {
        return $this->root.'/.modmenu-journal-open-'.$id.'.php';
    }

    private function readFixtureNonce(string $id): string
    {
        return substr(file_get_contents($this->markerFile($id)), strlen(self::KEY_GUARD));
    }

    private function readFixtureKey(): string
    {
        return hex2bin(substr(file_get_contents($this->keyFile), strlen(self::KEY_GUARD)));
    }

    private static function document(
        string $id,
        array $steps,
        array $overrides = [],
        string $key = self::FIXTURE_KEY,
        string $nonce = self::NONCE
    ): string {
        $fields = ['v' => 3, 'id' => $id, 'nonce' => $nonce, 'locks' => self::LOCKS, 'steps' => $steps];
        $document = $overrides + $fields;
        $canonical = array_replace($fields, array_intersect_key($document, $fields));
        if (is_array($canonical['steps'])) {
            foreach ($canonical['steps'] as &$step) {
                ksort($step, SORT_STRING);
            }
            unset($step);
        }
        $document['mac'] = hash_hmac('sha256', json_encode($canonical, JSON_THROW_ON_ERROR), $key);
        return json_encode($document, JSON_THROW_ON_ERROR);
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
