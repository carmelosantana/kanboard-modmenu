<?php

namespace Kanboard\Plugin\ModMenu\Model;

use Kanboard\Plugin\ModMenu\Exception\JournalDamaged;
use Kanboard\Plugin\ModMenu\Exception\ModMenuException;
use Pimple\Container;

/**
 * The caller holds the plugin locks while writing. A recovery scan can read
 * the last published snapshot to find the locks, then reload under those
 * locks before applying any steps.
 */
final class OperationJournal
{
    private const VERSION = 1;

    private function __construct(
        private readonly string $dir,
        private readonly string $id,
        public readonly array $locks,
        private array $steps = []
    ) {
    }

    public static function defaultDir(Container $container): string
    {
        return PrivateState::defaultDir($container).'/journal';
    }

    public static function begin(string $dir, array $lockNames): self
    {
        if (! self::validLocks($lockNames)) {
            throw self::writeFailed();
        }

        $journal = new self($dir, bin2hex(random_bytes(8)), $lockNames);
        $journal->write([]);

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
        if (SecureFile::inspect($this->dir, true, self::damaged(...)) === null
            || ! @unlink($this->path())) {
            throw new ModMenuException(t('ModMenu could not close its operation journal.'));
        }
        $this->syncDirectory();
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

    public static function load(string $dir, string $id): self
    {
        if (! self::isId($id) || SecureFile::inspect($dir, true, self::damaged(...)) === null) {
            throw new JournalDamaged();
        }

        $path = $dir.'/'.$id.'.json';
        $stat = SecureFile::inspect($path, false, self::damaged(...));
        if ($stat === null || ($stat['mode'] & 07777) !== 0600
            || ($json = @file_get_contents($path)) === false) {
            throw new JournalDamaged();
        }

        try {
            $document = json_decode($json, false, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new JournalDamaged();
        }

        if (! is_object($document)
            || ! self::hasKeys((array) $document, ['id', 'locks', 'steps', 'v'])
            || $document->v !== self::VERSION || $document->id !== $id
            || ! self::validLocks($document->locks) || ! is_array($document->steps)) {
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

        return new self($dir, $id, $document->locks, $steps);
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
        $json = json_encode([
            'v' => self::VERSION,
            'id' => $this->id,
            'locks' => $this->locks,
            'steps' => $steps,
        ], JSON_THROW_ON_ERROR);

        $mask = umask(0077);
        try {
            $handle = @fopen($temp, 'xb');
        } finally {
            umask($mask);
        }
        if ($handle === false) {
            throw self::writeFailed();
        }

        $written = @chmod($temp, 0600)
            && @fwrite($handle, $json) === strlen($json)
            && @fflush($handle)
            && (! function_exists('fsync') || @fsync($handle));
        $closed = @fclose($handle);
        if (! $written || ! $closed || ! @rename($temp, $path)) {
            @unlink($temp);
            throw self::writeFailed();
        }
        $this->syncDirectory();
    }

    private function syncDirectory(): void
    {
        if (function_exists('fsync') && ($handle = @fopen($this->dir, 'rb')) !== false) {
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
        $isSelf = PluginName::same($name, PluginManager::SELF);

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
}
