<?php

namespace Kanboard\Plugin\ModMenu\Model;

use FilesystemIterator;
use Kanboard\Plugin\ModMenu\Exception\JournalDamaged;
use Kanboard\Plugin\ModMenu\Exception\ModMenuException;
use Kanboard\Plugin\ModMenu\Test\Fixtures\OperationJournal as OperationJournalV3;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;

require_once __DIR__.'/fixtures/OperationJournalV3.php';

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
    $synced = ! (OperationJournalTest::$failSync?->__invoke($path) ?? false) && \fsync($handle);
    if (OperationJournalTest::$afterSync !== null) {
        (OperationJournalTest::$afterSync)($path);
    }
    return $synced;
}

function fwrite($handle, string $contents): int|false
{
    return stream_get_meta_data($handle)['uri'] === OperationJournalTest::$failWritePath ? false : \fwrite($handle, $contents);
}

function fopen(string $path, string $mode)
{
    OperationJournalTest::$beforeOpen?->__invoke($path, $mode);
    return \fopen($path, $mode);
}

class OperationJournalTest extends TestCase
{
    private const FIXTURE_KEY = '0123456789abcdef0123456789abcdef';
    private const GUARD = "<?php exit; ?>\n";
    private const ID = '0123456789abcdef';
    private const LOCKS = ['Legacy', 'Successor'];
    private const LEGACY_REMOVE = ['op' => 'remove_copy', 'name' => 'Successor', 'role' => 'disabled', 'activated' => false];
    private const REMOVE = self::LEGACY_REMOVE + ['aside' => self::ID];
    private const FINALIZE = ['op' => 'finalize', 'name' => 'Successor'];
    private const COMMIT = ['op' => 'commit'];

    private string $root;
    private string $dir;
    private string $keyFile;

    public static bool $failLink = false;
    public static ?\Closure $onKeyRetry = null;
    public static ?\Closure $afterSync = null;
    public static ?\Closure $failSync = null;
    public static ?string $failWritePath = null;
    public static ?\Closure $beforeOpen = null;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/modmenu-journal-'.bin2hex(random_bytes(8));
        $this->keyFile = $this->root.'/.modmenu-journal-key.php';
        $this->dir = OperationJournal::journalDir($this->keyFile);
        mkdir($this->root, 0700);
    }

    protected function tearDown(): void
    {
        self::$failLink = false;
        self::$onKeyRetry = null;
        self::$afterSync = null;
        self::$failSync = null;
        self::$failWritePath = null;
        self::$beforeOpen = null;
        if (! is_dir($this->root)) {
            return;
        }
        if (is_dir($this->dir)) {
            foreach (new FilesystemIterator($this->dir) as $entry) {
                unlink($entry->getPathname());
            }
            rmdir($this->dir);
        }
        if (is_dir(dirname($this->dir))) {
            rmdir(dirname($this->dir));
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

    public function testJournalLivesBesideTheKey(): void
    {
        OperationJournal::begin($this->dir, self::LOCKS, $this->keyFile);
        [$id] = OperationJournal::pending($this->dir);
        $path = dirname($this->keyFile).'/.modmenu-state/journal/'.$id.'.php';

        $this->assertFileExists($path);
        $this->assertSame(0600, fileperms($path) & 07777);
        $this->assertStringStartsWith(self::GUARD, file_get_contents($path));

        $include = 'include '.var_export($path, true).'; echo "include returned";';
        exec(escapeshellarg(PHP_BINARY).' -r '.escapeshellarg($include), $output, $exitCode);
        $this->assertSame(0, $exitCode);
        $this->assertSame([], $output);
    }

    public function testNoOpenMarkerIsWritten(): void
    {
        OperationJournal::begin($this->dir, self::LOCKS, $this->keyFile);

        $this->assertSame([], glob($this->root.'/.modmenu-journal-open-*'));
    }

    public function testCloseSyncsTombstoneBeforeUnlink(): void
    {
        // Mutations: skip either durability check, sync the tombstone after unlink, or replace its inode.
        $journal = OperationJournal::begin($this->dir, self::LOCKS, $this->keyFile);
        [$id] = OperationJournal::pending($this->dir);
        $file = $this->dir.'/'.$id.'.php';
        $inode = fileinode($file);
        $synced = [];
        self::$failSync = fn (string $path): bool => $path === $this->dir && ! file_exists($file);
        self::$afterSync = function (string $path) use (&$synced, $file, $inode): void {
            $synced[] = $path;
            if ($path === $file) {
                $this->assertSame($inode, fileinode($file));
                $contents = file_get_contents($file);
                $this->assertStringStartsWith(self::GUARD.'closed', $contents);
                $this->assertGreaterThan(strlen(self::GUARD.'closed'), strlen($contents));
            } elseif (count($synced) === 3) {
                $this->assertFileDoesNotExist($file);
            } else {
                $this->assertFileExists($file);
            }
        };

        $journal->close();

        $this->assertSame([], OperationJournal::pending($this->dir));
        $this->assertSame([], glob($this->dir.'/'.$id.'.*'));
        $this->assertSame([$this->dir, $file, $this->dir], $synced);
    }

    /** @dataProvider closeFailures */
    #[DataProvider('closeFailures')]
    public function testFailedTombstoneLeavesJournalPending(string $failure): void
    {
        // Mutations: ignore a failed fsync or write, or leave a tombstone after a failed fsync.
        $journal = OperationJournal::begin($this->dir, self::LOCKS, $this->keyFile);
        $journal->record(self::REMOVE);
        $file = $this->dir.'/'.$journal->id.'.php';
        $original = file_get_contents($file);
        if ($failure === 'write') {
            self::$failWritePath = $file;
        } else {
            $failedPath = $failure === 'directory fsync' ? $this->dir : $file;
            self::$failSync = static function (string $path) use ($failedPath): bool {
                if ($path !== $failedPath) {
                    return false;
                }
                self::$failSync = null;
                return true;
            };
        }

        try {
            $journal->close();
            $this->fail('Expected close to fail.');
        } catch (ModMenuException $error) {
            $this->assertSame('ModMenu could not close its operation journal.', $error->getMessage());
        }
        $this->assertSame($original, file_get_contents($file));
        $this->assertSame([$journal->id], OperationJournal::pending($this->dir));
        $this->assertSame([self::REMOVE], OperationJournal::load($this->dir, $journal->id, $this->keyFile)->steps());
    }

    public static function closeFailures(): iterable
    {
        yield 'write' => ['write'];
        yield 'fsync' => ['fsync'];
        yield 'directory fsync' => ['directory fsync'];
    }

    public function testFailedTombstoneRestoreReportsCloseFailure(): void
    {
        $journal = OperationJournal::begin($this->dir, self::LOCKS, $this->keyFile);
        $file = $this->dir.'/'.$journal->id.'.php';
        $prefix = self::GUARD.'closed';
        $torn = $prefix.substr(file_get_contents($file), strlen($prefix));
        self::$failSync = static function (string $path) use ($file): bool {
            if ($path !== $file) {
                return false;
            }
            self::$failWritePath = $file;
            return true;
        };

        try {
            $journal->close();
            $this->fail('Expected close to report the failed restore.');
        } catch (ModMenuException $error) {
            $this->assertSame('ModMenu could not close its operation journal.', $error->getMessage());
        }
        // The failed restore left the tombstone prefix and the rest of the original payload.
        $this->assertSame($torn, file_get_contents($file));
        $this->assertSame([], OperationJournal::pending($this->dir, $closed));
        $this->assertSame([$journal->id], $closed);
    }

    public function testPendingLocksSkipsJournalUnlinkedDuringScan(): void
    {
        $journal = OperationJournal::begin($this->dir, self::LOCKS, $this->keyFile);
        $file = $this->dir.'/'.$journal->id.'.php';
        self::$beforeOpen = function (string $path, string $mode) use ($file): void {
            if ($path === $file && $mode === 'rb') {
                self::$beforeOpen = null;
                $this->assertTrue(unlink($file));
            }
        };

        $this->assertSame([], OperationJournal::pendingLocks($this->dir, $this->keyFile, []));
        $this->assertFileDoesNotExist($file);
    }

    /** @dataProvider beginDirectories */
    #[DataProvider('beginDirectories')]
    public function testBeginFailsWhenDirectoryCannotBeSynced(string $directory): void
    {
        // Mutation: ignore the fsync result for the snapshot directory, state directory or key directory.
        $path = match ($directory) {
            'journal' => $this->dir,
            'state' => dirname($this->dir),
            'key' => $this->root,
        };
        self::$failSync = static fn (string $candidate): bool => $candidate === $path;

        try {
            OperationJournal::begin($this->dir, self::LOCKS, $this->keyFile);
            $this->fail('Expected begin to fail.');
        } catch (ModMenuException $error) {
            $this->assertSame('ModMenu could not write its operation journal.', $error->getMessage());
        }
        $this->assertSame([], glob($this->dir.'/*tmp*'));
    }

    public static function beginDirectories(): iterable
    {
        yield 'journal directory' => ['journal'];
        yield 'state directory' => ['state'];
        yield 'key directory' => ['key'];
    }

    public function testClosedJournalCannotBeReplayed(): void
    {
        $journal = OperationJournal::begin($this->dir, self::LOCKS, $this->keyFile);
        $journal->record(self::REMOVE);
        [$id] = OperationJournal::pending($this->dir);
        $journal->close();

        $this->assertFileDoesNotExist($this->dir.'/'.$id.'.php');
        $this->expectException(JournalDamaged::class);
        OperationJournal::load($this->dir, $id, $this->keyFile);
    }

    public function testV3DocumentAtV4PathIsDamaged(): void
    {
        $legacy = OperationJournalV3::begin($this->root, self::LOCKS, $this->keyFile);
        $legacy->record(self::LEGACY_REMOVE);
        [$id] = OperationJournalV3::pending($this->root);
        mkdir($this->dir, 0700, true);
        file_put_contents($this->dir.'/'.$id.'.php', self::GUARD.file_get_contents($this->root.'/'.$id.'.json'));
        chmod($this->dir.'/'.$id.'.php', 0600);

        $this->expectException(JournalDamaged::class);
        OperationJournal::load($this->dir, $id, $this->keyFile);
    }

    public function testLegacyRemoveCopyWithoutAsideSurvivesAdoption(): void
    {
        $this->writeFixtureKey();
        OperationJournal::adopt($this->dir, self::ID, self::LOCKS, [self::LEGACY_REMOVE], $this->keyFile);

        $journal = OperationJournal::load($this->dir, self::ID, $this->keyFile);
        $this->assertTrue($journal->legacy);
        $this->assertSame([self::LEGACY_REMOVE], $journal->steps());
    }

    public function testSignatureCoversLegacyFlag(): void
    {
        OperationJournal::begin($this->dir, self::LOCKS, $this->keyFile);
        [$id] = OperationJournal::pending($this->dir);
        $file = $this->dir.'/'.$id.'.php';
        $document = json_decode(substr(file_get_contents($file), strlen(self::GUARD)), true, flags: JSON_THROW_ON_ERROR);
        $this->assertFalse($document['legacy']);
        $document['legacy'] = true;
        file_put_contents($file, self::GUARD.json_encode($document, JSON_THROW_ON_ERROR));

        $this->expectException(JournalDamaged::class);
        OperationJournal::load($this->dir, $id, $this->keyFile);
    }

    public function testQuarantineKeepsGuard(): void
    {
        OperationJournal::begin($this->dir, self::LOCKS, $this->keyFile);
        [$id] = OperationJournal::pending($this->dir);
        $damaged = self::GUARD.'{';
        file_put_contents($this->dir.'/'.$id.'.php', $damaged);

        $this->assertTrue(OperationJournal::quarantine($this->dir, $id));
        $this->assertSame([], OperationJournal::pending($this->dir));
        $this->assertSame($damaged, file_get_contents($this->dir.'/'.$id.'.invalid.php'));
    }

    public function testUnguardedJournalIsRefused(): void
    {
        OperationJournal::begin($this->dir, self::LOCKS, $this->keyFile);
        [$id] = OperationJournal::pending($this->dir);
        $path = $this->dir.'/'.$id.'.php';
        $document = substr(file_get_contents($path), strlen(self::GUARD));
        file_put_contents($path, $document);

        $this->assertFalse(OperationJournal::quarantine($this->dir, $id));
        $this->assertFileDoesNotExist($this->dir.'/'.$id.'.invalid.php');
        $this->expectException(JournalDamaged::class);
        OperationJournal::load($this->dir, $id, $this->keyFile);
    }

    public function testRecordsSurviveAReload(): void
    {
        // Mutations: omit a write on record/update, or omit the unlink on close.
        $this->assertSame([], OperationJournal::pending($this->dir));

        $journal = OperationJournal::begin($this->dir, self::LOCKS, $this->keyFile);
        $ids = OperationJournal::pending($this->dir);
        $this->assertCount(1, $ids);
        [$id] = $ids;
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{16}\z/', $id);
        $this->assertJsonStringEqualsJsonString(
            self::document($id, [], key: $this->readFixtureKey()),
            substr(file_get_contents($this->dir.'/'.$id.'.php'), strlen(self::GUARD))
        );

        $steps = [
            ['op' => 'rmdir_if_empty', 'role' => 'disabled'],
            self::REMOVE,
            ['op' => 'restore_previous', 'name' => 'Successor', 'parked' => 'fedcba9876543210'],
            ['op' => 'move', 'name' => 'Legacy', 'from' => 'disabled', 'to' => 'active', 'aside' => 'fedcba9876543210'],
            ['op' => 'move', 'name' => 'Successor', 'from' => 'active', 'to' => 'disabled', 'aside' => '0123456789abcdef'],
            self::FINALIZE + ['copy' => str_repeat('a', 64)],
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
        $this->assertFileDoesNotExist($this->dir.'/'.$id.'.php');
        $this->assertSame([], OperationJournal::pending($this->dir));
    }

    public function testCurrentJournalRejectsVersionBasedFinalize(): void
    {
        $journal = OperationJournal::begin($this->dir, self::LOCKS, $this->keyFile);
        $this->assertRejected(fn () => $journal->record(self::FINALIZE + ['version' => '1.2.3-rc.1+meta']));
        $this->assertSame([], $journal->steps());
    }

    public function testWriteIsAtomic(): void
    {
        // Mutations: write directly to .php, or use a temp whose extension is not .php.
        $journal = OperationJournal::begin($this->dir, self::LOCKS, $this->keyFile);
        [$id] = OperationJournal::pending($this->dir);
        $file = $this->dir.'/'.$id.'.php';
        $old = fopen($file, 'rb');
        $temp = $this->dir.'/'.$id.'.tmp.php';
        $synced = [];
        self::$afterSync = static function (string $path) use (&$synced): void {
            $synced[] = $path;
        };
        try {
            $journal->record(self::REMOVE);
            $this->assertSame(
                self::GUARD.self::document($id, [], key: $this->readFixtureKey()),
                stream_get_contents($old)
            );
        } finally {
            fclose($old);
        }

        $this->assertSame([$temp, $this->dir], $synced);
        file_put_contents($temp, self::GUARD.'{');
        chmod($temp, 0600);
        $this->assertSame([$id], OperationJournal::pending($this->dir));
        $this->assertSame([self::REMOVE], OperationJournal::load($this->dir, $id, $this->keyFile)->steps());
    }

    public function testAdoptUsesAPhpTemp(): void
    {
        // Mutation: use .php.tmp for the adopted snapshot.
        $this->writeFixtureKey();
        $synced = [];
        self::$afterSync = static function (string $path) use (&$synced): void {
            $synced[] = $path;
        };
        OperationJournal::adopt($this->dir, self::ID, self::LOCKS, [self::LEGACY_REMOVE], $this->keyFile);

        $this->assertMatchesRegularExpression('/\A'.self::ID.'\.[0-9a-f]{16}\.tmp\.php\z/', basename($synced[0]));
        $this->assertSame([self::ID], OperationJournal::pending($this->dir));
    }

    public function testLoadAcceptsAnAtomicallyReplacedSnapshot(): void
    {
        // Mutation: reject a valid replacement because its inode differs from the initial stat.
        $journal = OperationJournal::begin($this->dir, self::LOCKS, $this->keyFile);
        $file = $this->dir.'/'.$journal->id.'.php';
        self::$beforeOpen = static function (string $path, string $mode) use ($file, $journal): void {
            if ($path === $file && $mode === 'rb') {
                self::$beforeOpen = null;
                $journal->record(self::REMOVE);
            }
        };

        $this->assertSame([self::REMOVE], OperationJournal::load($this->dir, $journal->id, $this->keyFile)->steps());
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
        mkdir($this->dir, 0700, true);
        $this->writeFixtureKey();
        if ($json !== null) {
            $file = $this->dir.'/'.$id.'.php';
            file_put_contents($file, self::GUARD.$json);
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
        yield 'string schema version' => [$id, self::document($id, [], ['v' => '4'])];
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
            'finalize ModMenu' => ['op' => 'finalize', 'name' => 'modMENU', 'copy' => str_repeat('a', 64)],
            'repair swap for ModMenu' => ['op' => 'repair_swap', 'name' => 'modMENU'],
            'repair swap with a path in the name' => ['op' => 'repair_swap', 'name' => '../Successor'],
            'repair swap with an extra field' => ['op' => 'repair_swap', 'name' => 'Successor', 'version' => '1.0.0'],
            'disable ModMenu' => ['op' => 'move', 'name' => 'modMENU', 'from' => 'active', 'to' => 'disabled', 'aside' => $id],
            'extra field' => self::REMOVE + ['path' => '/tmp/foreign'],
            'missing field' => ['op' => 'remove_copy', 'role' => 'disabled', 'name' => 'Successor'],
            'missing remove aside id' => self::LEGACY_REMOVE,
            'invalid remove aside id' => ['aside' => '../other'] + self::REMOVE,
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
            'missing copy' => self::FINALIZE,
            'short copy' => self::FINALIZE + ['copy' => str_repeat('a', 63)],
            'long copy' => self::FINALIZE + ['copy' => str_repeat('a', 65)],
            'non-hex copy' => self::FINALIZE + ['copy' => str_repeat('g', 64)],
            'uppercase copy' => self::FINALIZE + ['copy' => str_repeat('A', 64)],
            'non-string copy' => self::FINALIZE + ['copy' => 123],
            'version without legacy flag' => self::FINALIZE + ['version' => '1.2.3-rc.1+meta'],
        ];
        foreach ($badSteps as $name => $step) {
            yield $name => [$id, self::document($id, [$step])];
        }
        yield 'absolute legacy version' => [$id, self::document($id, [self::FINALIZE + ['version' => '/tmp/foreign']], ['legacy' => true])];
        yield 'long legacy version' => [$id, self::document($id, [self::FINALIZE + ['version' => str_repeat('1', 33)]], ['legacy' => true])];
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
        $this->assertRejected(fn () => $journal->record(self::LEGACY_REMOVE));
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
            $this->assertSame(0700, fileperms(dirname($this->dir)) & 0777);
            $this->assertSame(0700, fileperms($this->dir) & 0777);
            $this->assertSame(0600, fileperms($this->keyFile) & 07777);
            [$id] = OperationJournal::pending($this->dir);
            $file = $this->dir.'/'.$id.'.php';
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
        $this->assertStringStartsWith(self::GUARD, $contents);
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', substr($contents, strlen(self::GUARD)));
    }

    public function testOversizeJournalIsDamaged(): void
    {
        // Mutation: let JSON decoding accept arbitrarily large files.
        OperationJournal::begin($this->dir, self::LOCKS, $this->keyFile);
        [$id] = OperationJournal::pending($this->dir);
        file_put_contents($this->dir.'/'.$id.'.php', str_repeat(' ', 256 * 1024), FILE_APPEND);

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
        $key = self::GUARD.bin2hex(self::FIXTURE_KEY);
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
        $guardedKey = self::GUARD.bin2hex(self::FIXTURE_KEY);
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
        $path = $this->dir.'/'.$id.'.php';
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
        $this->assertUnsafeKeyIsRefused($case);
    }

    public function testOwnershipForeignKeyIsRefused(): void
    {
        $this->assertUnsafeKeyIsRefused('wrong owner');
    }

    private function assertUnsafeKeyIsRefused(string $case): void
    {
        // Mutation: omit key file type, mode, size, ownership, guard or hex validation.
        $journal = OperationJournal::begin($this->dir, self::LOCKS, $this->keyFile);
        $journal->record(self::REMOVE);
        [$id] = OperationJournal::pending($this->dir);
        $before = file_get_contents($this->dir.'/'.$id.'.php');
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
        $this->assertSame($before, file_get_contents($this->dir.'/'.$id.'.php'));
        $this->expectException(JournalDamaged::class);
        OperationJournal::load($this->dir, $id, $this->keyFile);
    }

    public static function unsafeKeys(): iterable
    {
        foreach (['symlink', 'wrong mode', 'wrong size', 'unguarded key', 'wrong guard', 'non-hex key', 'uppercase hex'] as $case) {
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
        foreach (OperationJournal::pending($this->dir) as $id) {
            $locks[] = OperationJournal::load($this->dir, $id, $this->keyFile)->locks;
        }
        $this->assertEqualsCanonicalizing([['Parent'], ['Child']], $locks);
        $this->assertEqualsCanonicalizing(['.', '..', basename($this->keyFile), '.modmenu-state'], scandir($this->root));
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
        $file = $this->dir.'/'.$id.'.php';
        $document = json_decode(substr(file_get_contents($file), strlen(self::GUARD)), true, flags: JSON_THROW_ON_ERROR);
        $document['steps'][0]['activated'] = true;
        file_put_contents($file, self::GUARD.json_encode($document, JSON_THROW_ON_ERROR));

        $this->expectException(JournalDamaged::class);
        OperationJournal::load($this->dir, $id, $this->keyFile);
    }

    private function writeFixtureKey(): void
    {
        file_put_contents($this->keyFile, self::GUARD.bin2hex(self::FIXTURE_KEY));
        chmod($this->keyFile, 0600);
    }

    private function readFixtureKey(): string
    {
        return hex2bin(substr(file_get_contents($this->keyFile), strlen(self::GUARD)));
    }

    private static function document(
        string $id,
        array $steps,
        array $overrides = [],
        string $key = self::FIXTURE_KEY
    ): string {
        $fields = ['v' => 4, 'id' => $id, 'legacy' => false, 'locks' => self::LOCKS, 'steps' => $steps];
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
