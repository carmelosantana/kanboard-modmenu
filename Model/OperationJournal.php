<?php

namespace Kanboard\Plugin\ModMenu\Model;

use Kanboard\Plugin\ModMenu\Exception\JournalDamaged;
use Kanboard\Plugin\ModMenu\Exception\ModMenuException;

/**
 * The caller holds the plugin locks while writing. A recovery scan can read
 * the last published snapshot to find the locks, then reload under those
 * locks before applying any steps.
 */
class OperationJournal
{
    public const KEY_FILE = '.modmenu-journal-key.php';
    public const STATE_DIR = '.modmenu-state';

    private const VERSION = 4;
    private const MAX_JOURNAL_BYTES = 256 * 1024;
    private const KEY_BYTES = 32;
    private const GUARD = "<?php exit; ?>\n";
    private const CLOSED_PAYLOAD = 'closed';
    private const CLOSED = self::GUARD.self::CLOSED_PAYLOAD;
    private const TEMP_SUFFIX = '.tmp.php';

    private function __construct(
        private readonly string $dir,
        public readonly string $id,
        private readonly string $key,
        public readonly array $locks,
        private array $steps = [],
        public readonly bool $legacy = false
    ) {
    }

    public static function stateDir(string $keyFile): string
    {
        return dirname($keyFile).'/'.self::STATE_DIR;
    }

    public static function journalDir(string $keyFile): string
    {
        return self::stateDir($keyFile).'/journal';
    }

    public static function lockDir(string $keyFile): string
    {
        return self::stateDir($keyFile).'/locks';
    }

    public static function begin(string $dir, array $lockNames, string $keyFile): self
    {
        if (! self::validLocks($lockNames)) {
            throw self::writeFailed();
        }
        if (! str_ends_with($keyFile, '.php')) {
            throw self::keyCreateFailed();
        }

        try {
            $key = self::readKey($keyFile);
            if ($key === null) {
                self::publishKey($keyFile);
                $key = self::readKey($keyFile) ?? throw self::keyCreateFailed();
            }
        } catch (JournalDamaged) {
            throw new ModMenuException(t("ModMenu's journal key in the plugins folder is unsafe (it must be a 0600 file owned by the web server user). Fix its permissions or delete it, then try again."));
        }

        $id = bin2hex(random_bytes(8));
        $journal = new self($dir, $id, $key, $lockNames);
        $journal->write([]);
        // Persist the new directories and key before the caller begins changing plugins.
        if (! self::syncDirectory(dirname($dir)) || ! self::syncDirectory(dirname($keyFile))) {
            throw self::writeFailed();
        }

        return $journal;
    }

    /** Publish an authenticated 1.10 snapshot while the caller holds recover.lock. */
    public static function adopt(string $dir, string $id, array $locks, array $steps, string $keyFile): void
    {
        if (! self::isId($id) || ! self::validLocks($locks)) {
            throw new JournalDamaged();
        }
        $steps = self::decodeSteps($steps, legacy: true, importing: true);
        $key = self::readKey($keyFile) ?? throw new JournalDamaged();
        $journal = new self($dir, $id, $key, $locks, $steps, legacy: true);
        $journal->ensureDir();

        $path = $journal->path();
        if (SecureFile::inspect($path, false, self::damaged(...)) === null) {
            $temp = $dir.'/'.$id.'.'.bin2hex(random_bytes(8)).self::TEMP_SUFFIX;
            $journal->writeTemp($temp, $steps);
            try {
                // The recovery lock serializes imports on filesystems without hard links.
                if (! static::linkSnapshot($temp, $path)
                    && SecureFile::inspect($path, false, self::damaged(...)) === null
                    && ! @rename($temp, $path)) {
                    throw self::writeFailed();
                }
            } finally {
                @unlink($temp);
            }
        }
        if (! self::load($dir, $id, $keyFile)->legacy) {
            throw new JournalDamaged();
        }
        if (! self::syncDirectory($dir) || ! self::syncDirectory(dirname($dir))
            || ! self::syncDirectory(dirname($keyFile))) {
            throw self::writeFailed();
        }
    }

    protected static function linkSnapshot(string $temp, string $path): bool
    {
        return function_exists('link') && @link($temp, $path);
    }

    /** @internal Validate and authenticate the steps of a canonical 1.10 document. */
    public static function authenticateLegacySteps(array $document, string $mac, string $keyFile): array
    {
        if (! self::validLocks($document['locks'])) {
            throw new JournalDamaged();
        }
        $document['steps'] = self::decodeSteps($document['steps'], legacy: true);
        self::authenticatedKey($document, $mac, $keyFile);
        return $document['steps'];
    }

    public function record(array $step): void
    {
        $this->writeStep(count($this->steps), $step);
    }

    public function update(int $i, array $step): void
    {
        if (! isset($this->steps[$i])) {
            throw self::writeFailed();
        }

        $this->writeStep($i, $step);
    }

    public function steps(): array
    {
        return $this->steps;
    }

    public function isCommitted(): bool
    {
        return $this->steps !== [] && ($this->steps[array_key_last($this->steps)]['op'] ?? null) === 'commit';
    }

    public function close(): void
    {
        $failed = self::closeFailed(...);
        $path = $this->path();
        try {
            $stat = self::directoryExists($this->dir) ? SecureFile::inspect($path, false, $failed) : null;
        } catch (JournalDamaged) {
            throw $failed();
        }
        if ($stat === null || ($stat['mode'] & 07777) !== 0600 || $stat['size'] > self::MAX_JOURNAL_BYTES
            || ($handle = @fopen($path, 'r+b')) === false) {
            throw $failed();
        }
        try {
            if (! @flock($handle, LOCK_EX) || ! SecureFile::sameFile($handle, $stat)
                || ($snapshot = @stream_get_contents($handle, self::MAX_JOURNAL_BYTES + 1)) === false
                || strlen($snapshot) > self::MAX_JOURNAL_BYTES || ! str_starts_with($snapshot, self::GUARD)) {
                throw $failed();
            }
            // A failed snapshot publication may have left an older inode in the durable directory.
            $this->syncForCleanup();
            try {
                self::writeClosePrefix($handle, self::CLOSED_PAYLOAD);
            } catch (ModMenuException $error) {
                // Keep the journal available for recovery when the tombstone cannot be synced.
                self::writeClosePrefix($handle, substr($snapshot, strlen(self::GUARD), strlen(self::CLOSED_PAYLOAD)));
                throw $error;
            }
            // The synced prefix marks the journal closed even if truncation is interrupted.
            @ftruncate($handle, strlen(self::CLOSED));
            if (! @unlink($path)) {
                throw $failed();
            }
        } finally {
            fclose($handle);
        }
        // An unlink lost to a crash can only bring back the synced tombstone.
        self::syncDirectory($this->dir);
    }

    /** Make the published snapshot durable before discarding anything needed for undo. */
    public function syncForCleanup(): void
    {
        if (! self::syncDirectory($this->dir)) {
            throw self::closeFailed();
        }
    }

    /** @param resource $handle */
    private static function writeClosePrefix($handle, string $payload): void
    {
        if (@fseek($handle, strlen(self::GUARD)) !== 0
            || @fwrite($handle, $payload) !== strlen($payload)
            || ! @fflush($handle)
            || ! function_exists('fsync') || ! @fsync($handle)) {
            throw self::closeFailed();
        }
    }

    private static function closeFailed(): ModMenuException
    {
        return new ModMenuException(t('ModMenu could not close its operation journal.'));
    }

    public static function quarantine(string $dir, string $id): bool
    {
        if (! self::isId($id) || ! self::directoryExists($dir)) {
            return false;
        }

        $path = $dir.'/'.$id.'.php';
        try {
            $stat = SecureFile::inspect($path, false, self::damaged(...));
        } catch (JournalDamaged) {
            return false;
        }
        // Only publish a guarded, owner-only file under the quarantine name.
        if ($stat === null || ($stat['mode'] & 07777) !== 0600
            || self::readPrivateFile($path, $stat, strlen(self::GUARD)) !== self::GUARD
            || ! @rename($path, $dir.'/'.$id.'.invalid.php')) {
            return false;
        }
        self::syncDirectory($dir);
        return true;
    }

    public static function damagedStuckMessage(string $id): string
    {
        return t("ModMenu couldn't set aside the damaged journal %s. Move .modmenu-state/journal/%s.php out of the plugins folder, then reload.", $id, $id);
    }

    private static function directoryExists(string $dir): bool
    {
        return SecureFile::inspect(dirname($dir), true, self::damaged(...)) !== null
            && SecureFile::inspect($dir, true, self::damaged(...)) !== null;
    }

    /** @return list<string> */
    public static function pending(string $dir, ?array &$closed = null): array
    {
        $closed = [];
        if (! self::directoryExists($dir)) {
            return [];
        }

        $files = @scandir($dir);
        if ($files === false) {
            throw new JournalDamaged();
        }

        $ids = [];
        foreach ($files as $file) {
            if (preg_match('/\A[0-9a-f]{16}\.php\z/', $file) === 1) {
                $id = substr($file, 0, -4);
                if (self::isClosedFile($dir.'/'.$file)) {
                    $closed[] = $id;
                } else {
                    $ids[] = $id;
                }
            }
        }

        return $ids;
    }

    private static function isClosedFile(string $path): bool
    {
        try {
            $stat = SecureFile::inspect($path, false, self::damaged(...));
        } catch (JournalDamaged) {
            return false;
        }

        $length = strlen(self::CLOSED);
        return $stat !== null && ($stat['mode'] & 07777) === 0600
            && $stat['size'] >= $length && $stat['size'] <= self::MAX_JOURNAL_BYTES
            && self::readPrivateFile($path, $stat, $length, snapshot: true) === self::CLOSED;
    }

    /** Remove a tombstone while holding recover.lock. */
    public static function removeClosed(string $dir, string $id): bool
    {
        $path = $dir.'/'.$id.'.php';
        if (! self::isId($id) || ! self::directoryExists($dir) || ! self::isClosedFile($path)) {
            return false;
        }
        if (@unlink($path)) {
            self::syncDirectory($dir);
        }
        return true;
    }

    /**
     * @param list<string|int> $exceptIds IDs owned by the caller.
     * @return array<list<string>>|null Lock keys by journal ID, or null if the scan is unsafe.
     */
    public static function pendingLocks(string $dir, string $keyFile, array $exceptIds, bool $ignoreDamaged = false): ?array
    {
        try {
            $ids = self::pending($dir);
        } catch (JournalDamaged) {
            return null;
        }

        $except = array_fill_keys($exceptIds, true);
        $locks = [];
        foreach ($ids as $id) {
            if (isset($except[$id])) {
                continue;
            }
            try {
                $locks[$id] = array_map(PluginName::key(...), self::load($dir, $id, $keyFile)->locks);
            } catch (JournalDamaged) {
                if ($ignoreDamaged) {
                    continue;
                }
                $path = $dir.'/'.$id.'.php';
                if (self::isClosedFile($path)) {
                    continue;
                }
                clearstatcache(true, $path);
                if (@lstat($path) !== false) {
                    return null;
                }
            }
        }
        return $locks;
    }

    public static function load(string $dir, string $id, string $keyFile): self
    {
        if (! self::isId($id) || ! self::directoryExists($dir)) {
            throw new JournalDamaged();
        }

        $path = $dir.'/'.$id.'.php';
        $stat = SecureFile::inspect($path, false, self::damaged(...));
        if ($stat === null || ($stat['mode'] & 07777) !== 0600 || $stat['size'] > self::MAX_JOURNAL_BYTES
            || ($contents = self::readPrivateFile($path, $stat, self::MAX_JOURNAL_BYTES + 1, snapshot: true)) === false
            || strlen($contents) > self::MAX_JOURNAL_BYTES || ! str_starts_with($contents, self::GUARD)) {
            throw new JournalDamaged();
        }

        try {
            $document = json_decode(substr($contents, strlen(self::GUARD)), false, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new JournalDamaged();
        }

        if (! is_object($document)
            || ! self::hasKeys((array) $document, ['id', 'legacy', 'locks', 'mac', 'steps', 'v'])
            || $document->v !== self::VERSION || $document->id !== $id
            || ! is_bool($document->legacy) || ! self::validLocks($document->locks)
            || ! is_string($document->mac)) {
            throw new JournalDamaged();
        }

        $steps = self::decodeSteps($document->steps, $document->legacy);
        $key = self::authenticatedKey(
            self::document($id, $document->locks, $steps, $document->legacy),
            $document->mac,
            $keyFile
        );

        return new self($dir, $id, $key, $document->locks, $steps, $document->legacy);
    }

    private static function decodeSteps(mixed $records, bool $legacy, bool $importing = false): array
    {
        if (! is_array($records) || ! array_is_list($records)) {
            throw new JournalDamaged();
        }
        $steps = [];
        $last = array_key_last($records);
        foreach ($records as $i => $step) {
            if (! ($importing ? is_array($step) : is_object($step)) || ! self::validStep((array) $step, $i === $last, $legacy)) {
                throw new JournalDamaged();
            }
            $steps[] = (array) $step;
        }
        return $steps;
    }

    private static function authenticatedKey(array $document, string $mac, string $keyFile): string
    {
        $key = self::readKey($keyFile);
        if ($key === null || ! hash_equals(self::mac($document, $key), $mac)) {
            throw new JournalDamaged();
        }
        return $key;
    }

    private function writeStep(int $i, array $step): void
    {
        if ($this->isCommitted() || ! self::validStep($step, $i === count($this->steps), $this->legacy)) {
            throw self::writeFailed();
        }

        $steps = $this->steps;
        $steps[$i] = $step;
        $this->write($steps);
        $this->steps = $steps;
    }

    private function write(array $steps): void
    {
        $this->ensureDir();
        $path = $this->path();
        $temp = $this->dir.'/'.$this->id.self::TEMP_SUFFIX;
        $this->writeTemp($temp, $steps);
        if (! @rename($temp, $path)) {
            @unlink($temp);
            throw self::writeFailed();
        }
        // Rename decides the commit. If a crash loses the rename, recovery rolls back all
        // applied steps using the prior snapshot. If it survives, recovery finalizes.
        if (! self::syncDirectory($this->dir) && ($steps[array_key_last($steps)]['op'] ?? null) !== 'commit') {
            throw self::writeFailed();
        }
    }

    private function writeTemp(string $temp, array $steps): void
    {
        $document = self::document($this->id, $this->locks, $steps, $this->legacy);
        $document['mac'] = self::mac($document, $this->key);
        $contents = self::GUARD.json_encode($document, JSON_THROW_ON_ERROR);
        if (strlen($contents) > self::MAX_JOURNAL_BYTES || ! self::writeExclusive($temp, $contents, self::writeFailed(...))) {
            throw self::writeFailed();
        }
        if (SecureFile::inspect($temp, false, self::writeFailed(...)) === null) {
            throw self::writeFailed();
        }
    }

    private function ensureDir(): void
    {
        SecureFile::ensureDir(dirname($this->dir), self::damaged(...), self::writeFailed(...));
        SecureFile::ensureDir($this->dir, self::damaged(...), self::writeFailed(...));
    }

    private static function document(string $id, array $locks, array $steps, bool $legacy): array
    {
        return ['v' => self::VERSION, 'id' => $id, 'legacy' => $legacy, 'locks' => $locks, 'steps' => $steps];
    }

    private static function mac(array $document, string $key): string
    {
        // Keep the order of both lists and canonicalize the fields of each step.
        foreach ($document['steps'] as $i => $step) {
            ksort($step, SORT_STRING);
            $document['steps'][$i] = $step;
        }
        return hash_hmac('sha256', json_encode($document, JSON_THROW_ON_ERROR), $key);
    }

    private static function readKey(string $path): ?string
    {
        if (! str_ends_with($path, '.php')) {
            throw new JournalDamaged();
        }
        self::removeStaleKeyTemps($path);
        $hex = self::readGuardedHex($path, self::KEY_BYTES, retries: 5);
        return $hex === null ? null : hex2bin($hex);
    }

    private static function readGuardedHex(string $path, int $bytes, int $retries = 0): ?string
    {
        $guardLength = strlen(self::GUARD);
        $length = $guardLength + $bytes * 2;
        do {
            $stat = SecureFile::inspect($path, false, self::damaged(...));
            if ($stat === null) {
                return null;
            }
            if (($stat['mode'] & 07777) !== 0600 || $stat['size'] > $length
                || ($contents = self::readPrivateFile($path, $stat, $length + 1)) === false) {
                throw new JournalDamaged();
            }
            if (strlen($contents) === $length && str_starts_with($contents, self::GUARD)) {
                $hex = substr($contents, $guardLength);
                if (preg_match('/\A[0-9a-f]+\z/', $hex) === 1) {
                    return $hex;
                }
            }
            // Exclusive creation briefly exposes an empty file or a partial write.
            if ($retries-- === 0 || strlen($contents) >= $length
                || (! str_starts_with($contents, self::GUARD) && ! str_starts_with(self::GUARD, $contents))) {
                throw new JournalDamaged();
            }
            usleep(20_000);
        } while (true);
    }

    private static function readPrivateFile(string $path, array $stat, int $limit, bool $snapshot = false): string|false
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return false;
        }
        try {
            if ($snapshot) {
                // A writer can rename a new snapshot between the path check and open.
                $opened = @fstat($handle);
                if ($opened === false || $opened['uid'] !== $stat['uid'] || $opened['mode'] !== $stat['mode']
                    || $opened['size'] > self::MAX_JOURNAL_BYTES
                    || ! @flock($handle, LOCK_SH)) {
                    return false;
                }
            } elseif (! SecureFile::sameFile($handle, $stat)) {
                return false;
            }
            return @stream_get_contents($handle, $limit);
        } finally {
            fclose($handle);
        }
    }

    private static function publishKey(string $path): void
    {
        $contents = self::GUARD.bin2hex(random_bytes(self::KEY_BYTES));
        if (function_exists('link')) {
            $temp = self::keyTempPrefix($path).bin2hex(random_bytes(8)).self::TEMP_SUFFIX;
            if (! self::writeExclusive($temp, $contents, self::keyCreateFailed(...))) {
                throw self::keyCreateFailed();
            }
            // A hard link publishes the complete file without overwriting a winner.
            $linked = @link($temp, $path);
            @unlink($temp);
            if ($linked) {
                return;
            }
        }

        // PHP exposes no errno for link(). A destination that now exists will
        // be validated by the caller. Otherwise try an exclusive create.
        clearstatcache(true, $path);
        if (@lstat($path) === false) {
            self::writeExclusive($path, $contents, self::keyCreateFailed(...));
        }
    }

    private static function keyTempPrefix(string $path): string
    {
        return substr($path, 0, -4).'.';
    }

    private static function removeStaleKeyTemps(string $path): void
    {
        $dir = dirname($path);
        $prefix = basename(self::keyTempPrefix($path));
        $pattern = '/\A'.preg_quote($prefix, '/').'[0-9a-f]{16}'.preg_quote(self::TEMP_SUFFIX, '/').'\z/';
        $cutoff = time() - 3600;
        foreach (@scandir($dir) ?: [] as $file) {
            if (preg_match($pattern, $file) !== 1) {
                continue;
            }
            $temp = $dir.'/'.$file;
            clearstatcache(true, $temp);
            $stat = @lstat($temp);
            if ($stat !== false && ($stat['mode'] & 0170000) === 0100000 && $stat['mtime'] < $cutoff) {
                @unlink($temp);
            }
        }
    }

    /** @param callable(): ModMenuException $failed */
    private static function writeExclusive(string $path, string $contents, callable $failed): bool
    {
        $mask = umask(0077);
        try {
            $handle = @fopen($path, 'xb');
        } finally {
            umask($mask);
        }
        if ($handle === false) {
            return false;
        }

        $written = @chmod($path, 0600)
            && @fwrite($handle, $contents) === strlen($contents)
            && @fflush($handle)
            && (! function_exists('fsync') || @fsync($handle));
        $closed = @fclose($handle);
        if (! $written || ! $closed) {
            @unlink($path);
            throw $failed();
        }
        return true;
    }

    private static function syncDirectory(string $dir): bool
    {
        if (! function_exists('fsync') || ($handle = @fopen($dir, 'rb')) === false) {
            return false;
        }
        $synced = @fsync($handle);
        return @fclose($handle) && $synced;
    }

    private function path(): string
    {
        return $this->dir.'/'.$this->id.'.php';
    }

    private static function validLocks(mixed $locks): bool
    {
        if (! is_array($locks) || $locks === [] || ! array_is_list($locks)) {
            return false;
        }
        $seen = [];
        foreach ($locks as $name) {
            $key = is_string($name) ? PluginName::key($name) : null;
            if ($key === null || isset($seen[$key])) {
                return false;
            }
            $seen[$key] = true;
        }

        return true;
    }

    private static function validStep(array $step, bool $canCommit, bool $legacy): bool
    {
        $op = $step['op'] ?? null;
        if ($op === 'commit') {
            return $canCommit && self::hasKeys($step, ['op']);
        }
        if ($op === 'rmdir_if_empty') {
            return self::hasKeys($step, ['op', 'role']) && $step['role'] === 'disabled';
        }

        $name = $step['name'] ?? null;
        if (! is_string($name) || PluginName::key($name) === null) {
            return false;
        }
        $isSelf = PluginName::same($name, PluginManager::SELF);

        return match ($op) {
            'remove_copy' => ! $isSelf && ($legacy
                ? self::hasKeys($step, ['activated', 'name', 'op', 'role'])
                : self::hasKeys($step, ['activated', 'aside', 'name', 'op', 'role']) && self::isId($step['aside']))
                && $step['role'] === 'disabled' && is_bool($step['activated']),
            'restore_previous' => self::hasKeys($step, ['name', 'op', 'parked'])
                && ! $isSelf && self::isId($step['parked']),
            'repair_swap' => self::hasKeys($step, ['name', 'op']) && ! $isSelf,
            'move' => self::hasKeys(array_diff_key($step, ['new_copy' => true]), ['aside', 'from', 'name', 'op', 'to'])
                && self::isRole($step['from']) && self::isRole($step['to'])
                && self::isId($step['aside'])
                && (! array_key_exists('new_copy', $step) || ($step['new_copy'] === true && $step['from'] === 'active' && $step['to'] === 'disabled'))
                && (! $isSelf || $step['to'] === 'active'),
            'finalize' => ! $isSelf && ($legacy
                ? self::hasKeys($step, ['name', 'op', 'version'])
                    && is_string($step['version']) && preg_match('/\A[0-9A-Za-z.+-]{1,32}\z/', $step['version']) === 1
                : self::hasKeys($step, ['copy', 'name', 'op'])
                    && is_string($step['copy']) && preg_match('/\A[0-9a-f]{64}\z/', $step['copy']) === 1),
            default => false,
        };
    }

    private static function hasKeys(array $value, array $keys): bool
    {
        $actual = array_keys($value);
        sort($actual, SORT_STRING);
        return $actual === $keys;
    }

    private static function isId(mixed $id): bool
    {
        return is_string($id) && preg_match('/\A[0-9a-f]{16}\z/', $id) === 1;
    }

    private static function isRole(mixed $role): bool
    {
        return $role === 'active' || $role === 'disabled';
    }

    private static function damaged(): JournalDamaged
    {
        return new JournalDamaged();
    }

    private static function writeFailed(): ModMenuException
    {
        return new ModMenuException(t('ModMenu could not write its operation journal.'));
    }

    private static function keyCreateFailed(): ModMenuException
    {
        return new ModMenuException(t('ModMenu could not create its journal key in the plugins folder.'));
    }
}
