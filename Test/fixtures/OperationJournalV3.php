<?php

namespace Kanboard\Plugin\ModMenu\Test\Fixtures;

use Kanboard\Plugin\ModMenu\Exception\JournalDamaged;
use Kanboard\Plugin\ModMenu\Exception\ModMenuException;
use Kanboard\Plugin\ModMenu\Model\PluginName;
use Kanboard\Plugin\ModMenu\Model\PrivateState;
use Kanboard\Plugin\ModMenu\Model\SecureFile;
use Pimple\Container;

/**
 * The caller holds the plugin locks while writing. A recovery scan can read
 * the last published snapshot to find the locks, then reload under those
 * locks before applying any steps.
 * A DATA_DIR writer can still delete an open journal or replace it with an
 * earlier snapshot of that same open journal, suppressing or shortening recovery.
 */
final class OperationJournal
{
    public const KEY_FILE = '.modmenu-journal-key.php';

    private const VERSION = 3;
    private const MAX_JOURNAL_BYTES = 256 * 1024;
    private const KEY_BYTES = 32;
    private const NONCE_BYTES = 16;
    private const GUARD = "<?php exit; ?>\n";
    private const TOMBSTONE = self::GUARD.'xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx';
    private const KEY_TEMP_SUFFIX = '.tmp.php';
    private const MARKER_PREFIX = '.modmenu-journal-open-';

    private function __construct(
        private readonly string $dir,
        private readonly string $id,
        private readonly string $pluginsDir,
        private readonly string $key,
        private readonly string $nonce,
        public readonly array $locks,
        private array $steps = []
    ) {
    }

    public static function defaultDir(Container $container): string
    {
        return PrivateState::defaultDir($container).'/journal';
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
        $nonce = bin2hex(random_bytes(self::NONCE_BYTES));
        $pluginsDir = dirname($keyFile);
        $marker = self::markerPath($pluginsDir, $id);
        if (! self::writeExclusive($marker, self::GUARD.$nonce, self::writeFailed(...))) {
            throw self::writeFailed();
        }
        // Make the marker and key directory entries durable before the journal.
        self::syncDirectory($pluginsDir);

        $journal = new self($dir, $id, $pluginsDir, $key, $nonce, $lockNames);
        try {
            $journal->write([]);
        } catch (\Throwable $e) {
            @unlink($marker);
            self::syncDirectory($pluginsDir);
            throw $e;
        }

        return $journal;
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
        $failed = static fn () => new ModMenuException(t('ModMenu could not close its operation journal.'));
        if (SecureFile::inspect($this->dir, true, self::damaged(...)) === null) {
            throw $failed();
        }
        self::retireMarker(self::markerPath($this->pluginsDir, $this->id), $failed);
        if (! @unlink($this->path())) {
            throw $failed();
        }
        self::syncDirectory($this->dir);
    }

    public static function quarantine(string $dir, string $id, string $keyFile): bool
    {
        if (! self::isId($id)) {
            return false;
        }
        try {
            self::retireMarker(self::markerPath(dirname($keyFile), $id), self::writeFailed(...));
        } catch (ModMenuException) {
            return false;
        }
        if (! @rename($dir.'/'.$id.'.json', $dir.'/'.$id.'.invalid')) {
            return false;
        }
        self::syncDirectory($dir);
        return true;
    }

    public static function removeStaleMarkers(string $dir, string $keyFile): void
    {
        $pluginsDir = dirname($keyFile);
        $pattern = '/\A'.preg_quote(self::MARKER_PREFIX, '/').'([0-9a-f]{16})\.php\z/';
        $cutoff = time() - 3600;
        foreach (@scandir($pluginsDir) ?: [] as $file) {
            if (preg_match($pattern, $file, $matches) !== 1) {
                continue;
            }
            $marker = $pluginsDir.'/'.$file;
            clearstatcache(true, $marker);
            $stat = @lstat($marker);
            if ($stat === false || ($stat['mode'] & 0170000) !== 0100000 || $stat['mtime'] >= $cutoff) {
                continue;
            }
            $journal = $dir.'/'.$matches[1].'.json';
            clearstatcache(true, $journal);
            if (@lstat($journal) === false) {
                try {
                    self::retireMarker($marker, self::writeFailed(...));
                } catch (ModMenuException) {
                    // Retry orphan cleanup on the next scan.
                }
            }
        }
    }

    private static function markerPath(string $pluginsDir, string $id): string
    {
        return $pluginsDir.'/'.self::MARKER_PREFIX.$id.'.php';
    }

    /** @param callable(): ModMenuException $failed */
    private static function retireMarker(string $path, callable $failed): void
    {
        try {
            $stat = SecureFile::inspect($path, false, self::damaged(...));
        } catch (JournalDamaged) {
            $stat = false;
        }
        if ($stat === null) {
            return;
        }
        if ($stat === false || ($stat['mode'] & 07777) !== 0600) {
            // Unsafe markers cannot authorize recovery. Remove the entry without opening it.
            if (! @unlink($path)) {
                throw $failed();
            }
            self::syncDirectory(dirname($path));
            return;
        }
        if (! function_exists('fsync') || ($handle = @fopen($path, 'r+b')) === false) {
            throw $failed();
        }

        try {
            $length = strlen(self::TOMBSTONE);
            if (! SecureFile::sameFile($handle, $stat)
                || ($original = @stream_get_contents($handle, $length + 1)) === false
                || strlen($original) > $length || ! @rewind($handle)) {
                throw $failed();
            }

            // The marker must stay retired even if a crash restores its directory entry.
            if (@fwrite($handle, self::TOMBSTONE) !== $length || ! @fflush($handle) || ! @fsync($handle)) {
                // Restore the live marker so recovery can retry after a failed write or sync.
                if (@rewind($handle) && @fwrite($handle, $original) === strlen($original)
                    && @ftruncate($handle, strlen($original)) && @fflush($handle)) {
                    @fsync($handle);
                }
                throw $failed();
            }

            $current = SecureFile::inspect($path, false, $failed);
            if ($current === null || ! SecureFile::sameFile($handle, $current) || ! @unlink($path)) {
                throw $failed();
            }
        } finally {
            fclose($handle);
        }
        self::syncDirectory(dirname($path));
    }

    /** @return list<string> */
    public static function pending(string $dir): array
    {
        if (SecureFile::inspect($dir, true, self::damaged(...)) === null) {
            return [];
        }

        $files = @scandir($dir);
        if ($files === false) {
            throw new JournalDamaged();
        }

        $ids = [];
        foreach ($files as $file) {
            if (str_ends_with($file, '.json') && self::isId($id = substr($file, 0, -5))) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    public static function load(string $dir, string $id, string $keyFile): self
    {
        $journal = self::readAuthenticated($dir, $id, $keyFile);
        $marker = self::readGuardedHex(self::markerPath($journal->pluginsDir, $id), self::NONCE_BYTES);
        if ($marker !== $journal->nonce) {
            throw new JournalDamaged();
        }

        return $journal;
    }

    /** @return list<string> Authenticated lock names even if the writer has removed the marker. */
    public static function recoveryLocks(string $dir, string $id, string $keyFile): array
    {
        return self::readAuthenticated($dir, $id, $keyFile)->locks;
    }

    private static function readAuthenticated(string $dir, string $id, string $keyFile): self
    {
        if (! self::isId($id) || SecureFile::inspect($dir, true, self::damaged(...)) === null) {
            throw new JournalDamaged();
        }

        $path = $dir.'/'.$id.'.json';
        $stat = SecureFile::inspect($path, false, self::damaged(...));
        if ($stat === null || ($stat['mode'] & 07777) !== 0600 || $stat['size'] > self::MAX_JOURNAL_BYTES
            || ($json = @file_get_contents($path, false, null, 0, self::MAX_JOURNAL_BYTES + 1)) === false
            || strlen($json) > self::MAX_JOURNAL_BYTES) {
            throw new JournalDamaged();
        }

        try {
            $document = json_decode($json, false, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new JournalDamaged();
        }

        if (! is_object($document)
            || ! self::hasKeys((array) $document, ['id', 'locks', 'mac', 'nonce', 'steps', 'v'])
            || $document->v !== self::VERSION || $document->id !== $id
            || ! self::validLocks($document->locks) || ! is_array($document->steps)
            || ! is_string($document->mac) || ! is_string($document->nonce)) {
            throw new JournalDamaged();
        }

        $steps = [];
        $last = array_key_last($document->steps);
        foreach ($document->steps as $i => $step) {
            if (! is_object($step) || ! self::validStep((array) $step, $i === $last)) {
                throw new JournalDamaged();
            }
            $steps[] = (array) $step;
        }

        $key = self::readKey($keyFile);
        if ($key === null || ! hash_equals(self::mac(self::document($id, $document->nonce, $document->locks, $steps), $key), $document->mac)) {
            throw new JournalDamaged();
        }

        return new self($dir, $id, dirname($keyFile), $key, $document->nonce, $document->locks, $steps);
    }

    private function writeStep(int $i, array $step): void
    {
        if ($this->isCommitted() || ! self::validStep($step, $i === count($this->steps))) {
            throw self::writeFailed();
        }

        $steps = $this->steps;
        $steps[$i] = $step;
        $this->write($steps);
        $this->steps = $steps;
    }

    private function write(array $steps): void
    {
        SecureFile::ensureDir($this->dir, self::damaged(...), self::writeFailed(...));
        $path = $this->path();
        $temp = $path.'.tmp';
        $document = self::document($this->id, $this->nonce, $this->locks, $steps);
        $document['mac'] = self::mac($document, $this->key);
        $contents = json_encode($document, JSON_THROW_ON_ERROR);
        if (strlen($contents) > self::MAX_JOURNAL_BYTES || ! self::writeExclusive($temp, $contents, self::writeFailed(...))) {
            throw self::writeFailed();
        }
        if (! @rename($temp, $path)) {
            @unlink($temp);
            throw self::writeFailed();
        }
        self::syncDirectory($this->dir);
    }

    private static function document(string $id, string $nonce, array $locks, array $steps): array
    {
        return ['v' => self::VERSION, 'id' => $id, 'nonce' => $nonce, 'locks' => $locks, 'steps' => $steps];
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
                || ($contents = self::readSameFile($path, $stat, $length + 1)) === false) {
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

    private static function readSameFile(string $path, array $stat, int $limit): string|false
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return false;
        }
        try {
            return SecureFile::sameFile($handle, $stat) ? @stream_get_contents($handle, $limit) : false;
        } finally {
            fclose($handle);
        }
    }

    private static function publishKey(string $path): void
    {
        $contents = self::GUARD.bin2hex(random_bytes(self::KEY_BYTES));
        if (function_exists('link')) {
            $temp = self::keyTempPrefix($path).bin2hex(random_bytes(8)).self::KEY_TEMP_SUFFIX;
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
        $pattern = '/\A'.preg_quote($prefix, '/').'[0-9a-f]{16}'.preg_quote(self::KEY_TEMP_SUFFIX, '/').'\z/';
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

    private static function syncDirectory(string $dir): void
    {
        if (function_exists('fsync') && ($handle = @fopen($dir, 'rb')) !== false) {
            @fsync($handle);
            @fclose($handle);
        }
    }

    private function path(): string
    {
        return $this->dir.'/'.$this->id.'.json';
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

    private static function validStep(array $step, bool $canCommit): bool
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
        $isSelf = PluginName::same($name, 'ModMenu');

        return match ($op) {
            'remove_copy' => self::hasKeys($step, ['activated', 'name', 'op', 'role'])
                && $step['role'] === 'disabled' && ! $isSelf && is_bool($step['activated']),
            'restore_previous' => self::hasKeys($step, ['name', 'op', 'parked'])
                && ! $isSelf && self::isId($step['parked']),
            'repair_swap' => self::hasKeys($step, ['name', 'op']) && ! $isSelf,
            'move' => self::hasKeys(array_diff_key($step, ['new_copy' => true]), ['aside', 'from', 'name', 'op', 'to'])
                && self::isRole($step['from']) && self::isRole($step['to'])
                && self::isId($step['aside'])
                && (! array_key_exists('new_copy', $step) || ($step['new_copy'] === true && $step['from'] === 'active' && $step['to'] === 'disabled'))
                && (! $isSelf || $step['to'] === 'active'),
            'finalize' => self::hasKeys($step, ['name', 'op', 'version'])
                && ! $isSelf && is_string($step['version']) && preg_match('/\A[0-9A-Za-z.+-]{1,32}\z/', $step['version']) === 1,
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
