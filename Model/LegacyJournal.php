<?php

namespace Kanboard\Plugin\ModMenu\Model;

use Kanboard\Plugin\ModMenu\Exception\JournalDamaged;
use Kanboard\Plugin\ModMenu\Exception\ModMenuException;

/** @deprecated Remove in 1.12 */
final class LegacyJournal
{
    private const GUARD = "<?php exit; ?>\n";
    private const TOMBSTONE = self::GUARD.'xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx';
    private const MARKER_PREFIX = '.modmenu-journal-open-';
    private const MAX_JOURNAL_BYTES = 256 * 1024;

    public static function hasPending(string $legacyDir, string $keyFile): bool
    {
        // Markerless v3 journals still need to be quarantined.
        return self::markerIds(dirname($keyFile)) !== [] || self::journalIds($legacyDir) !== [];
    }

    /**
     * The caller holds recover.lock, and only runs recovery after import returns.
     *
     * @return list<string> Notices for damaged journals that were set aside.
     */
    public static function importAll(string $legacyDir, string $keyFile, string $journalDir): array
    {
        $pluginsDir = dirname($keyFile);
        $markers = self::markerIds($pluginsDir);
        $journals = self::journalIds($legacyDir);
        $journalIds = array_fill_keys($journals, true);
        $messages = [];
        foreach (array_unique(array_merge($markers, $journals)) as $id) {
            $marker = $pluginsDir.'/'.self::MARKER_PREFIX.$id.'.php';
            $path = $legacyDir.'/'.$id.'.json';
            $hasJournal = isset($journalIds[$id]);

            try {
                $adopted = OperationJournal::load($journalDir, $id, $keyFile);
            } catch (JournalDamaged) {
                $adopted = null;
            }
            if ($adopted?->legacy) {
                // A crash can leave the legacy JSON even after the marker was tombstoned.
                OperationJournal::adopt($journalDir, $id, $adopted->locks, $adopted->steps(), $keyFile);
            } elseif (! $hasJournal) {
                self::retireOrphan($marker, $id);
                continue;
            } else {
                try {
                    [$locks, $steps] = self::read($path, $marker, $id, $keyFile);
                } catch (JournalDamaged) {
                    self::retireMarker($marker, $id);
                    if (! @rename($path, $legacyDir.'/'.$id.'.invalid')) {
                        throw self::retirementFailed($id, basename($path));
                    }
                    self::syncDirectory($legacyDir);
                    $messages[] = t('A damaged ModMenu journal was set aside: %s', $id);
                    continue;
                }
                OperationJournal::adopt($journalDir, $id, $locks, $steps, $keyFile);
            }

            self::retireMarker($marker, $id);
            if ($hasJournal) {
                if (! @unlink($path)) {
                    throw self::retirementFailed($id, basename($path));
                }
                self::syncDirectory($legacyDir);
            }
        }
        return $messages;
    }

    /** @return list<string> */
    private static function markerIds(string $pluginsDir): array
    {
        $ids = [];
        foreach (@scandir($pluginsDir) ?: [] as $file) {
            if (preg_match('/\A'.self::MARKER_PREFIX.'([0-9a-f]{16})\.php\z/', $file, $matches) === 1) {
                $ids[] = $matches[1];
            }
        }
        return $ids;
    }

    /** @return list<string> */
    private static function journalIds(string $dir): array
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
            if (preg_match('/\A([0-9a-f]{16})\.json\z/', $file, $matches) === 1) {
                $ids[] = $matches[1];
            }
        }
        return $ids;
    }

    private static function read(string $path, string $marker, string $id, string $keyFile): array
    {
        try {
            $document = json_decode(self::readFile($path, self::MAX_JOURNAL_BYTES), false, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new JournalDamaged();
        }
        $fields = array_keys((array) $document);
        sort($fields, SORT_STRING);
        if (! is_object($document) || $fields !== ['id', 'locks', 'mac', 'nonce', 'steps', 'v']
            || $document->v !== 3 || $document->id !== $id
            || ! is_string($document->nonce) || ! is_string($document->mac)
            || preg_match('/\A[0-9a-f]{32}\z/', $document->nonce) !== 1
            || self::readFile($marker, strlen(self::TOMBSTONE)) !== self::GUARD.$document->nonce) {
            throw new JournalDamaged();
        }

        $steps = OperationJournal::authenticateLegacySteps(
            ['v' => 3, 'id' => $id, 'nonce' => $document->nonce, 'locks' => $document->locks, 'steps' => $document->steps],
            $document->mac,
            $keyFile
        );
        return [$document->locks, $steps];
    }

    private static function readFile(string $path, int $limit): string
    {
        $stat = SecureFile::inspect($path, false, self::damaged(...));
        if ($stat === null || ($stat['mode'] & 07777) !== 0600 || $stat['size'] > $limit
            || ($handle = @fopen($path, 'rb')) === false) {
            throw new JournalDamaged();
        }

        try {
            $contents = SecureFile::sameFile($handle, $stat) ? @stream_get_contents($handle, $limit + 1) : false;
            if ($contents === false || strlen($contents) > $limit) {
                throw new JournalDamaged();
            }
            return $contents;
        } finally {
            fclose($handle);
        }
    }

    private static function retireOrphan(string $marker, string $id): void
    {
        clearstatcache(true, $marker);
        $stat = @lstat($marker);
        if ($stat === false) {
            return;
        }
        if (($stat['mode'] & 0170000) !== 0100000) {
            self::retireMarker($marker, $id);
        } elseif ($stat['mtime'] < time() - 3600) {
            try {
                self::retireMarker($marker, $id);
            } catch (ModMenuException) {
                // Retry orphan cleanup on the next scan.
            }
        }
    }

    private static function retireMarker(string $path, string $id): void
    {
        $failed = static fn () => self::retirementFailed($id, basename($path));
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

    private static function syncDirectory(string $dir): void
    {
        if (function_exists('fsync') && ($handle = @fopen($dir, 'rb')) !== false) {
            @fsync($handle);
            @fclose($handle);
        }
    }

    private static function damaged(): JournalDamaged
    {
        return new JournalDamaged();
    }

    private static function retirementFailed(string $id, string $file): ModMenuException
    {
        return new ModMenuException(t('ModMenu could not set aside a damaged operation journal: %s', $id.' ('.$file.')'));
    }
}
