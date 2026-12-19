<?php

namespace Kanboard\Plugin\ModMenu\Model;

use Kanboard\Core\Base;
use Kanboard\Plugin\ModMenu\Exception\JournalDamaged;
use Kanboard\Plugin\ModMenu\Exception\ModMenuException;
use Kanboard\Plugin\ModMenu\Exception\PrivateStateDamaged;

/**
 * The ModMenu engine: enumerate installed plugins (active + disabled),
 * enable/disable by moving folders, uninstall, and install from a URL or
 * uploaded file. Every install/update is staged and verified (PluginSwap)
 * before it replaces anything. ModMenu updates itself through that same
 * verified swap, but never disables or removes itself.
 *
 * "Installed" state needs no DB table: a plugin is ACTIVE if its folder is in
 * PLUGINS_DIR (loaded by Kanboard at bootstrap) and DISABLED if its folder is
 * parked in DATA_DIR/modmenu_disabled (outside the scan path).
 */
class PluginManager extends Base
{
    const SELF = 'ModMenu';
    const MIGRATION_PLAN_CHANGED = 1;
    const PLUGIN_RECOVERY_PENDING = 3;
    const MIGRATION_PLAN_CHANGED_MESSAGE = 'The plan changed since you confirmed it. Review it again.';
    const MIGRATION_SELF_UPDATE_MESSAGE = "A migration can't update ModMenu itself. Update ModMenu first, then migrate.";
    const DEPENDENCY_SELF_UPDATE_MESSAGE = 'Update ModMenu first, then retry this change.';
    const PRIVATE_UNAVAILABLE = 'Private source unavailable';
    const ADOPT_OR_DISMISS = 'Listed by a private source: adopt or dismiss';
    const NOT_BOUND = '%s is not bound to a private source, so there is nothing to unbind.';
    const LISTED_AS = 'The directory lists this plugin as "%s", not "%s". Nothing was installed.';
    const INSTALLED_DUPLICATE = 'Two installed folders share the name %s; remove one first';
    const NOT_LISTED = '%s is not listed by this private source';

    private const PLUGIN_LOCK_BUSY = 2;
    private const MOVE_ASIDE_PREFIX = '/.modmenu-move-';

    /** @var string */
    private $activeDir;

    /** @var string */
    private $disabledDir;

    private ?ArchiveDownloader $archiveDownloader = null;

    private array $catalog = [];

    private ?MutationGuard $guard = null;

    private ?string $migrationCleanupJournalId = null;

    /** @var array<string, resource> Plugin locks held by withPluginLocks, keyed by PluginName::key(). */
    private array $heldLocks = [];

    private array $ownedJournals = [];
    private bool $recovering = false;

    /** @var array<string, string> Aside IDs for journalled enable/disable calls. */
    private array $moveAsides = [];

    private function activeDir(): string
    {
        return $this->activeDir ?? PLUGINS_DIR;
    }

    private function disabledDir(): string
    {
        return $this->disabledDir ?? (DATA_DIR . DIRECTORY_SEPARATOR . 'modmenu_disabled');
    }

    public function setDirectories(string $activeDir, string $disabledDir): self
    {
        $this->activeDir = $activeDir;
        $this->disabledDir = $disabledDir;
        return $this;
    }

    public function setArchiveDownloader(ArchiveDownloader $downloader): self
    {
        $this->archiveDownloader = $downloader;
        return $this;
    }

    /**
     * The catalog later installs read entries from, and the guard built from
     * the same fetch. Without a guard, catalog mutations run only while there
     * is no private state (MutationGuard::withoutPrivateState()).
     */
    public function setCatalog(array $catalog, ?MutationGuard $guard = null): self
    {
        $this->catalog = $catalog;
        $this->guard = $guard;
        return $this;
    }

    private function guard(): MutationGuard
    {
        return $this->guard ??= MutationGuard::withoutPrivateState($this->container);
    }

    protected function privateState(): PrivateState
    {
        return new PrivateState($this->container);
    }

    /**
     * Installed folder names grouped by PluginName::key(); two names under one
     * key mean neither can be installed, updated, adopted or bound.
     *
     * @return array<string, string[]>
     */
    public function installedKeys(): array
    {
        $keys = [];
        foreach ($this->listInstalled() as $p) {
            $key = PluginName::key((string) $p['name']);
            if ($key !== null) {
                $keys[$key][] = (string) $p['name'];
            }
        }
        return $keys;
    }

    public function isConfigured(): bool
    {
        return is_writable($this->activeDir()) && extension_loaded('zip');
    }

    public function notConfiguredReason(): string
    {
        if (! extension_loaded('zip')) {
            return t('The PHP "zip" extension is not installed, so ModMenu cannot unpack plugins.');
        }
        if (! is_writable($this->activeDir())) {
            return t('The plugins directory is not writable, so ModMenu cannot install or move plugins.');
        }
        return '';
    }

    public function listInstalled(): array
    {
        $plugins = array_merge(
            $this->scanDir($this->activeDir(), 'active'),
            $this->scanDir($this->disabledDir(), 'disabled')
        );
        usort($plugins, static fn ($a, $b) => strcasecmp($a['name'], $b['name']));
        return $plugins;
    }

    public function installedMap(): array
    {
        $map = [];
        foreach ($this->listInstalled() as $p) {
            $map[$p['name']] = [
                'version' => $p['version'],
                'status' => $p['status'],
                'replaces' => $p['replaces'],
                'deprecated' => $p['deprecated'],
            ];
        }
        return $map;
    }

    public function enable(string $name): void
    {
        // guardSelf() is intentionally omitted: ModMenu is always active and can
        // never be in the disabled dir, so re-enabling it is impossible in practice
        // and harmless in theory — no protection is needed here.
        $this->withPluginLock($name, fn () => $this->move($name, $this->disabledDir(), $this->activeDir(), $this->moveAsides[$name] ?? null));
    }

    public function disable(string $name, ?string $replacement = null): void
    {
        $this->guardName($name);
        $this->guardSelf($name);
        $this->withPluginLock($name, function () use ($name, $replacement): void {
            $this->assertNoActiveDependents($name, $replacement);
            $this->move($name, $this->activeDir(), $this->disabledDir(), $this->moveAsides[$name] ?? null);
        });
    }

    /**
     * The successor $old names, spelled as its installed folder, else as its
     * catalog entry ($catalog, or the catalog set on this manager): names
     * compare by PluginName::key().
     */
    public function migrationSuccessor(string $old, ?array $catalog = null): string
    {
        $map = $this->installedMap();
        $successor = $map[$old]['deprecated']['superseded_by'] ?? null;
        if ($successor === null || PluginName::same($successor, $old)) {
            throw new ModMenuException(t('%s has no successor to migrate to.', $old));
        }
        $this->guardName($successor);
        return PluginName::find($map, $successor) ?? PluginName::find($catalog ?? $this->catalog, $successor) ?? $successor;
    }

    /** Check that migration can obtain its successor, without downloading it. */
    public function prepareMigration(string $old, array $catalog): string
    {
        $successor = $this->migrationSuccessor($old, $catalog);
        $this->guardSelf($old);
        if (! isset($this->installedMap()[$successor]) && empty(self::entryIn($catalog, $successor)['download'])) {
            throw new ModMenuException(t('%s is not in the plugin directory, so nothing changed.', $successor));
        }
        return $successor;
    }

    public function migrationCheck(string $old, string $successor, array $catalog): array
    {
        $map = $this->installedMap();
        $install = ! isset($map[$successor]);
        $map[$old]['status'] = 'disabled';
        $entry = self::entryIn($catalog, $successor);
        $requires = $this->installedPluginsDeps()[$successor]['requires']
            ?? self::normalizeDeps($entry['requires'] ?? []);
        $check = $this->forwardCheck($requires, $catalog, $map, self::privateSourceOf($entry));
        $selfUpdate = ($install && $successor === self::SELF) || self::planUpdatesModMenu($check['plan']);
        foreach ($check['plan'] as $step) {
            // Dependencies cannot activate either side ahead of the switch.
            if (in_array($step['plugin'], [$old, $successor], true)) {
                $check['blocked'] = true;
            }
        }

        $steps = [];
        if ($install) {
            $steps[] = ['plugin' => $successor, 'action' => 'install', 'download' => $entry['download'] ?? null];
        }
        $steps = array_merge($steps, $check['plan']);
        $steps[] = ['plugin' => $old, 'action' => 'disable'];
        $steps[] = ['plugin' => $successor, 'action' => 'enable'];

        $check['blocked'] = $check['blocked'] || $selfUpdate || ($install && empty($entry['download']));
        return $check + [
            'install' => $install,
            'self_update' => $selfUpdate,
            'plan_digest' => $this->planDigest($steps, $successor, $catalog),
        ];
    }

    public function planDigest(array $plan, string $successor, array $catalog, array $conflicts = []): string
    {
        $steps = [];
        foreach ($plan as $step) {
            $plugin = $step['plugin'];
            $download = $step['download'] ?? null;
            $entry = self::entryIn($catalog, (string) $plugin);
            $steps[] = [
                'plugin' => $plugin,
                'action' => $step['action'],
                'download' => $download,
                'sha256' => $download === null ? null : ($entry['sha256'] ?? null),
                'min_version' => $step['min_version'] ?? null,
                'private' => ! empty($entry['private']),
                'source_id' => $entry['source_id'] ?? null,
            ];
        }
        $conflicts = array_values(array_unique(array_filter($conflicts, static fn ($name) => is_string($name) && $name !== '')));
        sort($conflicts, SORT_STRING);
        $entry = self::entryIn($catalog, $successor);
        return hash('sha256', json_encode([
            'successor' => $successor,
            'download' => $entry['download'] ?? null,
            'sha256' => $entry['sha256'] ?? null,
            'private' => ! empty($entry['private']),
            'source_id' => $entry['source_id'] ?? null,
            'conflicts' => $conflicts,
            'steps' => $steps,
        ], JSON_THROW_ON_ERROR));
    }

    public function assertMigrationConflicts(string $old, string $successor, array $catalog): void
    {
        $entry = self::entryIn($catalog, $successor) ?? [];
        $conflicts = array_diff($this->activeConflicts($successor, $entry['conflicts'] ?? [], $entry['replaces'] ?? []), [$old]);
        if ($conflicts !== []) {
            throw new ModMenuException(t('%s conflicts with %s. Disable them first.', $successor, implode(', ', $conflicts)));
        }
    }

    /**
     * Lock the old plugin, its successor and every plugin in the dependency
     * plan up front, then re-check: a plan that now needs another plugin is
     * refused rather than extended.
     */
    public function migrate(string $old, array $catalog, bool $dependenciesConfirmed = false, ?string $confirmedDigest = null, ?MutationGuard $guard = null): string
    {
        $this->migrationCleanupJournalId = null;
        $this->setCatalog($catalog, $guard ?? $this->guard);
        $this->guard()->assertCanStart();
        $this->guardName($old);
        $successor = $this->migrationSuccessor($old, $catalog);
        $this->guardSelf($old);
        $plan = $this->migrationCheck($old, $successor, $catalog)['plan'];
        $names = array_merge([$old, $successor], self::planPlugins($plan));

        return $this->withPluginLocks($names, fn (): string => $this->guard()->underCatalog(function () use ($old, $successor, $catalog, $dependenciesConfirmed, $confirmedDigest): string {
            $check = $this->migrationCheck($old, $successor, $catalog);
            if ($this->migrationSuccessor($old, $catalog) !== $successor || ! $this->holdsLocks(self::planPlugins($check['plan']))) {
                throw new ModMenuException(t(self::MIGRATION_PLAN_CHANGED_MESSAGE), self::MIGRATION_PLAN_CHANGED);
            }
            $this->runMigration($old, $successor, $catalog, $dependenciesConfirmed, $confirmedDigest, $check);
            return $successor;
        }));
    }

    private function runMigration(string $old, string $successor, array $catalog, bool $dependenciesConfirmed, ?string $confirmedDigest, array $check): void
    {
        if ($confirmedDigest !== null && ! hash_equals($check['plan_digest'], $confirmedDigest)) {
            throw new ModMenuException(t(self::MIGRATION_PLAN_CHANGED_MESSAGE), self::MIGRATION_PLAN_CHANGED);
        }
        if ($check['self_update']) {
            throw new ModMenuException(e(self::MIGRATION_SELF_UPDATE_MESSAGE));
        }
        $this->prepareMigration($old, $catalog);
        $doc = $this->privateState()->read();
        $this->assertPlanSources($check['plan'], $this->dependencySource($successor, $doc), $doc);
        $this->assertMigrationConflicts($old, $successor, $catalog);
        if ($check['blocked'] || (! $check['satisfied'] && ! $dependenciesConfirmed)) {
            throw new ModMenuException(t('"%s" has unmet requirements.', $successor));
        }

        $this->catalog = $catalog;
        $before = $this->installedMap();
        $journal = $this->beginJournal([$old, $successor, ...self::planPlugins($check['plan'])]);
        try {
            $disabled = $this->disabledDir();
            if (! is_dir($disabled)) {
                $this->recordStep($journal, ['op' => 'rmdir_if_empty', 'role' => 'disabled']);
                @mkdir($disabled, 0755, true);
            }
            if ($check['install']) {
                try {
                    $this->installForMigration((string) (self::entryIn($catalog, $successor)['download'] ?? ''), $successor, $journal);
                } catch (ModMenuException $e) {
                    throw new ModMenuException(
                        e("Couldn't install %s, so %s stays active.", htmlspecialchars($successor), htmlspecialchars($old)) . ' ' . $e->getMessage(),
                        0,
                        $e
                    );
                }
                $this->assertMigrationConflicts($old, $successor, $catalog);
                $this->assertMigrationRequirements($old, $successor, $catalog, $check['plan']);
            }

            $this->resolveDependencies($check['plan'], $journal);
            if ($check['plan'] !== []) {
                $this->assertMigrationRequirements($old, $successor);
                $this->assertMigrationConflicts($old, $successor, $catalog);
            }

            if ($before[$old]['status'] === 'active') {
                $this->moveWithUndo($journal, $old, 'disabled', 'active', fn () => $this->disable($old, $successor));
            }
            if (($before[$successor]['status'] ?? 'disabled') === 'disabled') {
                $this->moveWithUndo($journal, $successor, 'active', 'disabled', fn () => $this->enable($successor), newCopy: $check['install']);
            }
            $journal->record(['op' => 'commit']);
        } catch (\Throwable $e) {
            $errors = [$e->getMessage()];
            foreach (array_reverse($journal->steps()) as $step) {
                try {
                    $this->undoStep($step);
                } catch (\Throwable $rollbackError) {
                    $errors[] = $rollbackError->getMessage();
                }
            }
            $rolledBack = count($errors) === 1;
            if ($rolledBack) {
                try {
                    $this->closeJournal($journal);
                } catch (\Throwable $closeError) {
                    $errors[] = $closeError->getMessage();
                }
            }
            $message = $rolledBack
                ? e("Couldn't migrate %s to %s, so nothing changed.", htmlspecialchars($old), htmlspecialchars($successor))
                : e("Couldn't fully roll back the migration from %s to %s.", htmlspecialchars($old), htmlspecialchars($successor));
            $message .= ' ' . implode(' ', $errors);
            if (! $rolledBack) {
                $message .= ' ' . self::retryRepairMessage($journal->id);
            }
            throw new ModMenuException($message, 0, $e);
        }

        // The commit is published. Cleanup failures leave the journal for recovery.
        $this->journalRecorded(['op' => 'commit']);
        try {
            $this->finalizeCommitted($journal);
            $this->closeJournal($journal);
        } catch (\Throwable) {
            $this->migrationCleanupJournalId = $journal->id;
        }
    }

    public function migrationCleanupWarning(): string
    {
        return $this->migrationCleanupJournalId !== null
            ? t("The migration finished, but ModMenu couldn't remove an old copy (journal %s). Other plugins can still be changed. ModMenu retries the cleanup on each visit.", $this->migrationCleanupJournalId)
            : '';
    }

    /**
     * @param array{status: 'complete'|'busy'|'blocked', journals: array<string, array{outcome: string, plugins: list<string>, detail: string}>, folders: array<string, string>, changed: bool, cleanup_failed: list<string>}|null $recovery
     * @return list<string> Recovery notices for the current request.
     */
    public function recoverInterrupted(?array &$recovery = null): array
    {
        $recovery = ['status' => 'complete', 'journals' => [], 'folders' => [], 'changed' => false, 'cleanup_failed' => []];
        $keyFile = $this->journalKeyFile();
        $stateDir = OperationJournal::stateDir($keyFile);
        $dir = OperationJournal::journalDir($keyFile);
        $legacyDir = PrivateState::defaultDir($this->container).'/journal';
        $statePath = OperationJournal::STATE_DIR;
        $journalPath = $statePath . '/journal';
        $legacyPath = basename(dirname($legacyDir)) . '/journal';
        $damaged = static fn () => new JournalDamaged();
        $path = $statePath;
        try {
            SecureFile::inspect($stateDir, true, $damaged);
            $path = $journalPath;
            $pending = OperationJournal::pending($dir, $closed);
            $path = $legacyPath;
            $legacy = LegacyJournal::pending($legacyDir, $keyFile);
            if ($pending === [] && $legacy === [] && $closed === []) {
                // Expired temporary files can be removed without opening a recovery lock.
                $this->removeStaleJournalTemps($dir);
                return [];
            }

            $path = $statePath;
            SecureFile::ensureDir($stateDir, $damaged, $damaged);
            $path = $statePath . '/recover.lock';
            $lock = SecureFile::openLockFile($stateDir . '/recover.lock', $damaged, $damaged);
            try {
                if (! @flock($lock, LOCK_EX | LOCK_NB, $wouldBlock)) {
                    if (! $wouldBlock) {
                        throw $damaged();
                    }
                    foreach (array_unique(array_merge($pending, $legacy)) as $id) {
                        $plugins = $this->journalRecoveryPlugins($dir, $id);
                        self::recordRecoveryOutcome($recovery, $id, 'busy', $plugins);
                    }
                    return self::recoveryMessages($recovery);
                }

                $path = $legacyPath;
                $imports = LegacyJournal::importAll($legacyDir, $keyFile, $dir);
                foreach ($imports as $id => $result) {
                    self::recordRecoveryOutcome($recovery, $id, $result['outcome'], [], $result['detail']);
                }

                $path = $journalPath;
                $pending = OperationJournal::pending($dir, $closed);
                foreach ($closed as $id) {
                    OperationJournal::removeClosed($dir, $id);
                }
                foreach ($pending as $id) {
                    if (($imports[$id]['outcome'] ?? null) !== 'damaged_stuck') {
                        $this->recoverJournal($dir, $id, $recovery);
                        if ($recovery['folders'] !== []) {
                            return self::recoveryMessages($recovery);
                        }
                    }
                }
                $this->removeStaleJournalTemps($dir);
                // A writer can publish a journal while the initial set is repaired.
                foreach (array_diff(OperationJournal::pending($dir), $pending) as $id) {
                    $this->recoverJournal($dir, $id, $recovery);
                    if ($recovery['folders'] !== []) {
                        break;
                    }
                }
            } finally {
                fclose($lock);
            }
        } catch (ModMenuException) {
            self::recordRecoveryFolderFailure($recovery, $path, $path === $legacyPath ? 'data' : 'plugins');
        }
        return self::recoveryMessages($recovery);
    }

    private static function recordRecoveryFolderFailure(array &$recovery, string $path, string $base = 'plugins'): void
    {
        $recovery['folders'][$path] = self::recoveryPathMessage($path, $base);
        $recovery['status'] = 'blocked';
    }

    public static function recoveryHasCleanupFailures(array $recovery): bool
    {
        return ($recovery['cleanup_failed'] ?? []) !== []
            || array_any($recovery['journals'] ?? [], static fn (array $journal): bool => $journal['outcome'] === 'cleanup_pending');
    }

    private static function recoveryMessages(array $recovery): array
    {
        $messages = [];
        foreach ($recovery['journals'] as $id => ['outcome' => $outcome, 'plugins' => $plugins, 'detail' => $detail]) {
            $names = $plugins === [] ? e('unknown plugins') : implode(', ', $plugins);
            $messages[] = match ($outcome) {
                'busy' => t('ModMenu is still repairing an interrupted change (%s). Try again in a moment.', $names),
                'rollback_blocked' => t("ModMenu couldn't finish rolling back an interrupted change to %s (journal %s): %s Fix that, then open ModMenu's Installed page to retry.", $names, $id, $detail),
                'cleanup_pending' => t("An interrupted ModMenu change to %s finished, but ModMenu couldn't remove an old copy (journal %s): %s Other plugins can still be changed. ModMenu retries the cleanup on each visit.", $names, $id, $detail),
                'damaged' => t('A damaged ModMenu journal was set aside: %s', $id),
                'damaged_stuck' => $detail !== '' ? $detail : OperationJournal::damagedStuckMessage((string) $id),
                'finished' => t('An interrupted ModMenu change was finished: %s.', $names),
                'rolled_back' => t('An interrupted ModMenu change was rolled back: %s.', $names),
            };
        }
        return array_merge($messages, array_values($recovery['folders']), $recovery['cleanup_failed']);
    }

    private static function recordRecoveryOutcome(array &$recovery, string $id, string $outcome, array $plugins, string $detail = ''): void
    {
        $recovery['journals'][$id] = ['outcome' => $outcome, 'plugins' => $plugins, 'detail' => $detail];
        if (in_array($outcome, ['rollback_blocked', 'damaged_stuck'], true)) {
            $recovery['status'] = 'blocked';
        } elseif ($outcome === 'busy' && $recovery['status'] === 'complete') {
            $recovery['status'] = 'busy';
        }
    }

    private static function recoveryPathMessage(string $path, string $base): string
    {
        return t("ModMenu couldn't use %s in the %s folder. Check that it is owned by the web server user and has private permissions, then reload.", $path, $base);
    }

    private static function retryRepairMessage(string $id): string
    {
        return e("Open ModMenu's Installed page to retry the repair (journal %s).", $id);
    }

    private function journalRecoveryPlugins(string $dir, string $id): array
    {
        try {
            return OperationJournal::load($dir, $id, $this->journalKeyFile())->locks;
        } catch (JournalDamaged) {
            // A journal may be invalid or may have closed since the scan.
            return [];
        }
    }

    private function assertRecoveryDisabledDirectory(): void
    {
        $dir = $this->disabledDir();
        clearstatcache(true, $dir);
        $stat = @lstat($dir);
        // A pending move may have crashed before creating the disabled directory.
        if ($stat !== false && (($stat['mode'] & 0170000) !== 0040000
            || (function_exists('posix_geteuid') && $stat['uid'] !== posix_geteuid()))) {
            throw new ModMenuException(self::recoveryPathMessage(basename($dir), 'data'));
        }
    }

    private function recoverJournal(string $dir, string $id, array &$recovery): void
    {
        $keyFile = $this->journalKeyFile();
        try {
            $plugins = OperationJournal::load($dir, $id, $keyFile)->locks;
        } catch (JournalDamaged) {
            $this->quarantineDamagedJournal($dir, $id, [], $recovery);
            return;
        }

        $keys = array_map(PluginName::key(...), $plugins);
        if (array_intersect($keys, array_keys($this->heldLocks)) !== []) {
            self::recordRecoveryOutcome($recovery, $id, 'busy', $plugins);
            return;
        }

        $committed = false;
        $this->recovering = true;
        $this->ownedJournals[$id] = true;
        try {
            $this->withPluginLocks($plugins, function () use ($dir, $id, $keyFile, $plugins, $keys, &$committed, &$recovery): void {
                $this->assertRecoveryDisabledDirectory();
                $before = null;
                try {
                    // Reload under the plugin locks. The writer may have updated or closed the journal.
                    $journal = OperationJournal::load($dir, $id, $keyFile);
                    if ($journal->locks !== $plugins) {
                        throw new JournalDamaged();
                    }
                    $steps = $journal->steps();
                    foreach ($steps as $step) {
                        if (isset($step['name']) && ! in_array(PluginName::key($step['name']), $keys, true)) {
                            throw new JournalDamaged();
                        }
                    }

                    // Damaged journals are quarantined in their own turn.
                    $pending = $this->pendingRecoveryLocks($dir, $keyFile, $id);
                    if ($pending === null) {
                        self::recordRecoveryFolderFailure($recovery, OperationJournal::STATE_DIR . '/journal');
                        return;
                    }
                    $overlaps = array_filter($pending, static fn (array $otherKeys): bool => array_intersect($keys, $otherKeys) !== []);
                    if ($overlaps !== []) {
                        $ids = [$id, ...array_keys($overlaps)];
                        sort($ids, SORT_STRING);
                        $paths = array_map(static fn (string $id): string => OperationJournal::STATE_DIR . '/journal/' . $id . '.php', $ids);
                        $detail = t(
                            "Journals %s touch the same plugins, so ModMenu won't guess their order. Check those plugins, then move one of these files out of the plugins folder (keep a copy) so ModMenu can roll back the other: %s",
                            implode(', ', $ids),
                            implode(', ', $paths)
                        );
                        self::recordRecoveryOutcome($recovery, $id, 'rollback_blocked', $plugins, $detail);
                        return;
                    }

                    // The steps carry the actual folder spelling, which can differ from the lock names.
                    if (! $recovery['changed']) {
                        $stepNames = array_unique(array_column($steps, 'name'));
                        $before = $this->recoveryFolderState($stepNames);
                    }
                    $committed = $journal->isCommitted();
                    if ($committed) {
                        $this->finalizeCommitted($journal);
                    } else {
                        foreach (array_reverse($steps) as $step) {
                            $this->undoStep($step, $recovery['cleanup_failed']);
                        }
                    }
                    $this->closeJournal($journal);
                    self::recordRecoveryOutcome($recovery, $id, $committed ? 'finished' : 'rolled_back', $plugins);
                } catch (JournalDamaged) {
                    $this->quarantineDamagedJournal($dir, $id, $plugins, $recovery);
                } finally {
                    // Compare under the plugin locks even when a later undo fails.
                    if ($before !== null && $before !== $this->recoveryFolderState($stepNames)) {
                        $recovery['changed'] = true;
                    }
                }
            });
        } catch (\Throwable $e) {
            if ($e instanceof ModMenuException && $e->getCode() === self::PLUGIN_LOCK_BUSY) {
                self::recordRecoveryOutcome($recovery, $id, 'busy', $plugins);
            } else {
                $detail = $e instanceof ModMenuException ? $e->getMessage() : t('A filesystem operation failed for %s.', implode(', ', $plugins));
                self::recordRecoveryOutcome($recovery, $id, $committed ? 'cleanup_pending' : 'rollback_blocked', $plugins, $detail);
            }
        } finally {
            $this->recovering = false;
            unset($this->ownedJournals[$id]);
        }
    }

    protected function pendingRecoveryLocks(string $dir, string $keyFile, string $id): ?array
    {
        return OperationJournal::pendingLocks($dir, $keyFile, [$id], ignoreDamaged: true);
    }

    private function recoveryFolderState(array $plugins): array
    {
        $active = $this->activeDir();
        $folders = [];
        foreach ($plugins as $name) {
            $path = $active . '/' . $name;
            clearstatcache(true, $path);
            $stat = @lstat($path);
            $folders[] = $stat === false ? null : [$stat['dev'], $stat['ino']];
        }
        return $folders;
    }

    private function quarantineDamagedJournal(string $dir, string $id, array $plugins, array &$recovery): void
    {
        $path = $dir . '/' . $id . '.php';
        try {
            $damaged = static fn () => new JournalDamaged();
            SecureFile::inspect(dirname($dir), true, $damaged);
            SecureFile::inspect($dir, true, $damaged);
            if (OperationJournal::removeClosed($dir, $id)) {
                return;
            }
            clearstatcache(true, $path);
            if (@lstat($path) === false) {
                return;
            }

            $quarantined = OperationJournal::quarantine($dir, $id);
        } catch (JournalDamaged) {
            $quarantined = false;
        }

        self::recordRecoveryOutcome($recovery, $id, $quarantined ? 'damaged' : 'damaged_stuck', $plugins);
    }

    private function removeStaleJournalTemps(string $dir): void
    {
        $cutoff = time() - 3600;
        foreach (@scandir($dir) ?: [] as $file) {
            if (preg_match('/\A[0-9a-f]{16}(?:\.[0-9a-f]{16})?\.tmp\.php\z/', $file) !== 1) {
                continue;
            }
            $path = $dir . '/' . $file;
            try {
                $stat = SecureFile::inspect($path, false, static fn () => new JournalDamaged());
            } catch (JournalDamaged) {
                continue;
            }
            if ($stat !== null && $stat['mtime'] < $cutoff) {
                @unlink($path);
            }
        }
    }

    private function finalizeCommitted(OperationJournal $journal): void
    {
        $swap = $this->activeSwap();
        foreach ($journal->steps() as $step) {
            if ($step['op'] !== 'finalize') {
                continue;
            }
            $name = $step['name'];
            $previous = $swap->previousDir($name);
            if (! file_exists($previous) && ! is_link($previous)) {
                continue;
            }
            $journal->syncForCleanup();
            $discarded = $journal->legacy
                ? $swap->finalize($name, $step['version'])
                : $swap->finalizeCopy($name, $step['copy']);
            if (! $discarded) {
                throw new ModMenuException(t('Could not discard %s. If the active copy is correct, delete the previous copy and reload.', basename($previous)));
            }
        }
    }

    private function installForMigration(string $url, string $name, OperationJournal $journal, bool $activate = false): void
    {
        $index = count($journal->steps());
        $this->downloadAndInstall($url, $name, true, $journal);
        $step = $journal->steps()[$index] ?? [];
        if (($step['op'] ?? null) !== 'remove_copy' || ($step['name'] ?? null) !== $name) {
            throw new ModMenuException(t('ModMenu could not find the install journal record for "%s".', $name));
        }

        if ($activate) {
            $this->moveWithUndo($journal, $name, 'active', 'disabled', fn () => $this->enable($name), newCopy: true);
            $step['activated'] = true;
            $journal->update($index, $step);
        }
    }

    private function recordStep(OperationJournal $journal, array $step): void
    {
        $journal->record($step);
        $this->journalRecorded($step);
    }

    private function moveWithUndo(OperationJournal $journal, string $name, string $from, string $to, callable $operation, bool $newCopy = false): void
    {
        // The roles describe the undo, so the forward move starts in $to.
        $aside = bin2hex(random_bytes(8));
        $step = ['op' => 'move', 'name' => $name, 'from' => $from, 'to' => $to, 'aside' => $aside];
        if ($newCopy) {
            $step['new_copy'] = true;
        }
        $this->recordStep($journal, $step);

        $previous = $this->moveAsides[$name] ?? null;
        $this->moveAsides[$name] = $aside;
        try {
            $operation();
        } finally {
            if ($previous === null) {
                unset($this->moveAsides[$name]);
            } else {
                $this->moveAsides[$name] = $previous;
            }
        }
    }

    private function beginJournal(array $names): OperationJournal
    {
        $lockNames = [];
        foreach ($names as $name) {
            $lockNames[PluginName::key($name)] ??= $name;
        }

        $keyFile = $this->journalKeyFile();
        $journal = OperationJournal::begin(OperationJournal::journalDir($keyFile), array_values($lockNames), $keyFile);
        $this->ownedJournals[$journal->id] = true;
        return $journal;
    }

    private function closeJournal(OperationJournal $journal): void
    {
        $journal->close();
        unset($this->ownedJournals[$journal->id]);
    }

    private function journalKeyFile(): string
    {
        return $this->container['modMenuJournalKeyFile'] ?? $this->activeDir() . '/' . OperationJournal::KEY_FILE;
    }

    /** Test seam after a journal record is published. */
    protected function journalRecorded(array $step): void
    {
    }

    private function undoStep(array $step, ?array &$cleanupFailed = null): void
    {
        $dirs = ['active' => $this->activeDir(), 'disabled' => $this->disabledDir()];
        clearstatcache(true);
        switch ($step['op']) {
            case 'rmdir_if_empty':
                $dir = $dirs[$step['role']];
                if (! is_dir($dir)) {
                    return;
                }
                $entries = @scandir($dir);
                if ($entries === false || ($entries === ['.', '..'] && ! @rmdir($dir) && is_dir($dir))) {
                    throw new ModMenuException(t('Could not remove the target directory.'));
                }
                return;
            case 'remove_copy':
                $name = $step['name'];
                $from = $dirs['active'];
                $dir = $dirs['disabled'];
                $path = $dir . '/' . $name;
                $asideId = $step['aside'] ?? null;
                $aside = $asideId === null ? null : $from . self::MOVE_ASIDE_PREFIX . $asideId;
                // The worker can stop after enabling the copy but before updating the record.
                if ((is_dir($from . '/' . $name) && ($step['activated'] || ! file_exists($path)))
                    || ($aside !== null && @lstat($aside) !== false && (! is_dir($path) || is_link($path)))) {
                    $this->move($name, $from, $dir, $asideId);
                }
                // Retire the aside while the published copy still proves the move completed.
                if ($aside !== null && @lstat($aside) !== false) {
                    $this->removePluginCopy($name, $aside, $cleanupFailed);
                }
                if (file_exists($path) || is_link($path)) {
                    $this->removePluginCopy($name, $path, $cleanupFailed);
                }
                return;
            case 'restore_previous':
                $this->rollbackMigrationUpdate($step['name'], $step['parked'], $cleanupFailed);
                return;
            case 'repair_swap':
                $this->repairDependencySwap($step['name']);
                return;
            case 'move':
                $this->undoMove($step, $dirs[$step['from']], $dirs[$step['to']], $cleanupFailed);
                return;
            case 'finalize':
                return;
        }
    }

    private function undoMove(array $step, string $from, string $to, ?array &$cleanupFailed): void
    {
        $name = $step['name'];
        $source = $from . '/' . $name;
        $destination = $to . '/' . $name;
        $aside = $step['aside'];
        $asides = [
            $source => $from . self::MOVE_ASIDE_PREFIX . $aside,
            $destination => $to . self::MOVE_ASIDE_PREFIX . $aside,
        ];

        if (@lstat($source) === false && @lstat($destination) === false) {
            // The forward move parks in $to; an interrupted undo parks in $from.
            foreach ($asides as $original => $parked) {
                if (@lstat($parked) === false) {
                    continue;
                }
                if (is_link($parked) || ! is_dir($parked)) {
                    throw $this->unsafeMoveAside($name, $original === $source ? $from : $to, $parked);
                }
                if (! $this->renameDir($parked, $original)) {
                    throw new ModMenuException(t('Could not restore "%s".', $name));
                }
                break;
            }
        }

        if (is_link($destination) || (@lstat($destination) !== false && ! is_dir($destination))) {
            $root = $step['to'] === 'active' ? 'plugins' : 'modmenu_disabled';
            throw new ModMenuException(t('Could not restore "%s": %s is in the way. Move it out of the way, then retry.', $name, $root . '/' . $name));
        }
        if (! is_dir($destination)) {
            if (@lstat($source) === false) {
                // A fresh install can be interrupted before publication or after its rollback removed it.
                if (($step['new_copy'] ?? false) && @lstat($destination) === false) {
                    return;
                }
                throw new ModMenuException(t('Could not restore "%s": no copy was found in the plugins folder, the disabled folder or a move folder. Put the copy back, or move the journal file out of the plugins folder (keep a copy), then retry.', $name));
            }
            $this->move($name, $from, $to, $aside);
        }

        // Once published, the named copy is authoritative. The aside may be partially deleted.
        foreach ($asides as $parked) {
            if (@lstat($parked) !== false) {
                $this->removePluginCopy($name, $parked, $cleanupFailed);
            }
        }
    }

    private function unsafeMoveAside(string $name, string $root, string $parked): ModMenuException
    {
        $label = $root === $this->activeDir() ? 'plugins' : 'modmenu_disabled';
        return new ModMenuException(t('Could not restore "%s": %s is not a plugin folder. Move it out of the way, then retry.', $name, $label . '/' . basename($parked)));
    }

    /** Check the installed metadata against the state the confirmed plan would produce. */
    private function assertMigrationRequirements(string $old, string $successor, array $catalog = [], array $plan = []): void
    {
        $map = $this->installedMap();
        $map[$old]['status'] = 'disabled';
        foreach ($plan as $step) {
            $name = $step['plugin'];
            if ($step['action'] !== 'enable') {
                $map[$name] = self::entryIn($catalog, (string) $name) ?? [];
            }
            $map[$name]['status'] = 'active';
        }
        $requires = $this->installedPluginsDeps()[$successor]['requires'] ?? [];
        $resolver = new DependencyResolver($this->container);
        if (! $resolver->resolveForward($requires, 'requires', $map, [])['satisfied']) {
            throw new ModMenuException(t('"%s" has unmet requirements.', $successor));
        }
    }

    public function uninstall(string $name): void
    {
        $this->guardName($name);
        $this->guardSelf($name);
        $this->withPluginLock($name, function () use ($name): void {
            // Needs no fetch, but a damaged state refuses it like every mutation.
            $doc = $this->privateState()->read();
            $this->assertNoActiveDependents($name);
            foreach ([$this->activeDir(), $this->disabledDir()] as $base) {
                $path = $base . '/' . $name;
                if (is_dir($path)) {
                    $this->beforeCommit($name);
                    $this->removePluginCopy($name, $path);
                    $this->forgetProvenance($name, $doc);
                    return;
                }
            }
            throw new ModMenuException(t('Plugin "%s" is not installed.', $name));
        });
    }

    /**
     * After a plugin's files are gone, drop its binding and dismissals, unless
     * another installed folder still has its key.
     */
    private function forgetProvenance(string $name, array $doc): void
    {
        $key = PluginName::key($name);
        if ($key === null || isset($this->installedKeys()[$key]) || ! self::hasProvenance($key, $doc)) {
            return;
        }
        $this->privateState()->mutate(static function (array $fresh) use ($key): array {
            unset($fresh['bindings'][$key]);
            return self::withoutDismissals($fresh, $key);
        });
    }

    /** $doc with $key removed from every dismissed list (empty lists dropped). */
    private static function withoutDismissals(array $doc, string $key): array
    {
        foreach ($doc['dismissed'] as $id => $keys) {
            $doc['dismissed'][$id] = array_values(array_diff($keys, [$key]));
            if ($doc['dismissed'][$id] === []) {
                unset($doc['dismissed'][$id]);
            }
        }
        return $doc;
    }

    private static function hasProvenance(string $key, array $doc): bool
    {
        if (isset($doc['bindings'][$key])) {
            return true;
        }
        foreach ($doc['dismissed'] as $keys) {
            if (in_array($key, $keys, true)) {
                return true;
            }
        }
        return false;
    }

    private function removePluginCopy(string $name, string $path, ?array &$cleanupFailed = null): void
    {
        if (! $this->removeTree($path) && ! $this->quarantinePluginCopy($path)) {
            if ($cleanupFailed !== null) {
                $cleanupFailed[] = t("ModMenu couldn't fully remove a leftover copy of %s. It is hidden and safe to delete: %s", $name, $path);
            }
            throw new ModMenuException(t('Could not remove "%s". Its folder may be a bind mount or read-only.', $name));
        }
    }

    /**
     * Download and install a plugin archive. When given, $expectedName must
     * match the archive's folder and have a catalog entry with a matching
     * SHA-256 checksum.
     */
    public function installFromUrl(string $url, ?string $expectedName = null, bool $installDisabled = false): string
    {
        return $this->downloadAndInstall($url, $expectedName, $installDisabled);
    }

    public function updateFromUrl(string $url, string $name): string
    {
        $entry = $this->catalogEntry($name);
        if (! PluginName::same($name, self::SELF) && ! empty($entry['requires'])) {
            $check = $this->forwardCheck($entry['requires'], $this->catalog, null, self::privateSourceOf($entry));
            self::assertNoDependencySelfUpdate($check['plan']);
        }
        return $this->installFromUrl($url, $name);
    }

    private function downloadAndInstall(
        string $url,
        ?string $expectedName,
        bool $installDisabled,
        ?OperationJournal $journal = null,
        bool $keepUpdatedCopy = false
    ): string {
        $this->guard()->assertCanStart();
        $doc = $this->privateState()->read();
        [$entry, $private, $sha256, $source] = $this->installPreflight($expectedName, $doc);

        if ($private) {
            // Auth context comes from the stored source the entry names, never from the request.
            $tmp = $this->privateFetcher()->downloadRelease(
                ['id' => (string) $entry['source_id'], 'url' => $source['url'], 'token_ref' => $source['token_ref']],
                (string) $entry['download']
            );
        } else {
            $tmp = ($this->archiveDownloader ??= new ArchiveDownloader())->download($url);
        }

        try {
            if ($sha256 !== null) {
                $actual = @hash_file('sha256', $tmp);
                if ($actual === false || ! hash_equals(strtolower($sha256), $actual)) {
                    throw new ModMenuException(t('The downloaded archive does not match the checksum in the directory. Nothing was installed.'));
                }
            }
            return $this->installArchive($tmp, $expectedName, $installDisabled, $journal, $entry, $keepUpdatedCopy);
        } finally {
            @unlink($tmp);
        }
    }

    /** Validate every catalog/source condition that can be checked before a download. */
    private function installPreflight(?string $expectedName, array $doc): array
    {
        $entry = $expectedName === null ? null : $this->catalogEntry($expectedName);
        if ($expectedName !== null) {
            $this->assertListedAs($expectedName);
            if ($entry === null) {
                throw new ModMenuException(e(
                    "%s isn't listed in the directory, so its download can't be verified. Nothing was installed.",
                    htmlspecialchars($expectedName)
                ));
            }
        }
        $private = self::privateSourceOf($entry) !== null;
        $sha256 = $entry['sha256'] ?? null;
        if ($entry !== null) {
            if ($sha256 === null || $sha256 === '') {
                throw new ModMenuException(e(
                    "The directory lists no checksum for %s, so the download can't be verified. Nothing was installed.",
                    htmlspecialchars($expectedName)
                ));
            }
            if (! is_string($sha256) || preg_match('/\A[0-9a-f]{64}\z/i', $sha256) !== 1) {
                throw new ModMenuException(t('The directory lists an invalid checksum for this plugin. Nothing was installed.'));
            }
        }
        if ($expectedName !== null) {
            $this->assertSourceAllowed($expectedName, $entry, $doc);
        }
        $source = $private ? ($doc['sources'][$entry['source_id']] ?? null) : null;
        if ($private && $source === null) {
            throw new ModMenuException(e(self::PRIVATE_UNAVAILABLE));
        }
        return [$entry, $private, $sha256, $source];
    }

    private function privateFetcher(): object
    {
        return isset($this->container['modMenuPrivateFetcher'])
            ? $this->container['modMenuPrivateFetcher']
            : new PrivateFetcher($this->container);
    }

    /**
     * The source id of a private catalog entry, or null for a public one.
     *
     * @throws ModMenuException for a private entry without a valid source id
     */
    private static function privateSourceOf(?array $entry): ?string
    {
        if (empty($entry['private'])) {
            return null;
        }
        $id = $entry['source_id'] ?? null;
        if (! is_string($id) || preg_match('/\A[0-9a-f]{64}\z/', $id) !== 1) {
            throw new ModMenuException(e(self::PRIVATE_UNAVAILABLE));
        }
        return $id;
    }

    /** @throws ModMenuException when $name may not come from $entry */
    private function assertSourceAllowed(string $name, ?array $entry, array $doc): void
    {
        $problem = $this->sourceProblem($name, $entry, $doc, $this->installedKeys());
        if ($problem !== null) {
            throw new ModMenuException($problem);
        }
    }

    /**
     * Why $name may not be installed or updated from $entry (null: an
     * archive with no catalog entry), or null when it may.
     *  - two installed folders with its key, or one under another spelling;
     *  - a bound plugin comes only from its source's single entry;
     *  - an installed unbound plugin is never bound by an update, nor updated
     *    from a public entry or an unlisted archive (upload, install by URL)
     *    while a private source lists it (seen, not dismissed).
     */
    private function sourceProblem(string $name, ?array $entry, array $doc, array $installedKeys): ?string
    {
        $key = PluginName::key($name);
        if ($key === null) {
            return t('Invalid plugin name.');
        }
        $folders = $installedKeys[$key] ?? [];
        if (count($folders) > 1) {
            return e(self::INSTALLED_DUPLICATE, $name);
        }
        if ($folders !== [] && $folders[0] !== $name) {
            return t('"%s" is already installed.', $folders[0]);
        }

        try {
            $sourceId = self::privateSourceOf($entry);
        } catch (ModMenuException $e) {
            return $e->getMessage();
        }
        $bound = $doc['bindings'][$key] ?? null;
        if ($bound !== null) {
            if ($sourceId !== $bound || ! isset($doc['sources'][$bound]) || $this->catalogCount($key) > 1) {
                return e(self::PRIVATE_UNAVAILABLE);
            }
            return null;
        }
        if ($folders === []) {
            return null;
        }
        if ($sourceId !== null || self::seenUnbound($key, $doc)) {
            return e(self::ADOPT_OR_DISMISS);
        }
        return null;
    }

    private function catalogCount(string $key): int
    {
        $count = 0;
        foreach (array_keys($this->catalog) as $name) {
            if (PluginName::key((string) $name) === $key) {
                $count++;
            }
        }
        return $count;
    }

    /** Whether a private source lists $key and has not been dismissed for it. */
    private static function seenUnbound(string $key, array $doc): bool
    {
        foreach ($doc['seen'] as $id => $keys) {
            if (in_array($key, $keys, true) && ! in_array($key, $doc['dismissed'][$id] ?? [], true)) {
                return true;
            }
        }
        return false;
    }

    public function installFromFile(string $tmpPath): string
    {
        if (! is_file($tmpPath)) {
            throw new ModMenuException(t('No uploaded file was received.'));
        }
        return $this->installArchive($tmpPath);
    }

    public static function hasUpdate(string $installed, string $available): bool
    {
        return version_compare($installed, $available, '<');
    }

    // ── internals ──────────────────────────────────────────────────────────

    /**
     * Validate the archive, then stage, verify and move it under a per-plugin
     * lock shared by active and disabled installs. If an ACTIVE plugin of
     * the same name exists it is replaced (update path). A DISABLED copy blocks
     * install. ModMenu itself must be newer than the installed copy, and keeps
     * its previous copy until the new version has loaded (Plugin::initialize).
     */
    private function installArchive(
        string $zipPath,
        ?string $expectedName = null,
        bool $installDisabled = false,
        ?OperationJournal $journal = null,
        ?array $entry = null,
        bool $keepUpdatedCopy = false
    ): string {
        $archive = new PluginArchive($this->container);
        $name = $archive->inspect($zipPath);

        $this->guardName($name);

        if ($expectedName !== null && $name !== $expectedName) {
            throw new ModMenuException(t('The archive for "%s" contains "%s". Nothing was installed.', $expectedName, $name));
        }

        $lock = $this->acquirePluginLock($name);
        try {
            $this->guard()->underCatalog(function (array $doc) use ($archive, $zipPath, $name, $installDisabled, $journal, $entry, $keepUpdatedCopy): void {
                $this->assertSourceAllowed($name, $entry, $doc);
                $this->assertInstallDestinations($name, $installDisabled);
                $destination = $this->activeDir();
                if ($installDisabled) {
                    $this->guardSelf($name);
                    $destination = $this->disabledDir();
                    if (! is_dir($destination) && ! @mkdir($destination, 0755, true) && ! is_dir($destination)) {
                        throw new ModMenuException(t('Could not create the target directory.'));
                    }
                }

                $swap = $installDisabled ? new PluginSwap($destination) : $this->activeSwap();
                $previous = $swap->previousDir($name);
                $keepPrevious = $journal !== null && ! $keepUpdatedCopy;
                if ($keepPrevious && (file_exists($previous) || is_link($previous))) {
                    throw new ModMenuException(t('The previous copy of "%s" is still pending. Finish that update first.', $name));
                }
                $staging = $swap->createStaging();
                try {
                    $this->stageArchive($archive, $zipPath, $staging);
                    $staged = $staging . '/' . $name;
                    $isSelf = $name === self::SELF;
                    $swap->verify($staged, $name, $isSelf ? $this->installedVersion(self::SELF) : null);
                    $this->assertInstallDestinations($name, $installDisabled);
                    if (! $installDisabled && $journal !== null && ! is_dir($destination . '/' . $name)) {
                        throw new ModMenuException(t('Plugin "%s" was not found.', $name));
                    }
                    // Bound before activation; a failed activation keeps the binding.
                    $this->bind($name, self::privateSourceOf($entry));
                    $this->beforeCommit($name);
                    if ($installDisabled) {
                        if ($journal !== null) {
                            $this->recordStep($journal, [
                                'op' => 'remove_copy',
                                'name' => $name,
                                'role' => 'disabled',
                                'activated' => false,
                                'aside' => bin2hex(random_bytes(8)),
                            ]);
                        }
                        if (! @rename($staged, $destination . '/' . $name)) {
                            throw new ModMenuException(t('Could not move the new %s into place.', $name));
                        }
                    } else {
                        if ($journal !== null) {
                            $copy = $isSelf ? null : PluginSwap::fingerprint($staged);
                            if ($keepUpdatedCopy) {
                                $this->recordStep($journal, ['op' => 'repair_swap', 'name' => $name]);
                            } else {
                                $this->recordStep($journal, ['op' => 'restore_previous', 'name' => $name, 'parked' => bin2hex(random_bytes(8))]);
                            }
                            if (! $isSelf) {
                                $this->recordStep($journal, ['op' => 'finalize', 'name' => $name, 'copy' => $copy]);
                            }
                        }
                        $swap->swap($staged, $name, $isSelf || $keepPrevious);
                    }
                } finally {
                    PluginSwap::removeTree($staging);
                }
            });
        } finally {
            if ($lock !== null) {
                fclose($lock);
            }
        }

        return $name;
    }

    protected function activeSwap(): PluginSwap
    {
        return new PluginSwap($this->activeDir());
    }

    /** Record $name's binding to $sourceId (no write for a public install). */
    private function bind(string $name, ?string $sourceId): void
    {
        if ($sourceId === null) {
            return;
        }
        $key = PluginName::key($name);
        $this->privateState()->mutate(static function (array $doc) use ($key, $sourceId): array {
            $doc['bindings'][$key] = $sourceId;
            return $doc;
        });
    }

    /**
     * Test seam: runs at the last point before an operation changes plugin
     * files or provenance, while every lock it needs is held.
     */
    protected function beforeCommit(string $name): void
    {
    }

    private function repairDependencySwap(string $name): void
    {
        $active = $this->activeDir();
        $swap = new PluginSwap($active);
        $previous = $swap->previousDir($name);
        if (@lstat($previous) === false) {
            return;
        }

        $target = $active . '/' . $name;
        if (@lstat($target) === false) {
            if (! is_dir($previous) || ! $this->renameDir($previous, $target)) {
                throw new ModMenuException(t('Could not restore the previous version of %s.', $name));
            }
            PluginSwap::invalidateOpcache($target);
            return;
        }

        // A worker can stop after publishing the copy and before invalidating it.
        PluginSwap::invalidateOpcache($target);
        $version = PluginSwap::readVersion($target) ?? '';
        $previousVersion = PluginSwap::readVersion($previous) ?? '';
        if ($version !== '' && $previousVersion !== '' && version_compare($version, $previousVersion, '>')
            && ! $swap->finalize($name, $version)) {
            throw new ModMenuException(t('Could not discard the previous version of %s.', $name));
        }
    }

    private function rollbackMigrationUpdate(string $name, string $suffix, ?array &$cleanupFailed): void
    {
        $previous = (new PluginSwap($this->activeDir()))->previousDir($name);
        $target = $this->activeDir() . '/' . $name;
        $parked = $this->disabledDir() . '/.modmenu-migration-' . $suffix;

        if (is_dir($previous)) {
            if (is_dir($target)) {
                if (is_link($parked)) {
                    throw new ModMenuException(t('Could not create the target directory.'));
                }
                // Reuse the recorded ID for the fallback's .modmenu-move-<id> directory.
                $this->move($name, $this->activeDir(), $parked, $suffix);
            }
            if (! @rename($previous, $target)) {
                throw new ModMenuException(t('Could not restore the previous version of %s.', $name));
            }
            PluginSwap::invalidateOpcache($target);
        } elseif (! is_dir($target)) {
            throw new ModMenuException(t('Could not restore the previous version of %s.', $name));
        }
        if (file_exists($parked) || is_link($parked)) {
            $this->removePluginCopy($name, $parked, $cleanupFailed);
        }
    }

    private function withPluginLock(string $name, callable $operation): void
    {
        $this->withPluginLocks([$name], $operation);
    }

    /**
     * Run $operation holding every named plugin's lock. Names are deduplicated
     * by PluginName::key() and locked in ascending key order, so two
     * operations never wait on each other in opposite orders; a busy lock is
     * refused, never waited for. Locks already held are reused.
     */
    public function withPluginLocks(array $names, callable $operation): mixed
    {
        $byKey = [];
        foreach ($names as $name) {
            $key = PluginName::key((string) $name);
            if ($key === null) {
                throw new ModMenuException(t('Invalid plugin name.'));
            }
            $byKey[$key] ??= (string) $name;
        }
        ksort($byKey, SORT_STRING);

        $acquired = [];
        $ownedBefore = $this->ownedJournals;
        try {
            foreach ($byKey as $key => $name) {
                $lock = $this->acquirePluginLock($name);
                if ($lock !== null) {
                    $this->heldLocks[$key] = $lock;
                    $acquired[] = $key;
                }
            }
            return $operation();
        } finally {
            // An unfinished journal becomes pending for admission when its operation exits.
            $this->ownedJournals = array_intersect_key($this->ownedJournals, $ownedBefore);
            foreach (array_reverse($acquired) as $key) {
                fclose($this->heldLocks[$key]);
                unset($this->heldLocks[$key]);
            }
        }
    }

    private function holdsLocks(array $names): bool
    {
        foreach ($names as $name) {
            if (! isset($this->heldLocks[PluginName::key((string) $name) ?? ''])) {
                return false;
            }
        }
        return true;
    }

    /** Plugins a dependency plan would touch; unresolvable steps touch nothing. */
    private static function planPlugins(array $plan): array
    {
        $names = [];
        foreach ($plan as $step) {
            if (($step['action'] ?? '') !== 'unresolvable') {
                $names[] = (string) ($step['plugin'] ?? '');
            }
        }
        return $names;
    }

    /** @return resource|null A handle to close, or null when this manager already holds the lock. */
    protected function acquirePluginLock(string $name)
    {
        $key = PluginName::key($name);
        if ($key === null) {
            throw new ModMenuException(t('Invalid plugin name.'));
        }
        if (isset($this->heldLocks[$key])) {
            return null;
        }
        $keyFile = $this->journalKeyFile();
        $lockDir = OperationJournal::lockDir($keyFile);
        $statePathFailed = static fn () => new ModMenuException(self::recoveryPathMessage(OperationJournal::STATE_DIR, 'plugins'));
        $lockPathFailed = static fn () => new ModMenuException(self::recoveryPathMessage(OperationJournal::STATE_DIR . '/locks', 'plugins'));
        SecureFile::ensureDir(dirname($lockDir), $statePathFailed, $statePathFailed);
        SecureFile::ensureDir($lockDir, $lockPathFailed, $lockPathFailed);
        $lock = SecureFile::openLockFile($lockDir . '/' . hash('sha256', $key) . '.lock', $lockPathFailed, $lockPathFailed);

        if (! @flock($lock, LOCK_EX | LOCK_NB, $wouldBlock)) {
            fclose($lock);
            if ($wouldBlock) {
                throw new ModMenuException(t('%s is busy with another ModMenu action. Try again in a moment.', $name), self::PLUGIN_LOCK_BUSY);
            }
            throw new ModMenuException(t('Could not lock "%s" for installation.', $name));
        }

        if (! $this->recovering) {
            $pending = OperationJournal::pendingLocks(OperationJournal::journalDir($keyFile), $keyFile, array_keys($this->ownedJournals));
            if ($pending === null || array_any($pending, static fn (array $keys): bool => in_array($key, $keys, true))) {
                fclose($lock);
                throw new ModMenuException(
                    e("%s has an interrupted ModMenu change that must be repaired first. Open ModMenu's Installed page to retry the repair.", htmlspecialchars($name)),
                    self::PLUGIN_RECOVERY_PENDING
                );
            }
        }

        return $lock;
    }

    protected function stageArchive(PluginArchive $archive, string $zipPath, string $staging): void
    {
        $archive->extractTo($zipPath, $staging);
    }

    private function assertInstallDestinations(string $name, bool $installDisabled): void
    {
        clearstatcache(true);
        $disabled = $this->disabledDir() . '/' . $name;
        if (file_exists($disabled) || is_link($disabled)) {
            throw new ModMenuException(t('"%s" is already installed but disabled. Enable it instead.', $name));
        }

        $active = $this->activeDir() . '/' . $name;
        if ($installDisabled && (file_exists($active) || is_link($active))) {
            throw new ModMenuException(t('"%s" is already installed.', $name));
        }
    }

    /** True while ModMenu's previous copy waits for the new version to load. */
    public function isSelfUpdatePending(): bool
    {
        return is_dir((new PluginSwap($this->activeDir()))->previousDir(self::SELF));
    }

    /** Version of an ACTIVE plugin from its plugin.json, '0.0.0' if unreadable. */
    private function installedVersion(string $name): string
    {
        return PluginSwap::readVersion($this->activeDir() . '/' . $name) ?? '0.0.0';
    }

    private function move(string $name, string $from, string $to, ?string $asideId = null): void
    {
        $this->guardName($name);
        $src = $from . '/' . $name;
        $dst = $to . '/' . $name;
        $aside = $asideId === null ? null : $from . self::MOVE_ASIDE_PREFIX . $asideId;
        $parkedSource = $aside !== null && @lstat($src) === false && @lstat($aside) !== false;

        if ($parkedSource && (is_link($aside) || ! is_dir($aside))) {
            throw $this->unsafeMoveAside($name, $from, $aside);
        }
        if (! $parkedSource && ! is_dir($src)) {
            throw new ModMenuException(t('Plugin "%s" was not found.', $name));
        }
        if (! is_dir($to) && ! mkdir($to, 0755, true)) {
            throw new ModMenuException(t('Could not create the target directory.'));
        }
        if (file_exists($dst)) {
            throw new ModMenuException(t('A copy of "%s" already exists at the destination.', $name));
        }
        if (! $parkedSource && $this->renameDir($src, $dst)) {
            return;
        }

        // Across filesystems, stage the copy first. Move the source aside
        // atomically before publishing, so a failed move cannot delete part
        // of the original or leave both copies visible to the plugin manager.
        $staging = (new PluginSwap($to))->createStaging();
        $staged = $staging . '/' . $name;
        $aside ??= $from . self::MOVE_ASIDE_PREFIX . bin2hex(random_bytes(8));
        try {
            // On replay the source is already parked. Keep it there until publication succeeds.
            if (($parkedSource || @lstat($aside) === false)
                && $this->copyTree($parkedSource ? $aside : $src, $staged)
                && ($parkedSource || $this->renameDir($src, $aside))) {
                if (! file_exists($dst) && ! is_link($dst) && @rename($staged, $dst)) {
                    if (! $parkedSource) {
                        PluginSwap::removeTree($aside);
                    }
                    return;
                }
                if (! $parkedSource && ! @rename($aside, $src)) {
                    throw new ModMenuException(t('Could not restore "%s". Its original folder is at %s.', $name, $aside));
                }
            }
        } finally {
            PluginSwap::removeTree($staging);
        }

        throw new ModMenuException(t('Could not move "%s". Its folder may be a bind mount or read-only.', $name));
    }

    protected function renameDir(string $from, string $to): bool
    {
        return @rename($from, $to);
    }

    private function copyTree(string $src, string $dst): bool
    {
        if (! is_dir($src)) { return false; }
        if (! is_dir($dst) && ! @mkdir($dst, 0755, true)) { return false; }

        $entries = scandir($src);
        if ($entries === false) { return false; }

        foreach ($entries as $f) {
            if ($f === '.' || $f === '..') { continue; }
            $s = $src . '/' . $f;
            $d = $dst . '/' . $f;
            if (is_dir($s)) {
                if (! $this->copyTree($s, $d)) { return false; }
            } elseif (! @copy($s, $d)) {
                return false;
            }
        }
        return true;
    }

    private function scanDir(string $dir, string $status): array
    {
        if (! is_dir($dir)) { return []; }

        $out = [];
        foreach (scandir($dir) as $entry) {
            // Like Kanboard's loader, skip every dot entry (incl. ModMenu's .modmenu-* working folders).
            if (str_starts_with($entry, '.')) { continue; }
            $path = $dir . '/' . $entry;
            if (! is_dir($path) || ! is_file($path . '/Plugin.php')) { continue; }

            $meta = $this->readMeta($path, $entry);
            $meta['status'] = $status;
            $out[] = $meta;
        }
        return $out;
    }

    private function readMeta(string $path, string $folderName): array
    {
        $meta = [
            'name' => $folderName,
            'title' => $folderName,
            'version' => 'unknown',
            'description' => '',
            'author' => '',
            'homepage' => '',
            'requires' => [],
            'recommends' => [],
            'conflicts' => [],
            'replaces' => [],
            'deprecated' => null,
        ];

        $jsonFile = $path . '/plugin.json';
        if (is_file($jsonFile)) {
            $json = json_decode((string) file_get_contents($jsonFile), true);
            if (is_array($json)) {
                // 'name' is ALWAYS the folder name — it is the operation key used
                // by enable/disable/uninstall. Using plugin.json "name" here would
                // break those operations if the json name differs from the folder.
                $meta['name'] = $folderName;
                $meta['title'] = $json['title'] ?? $json['name'] ?? $folderName;
                $meta['version'] = $json['version'] ?? 'unknown';
                $meta['description'] = $json['description'] ?? '';
                $meta['author'] = $json['author'] ?? '';
                $meta['homepage'] = $json['homepage'] ?? '';
                $meta['requires']   = self::normalizeDeps($json['requires'] ?? []);
                $meta['recommends'] = self::normalizeDeps($json['recommends'] ?? []);
                $meta['conflicts']  = self::normalizeConflicts($json['conflicts'] ?? []);
                $meta['replaces']   = self::normalizeReplaces($json['replaces'] ?? []);
                $meta['deprecated'] = self::normalizeDeprecated($json['deprecated'] ?? null);
            }
        }
        return $meta;
    }

    /**
     * Normalize a raw deps array (plugin.json or a directory entry) into clean dep
     * objects. Non-arrays, elements without a scalar 'plugin', and non-scalar
     * min_version/reason values are dropped (never fatal, never "Array to string").
     */
    public static function normalizeDeps($raw): array
    {
        if (! is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $entry) {
            if (is_array($entry) && is_scalar($entry['plugin'] ?? null) && (string) $entry['plugin'] !== '') {
                $min = $entry['min_version'] ?? null;
                $reason = $entry['reason'] ?? '';
                $out[] = [
                    'plugin'      => (string) $entry['plugin'],
                    'min_version' => is_scalar($min) && (string) $min !== '' ? (string) $min : null,
                    'reason'      => is_scalar($reason) ? (string) $reason : '',
                ];
            }
        }
        return $out;
    }

    /**
     * Normalize a raw `conflicts` value into a list of non-empty plugin names.
     * Non-arrays and non-string/empty elements are dropped (never fatal).
     */
    public static function normalizeConflicts($raw): array
    {
        if (! is_array($raw)) {
            return [];
        }
        return array_values(array_filter($raw, static fn ($c) => is_string($c) && $c !== ''));
    }

    public static function normalizeReplaces($raw): array
    {
        return self::normalizeConflicts($raw);
    }

    public static function normalizeDeprecated($raw): ?array
    {
        $successor = is_array($raw) ? ($raw['superseded_by'] ?? null) : null;
        if (! is_string($successor) || $successor === '') {
            return null;
        }

        return [
            'superseded_by' => $successor,
            'since' => is_string($raw['since'] ?? null) ? $raw['since'] : '',
            'reason' => is_string($raw['reason'] ?? null) ? $raw['reason'] : '',
        ];
    }

    /**
     * Installed, ACTIVE plugins that conflict with $name, declared on either
     * side, including replacements. For Browse entries, $declared and $replaces
     * add the conflict and replacement names listed in the catalog.
     * The model never blocks on conflicts: the controller asks the admin
     * before enabling or installing (see disableConflicts()).
     */
    public function activeConflicts(string $name, array $declared = [], array $replaces = []): array
    {
        $installed = $this->listInstalled();
        $mine = array_merge(self::normalizeConflicts($declared), self::normalizeReplaces($replaces));
        foreach ($installed as $p) {
            if ($p['name'] === $name) {
                $mine = array_merge($mine, $p['conflicts'], $p['replaces']);
            }
        }

        $out = [];
        foreach ($installed as $p) {
            if ($p['status'] !== 'active' || $p['name'] === $name) {
                continue;
            }
            $theirs = array_merge($p['conflicts'], $p['replaces']);
            if (in_array($p['name'], $mine, true) || in_array($name, $theirs, true)) {
                $out[] = $p['name'];
            }
        }
        sort($out);
        return $out;
    }

    /**
     * Disable every active plugin that conflicts with $name, so $name can be
     * activated. Returns the names disabled. Stops on the first failure (for
     * example a conflicting plugin other active plugins require).
     */
    public function disableConflicts(string $name, array $declared = [], array $replaces = []): array
    {
        $conflicts = $this->activeConflicts($name, $declared, $replaces);
        foreach ($conflicts as $other) {
            $this->disable($other);
        }
        return $conflicts;
    }

    /**
     * Active installed plugins the catalog has a newer version of, as
     * [plugin, from, to, download], sorted by name with ModMenu last so it
     * replaces itself only after everything else has updated. Disabled
     * plugins are skipped: an install over a disabled copy is refused.
     */
    public function updatesAvailable(array $catalog): array
    {
        try {
            return $this->updateRows($catalog)['available'];
        } catch (PrivateStateDamaged $e) {
            return [];
        }
    }

    /**
     * Newer catalog versions of active plugins, split into those that may be
     * installed and those their provenance blocks ([name => reason]). A bound
     * plugin whose source has no usable entry is blocked too.
     */
    private function updateRows(array $catalog): array
    {
        $saved = $this->catalog;
        $this->catalog = $catalog;
        try {
            $doc = $this->privateState()->read();
            $installedKeys = $this->installedKeys();
            $out = [];
            $blocked = [];
            $self = null;
            foreach ($this->listInstalled() as $p) {
                $entry = self::entryIn($catalog, (string) $p['name']);
                $key = PluginName::key((string) $p['name']);
                $bound = $key !== null && isset($doc['bindings'][$key]);
                if ($p['status'] !== 'active') {
                    continue;
                }
                if (! is_array($entry) || empty($entry['download'])) {
                    if ($bound && $this->sourceProblem($p['name'], null, $doc, $installedKeys) !== null) {
                        $blocked[$p['name']] = e(self::PRIVATE_UNAVAILABLE);
                    }
                    continue;
                }
                $to = (string) ($entry['version'] ?? '');
                $listed = $this->listedName((string) $p['name']);
                if ($listed !== $p['name']) {
                    if (self::hasUpdate((string) $p['version'], $to)) {
                        $blocked[$p['name']] = t(self::LISTED_AS, $listed, $p['name']);
                    }
                    continue;
                }
                $problem = $this->sourceProblem($p['name'], $entry, $doc, $installedKeys);
                if ($problem !== null && ($bound || self::hasUpdate((string) $p['version'], $to))) {
                    $blocked[$p['name']] = $problem;
                    continue;
                }
                if (! self::hasUpdate((string) $p['version'], $to)) {
                    continue;
                }
                $row = ['plugin' => $p['name'], 'from' => (string) $p['version'], 'to' => $to, 'download' => (string) $entry['download']];
                if ($p['name'] === self::SELF) {
                    $self = $row;
                } else {
                    $out[] = $row;
                }
            }
            if ($self !== null) {
                $out[] = $self;
            }
            return ['available' => $out, 'blocked' => $blocked];
        } finally {
            $this->catalog = $saved;
        }
    }

    /**
     * Install every available update. A failure is recorded and the rest
     * still run; plugins whose provenance blocks an update are reported as
     * failed. Returns ['updated' => [names], 'failed' => [name => message]].
     */
    public function updateAll(array $catalog, ?MutationGuard $guard = null): array
    {
        $this->setCatalog($catalog, $guard ?? $this->guard);
        $this->guard()->assertCanStart();
        $rows = $this->updateRows($catalog);
        $result = ['updated' => [], 'failed' => []];
        foreach ($rows['available'] as $u) {
            $this->applyUpdateRow($u, $result);
        }
        $result['failed'] += $rows['blocked'];
        return $result;
    }

    /**
     * Install or update the plugins the admin ticked, in one run. Every name is
     * re-checked against the catalog and the folders on disk; nothing from the
     * form decides what happens. Updates run as in updateAll(); installs never
     * pull in a dependency that was not ticked and never touch a conflict.
     * ModMenu updates last. Returns ['installed' => [names], 'updated' => [names],
     * 'skipped' => [name => reason], 'failed' => [name => message]].
     * With $confirmedDigest (selectionPlan()) a plan that differs is refused before any download.
     */
    public function applySelected(array $names, array $catalog, ?MutationGuard $guard = null, ?string $confirmedDigest = null): array
    {
        if ($names === []) {
            throw new ModMenuException(t('Select at least one plugin.'));
        }
        $this->setCatalog($catalog, $guard ?? $this->guard);
        $this->guard()->assertCanStart();
        if ($confirmedDigest !== null && ! hash_equals($this->selectionPlan($names, $catalog)['digest'], $confirmedDigest)) {
            throw new ModMenuException(t(self::MIGRATION_PLAN_CHANGED_MESSAGE));
        }

        [$updates, $installs, $result] = $this->classifySelection($names, $catalog);
        $selfRow = null;
        foreach ($updates as $row) {
            if ($row['plugin'] === self::SELF) {
                $selfRow = $row;
                continue;
            }
            $this->applyUpdateRow($row, $result);
        }

        // A ticked dependency installs before its dependent: repeat passes while one makes progress.
        do {
            $progress = false;
            foreach ($installs as $name => $entry) {
                $source = ! empty($entry['private']) && is_string($entry['source_id'] ?? null) ? $entry['source_id'] : null;
                $check = $this->forwardCheck($entry['requires'] ?? [], $catalog, null, $source);
                if (self::planUpdatesModMenu($check['plan'])) {
                    $result['failed'][$name] = e(self::DEPENDENCY_SELF_UPDATE_MESSAGE);
                    unset($installs[$name]);
                    continue;
                }
                $conflicts = $this->activeConflicts($name, $entry['conflicts'] ?? [], $entry['replaces'] ?? []);
                if ($conflicts !== []) {
                    $result['skipped'][$name] = t('Conflicts with %s. Install it on its own to choose which to keep.', implode(', ', $conflicts));
                    unset($installs[$name]);
                    continue;
                }
                if (! $check['satisfied']) {
                    continue;
                }
                try {
                    $this->installFromUrl((string) $entry['download'], $name);
                    $result['installed'][] = $name;
                } catch (ModMenuException $e) {
                    $result['failed'][$name] = $e->getMessage();
                }
                unset($installs[$name]);
                $progress = true;
            }
        } while ($progress && $installs !== []);

        foreach ($installs as $name => $entry) {
            $source = ! empty($entry['private']) && is_string($entry['source_id'] ?? null) ? $entry['source_id'] : null;
            $needs = array_values(array_unique(array_map(
                static fn (array $step) => (string) $step['plugin'],
                $this->forwardCheck($entry['requires'] ?? [], $catalog, null, $source)['plan']
            )));
            $result['skipped'][$name] = t('Needs %s. Tick it too, or install %s on its own.', implode(', ', $needs), $name);
        }

        if ($selfRow !== null) {
            $this->applyUpdateRow($selfRow, $result);
        }
        return $result;
    }

    /**
     * Sort ticked names into update rows (ModMenu last), installs [name => catalog entry]
     * and the result of the names that cannot run. Reads $this->catalog for spellings.
     */
    private function classifySelection(array $names, array $catalog): array
    {
        $result = ['installed' => [], 'updated' => [], 'skipped' => [], 'failed' => []];
        $rows = $this->updateRows($catalog);
        $available = [];
        foreach ($rows['available'] as $row) {
            $available[PluginName::key($row['plugin'])] = $row;
        }
        $blocked = [];
        foreach ($rows['blocked'] as $plugin => $reason) {
            $blocked[PluginName::key((string) $plugin)] = $reason;
        }
        $installedStatus = [];
        foreach ($this->listInstalled() as $p) {
            $installedStatus[PluginName::key((string) $p['name'])] = $p['status'];
        }

        $seen = [];
        $updateKeys = [];
        $installs = [];
        foreach ($names as $raw) {
            $name = is_string($raw) ? $raw : '';
            if (isset($seen[$name])) {
                continue;
            }
            $seen[$name] = true;
            $key = PluginName::key($name);
            if ($key === null) {
                $result['skipped'][$name] = t('Not a plugin name.');
            } elseif (isset($available[$key]) && $available[$key]['plugin'] === $name) {
                $updateKeys[$key] = true;
            } elseif (isset($available[$key])) {
                $result['skipped'][$name] = t(self::LISTED_AS, $available[$key]['plugin'], $name);
            } elseif (isset($blocked[$key])) {
                $result['failed'][$name] = $blocked[$key];
            } elseif (isset($installedStatus[$key])) {
                $result['skipped'][$name] = $installedStatus[$key] === 'active'
                    ? t('Already up to date.')
                    : t('Enable it first to update it.');
            } elseif (($entry = self::entryIn($catalog, $name)) === null || empty($entry['download'])) {
                $result['skipped'][$name] = t('Not in the directory.');
            } elseif (($listed = $this->listedName($name)) !== $name) {
                $result['skipped'][$name] = t(self::LISTED_AS, $listed, $name);
            } else {
                $installs[$name] = $entry;
            }
        }

        $updates = array_values(array_filter(
            $rows['available'],
            static fn (array $row) => isset($updateKeys[PluginName::key($row['plugin'])])
        ));
        return [$updates, $installs, $result];
    }

    /**
     * What applySelected() would do with $names, without downloading or changing anything.
     * 'rows' run in this order; 'skipped' and 'blocked' map names to reasons; 'needs' maps a
     * plugin to the steps the selection leaves out; 'conflicts' maps an install to the plugins
     * it clashes with. 'runnable' means nothing in the plan would be refused, 'ready' that
     * every name is in it too. 'digest' identifies the rows, their downloads and their sources.
     */
    public function selectionPlan(array $names, array $catalog): array
    {
        $saved = $this->catalog;
        $this->catalog = $catalog;
        try {
            [$updates, $installs, $result] = $this->classifySelection($names, $catalog);
            $rows = [];
            foreach ($updates as $row) {
                $rows[$row['plugin']] = ['plugin' => $row['plugin'], 'action' => 'update', 'from' => $row['from'], 'to' => $row['to']];
            }
            foreach ($installs as $name => $entry) {
                $rows[$name] = ['plugin' => (string) $name, 'action' => 'install', 'from' => null, 'to' => (string) ($entry['version'] ?? '')];
            }
            if (isset($rows[self::SELF])) {
                $rows = array_diff_key($rows, [self::SELF => true]) + [self::SELF => $rows[self::SELF]];
            }

            // The folders as they will be once the selection has run. ModMenu goes last, so nothing can count on its new version.
            $after = $this->installedMap();
            foreach ($rows as $name => &$row) {
                $entry = self::entryIn($catalog, (string) $name) ?? [];
                $row += [
                    'download' => (string) ($entry['download'] ?? ''),
                    'sha256' => is_string($entry['sha256'] ?? null) ? strtolower($entry['sha256']) : '',
                    'source_id' => $entry['source_id'] ?? null,
                    'source_url' => $entry['source_url'] ?? null,
                    'private' => ! empty($entry['private']),
                ];
                if ($name !== self::SELF) {
                    $after[$name] = [
                        'version' => $row['to'],
                        'status' => 'active',
                        'replaces' => self::normalizeReplaces($entry['replaces'] ?? []),
                        'deprecated' => self::normalizeDeprecated($entry['deprecated'] ?? null),
                    ];
                }
            }
            unset($row);

            $doc = $this->privateState()->read();
            $blocked = $result['failed'];
            $needs = [];
            $conflicts = [];
            foreach ($rows as $name => $row) {
                $name = (string) $name;
                $entry = self::entryIn($catalog, $name) ?? [];
                try {
                    $this->installPreflight($name, $doc);
                } catch (ModMenuException $e) {
                    $blocked[$name] = $e->getMessage();
                    continue;
                }
                $check = $this->forwardCheck($entry['requires'] ?? [], $catalog, $after, self::privateSourceOf($entry));
                if ($name !== self::SELF && self::planUpdatesModMenu($check['plan'])) {
                    $blocked[$name] = e(self::DEPENDENCY_SELF_UPDATE_MESSAGE);
                } elseif (! $check['satisfied']) {
                    $needs[$name] = array_map(static fn (array $step) => [
                        'plugin' => (string) $step['plugin'],
                        'action' => (string) $step['action'],
                        'min_version' => $step['min_version'] ?? null,
                    ], $check['plan']);
                }
                if ($row['action'] === 'install') {
                    $clashes = $this->selectionConflicts($name, $rows, $catalog);
                    if ($clashes !== []) {
                        $conflicts[$name] = $clashes;
                    }
                }
            }
            $runnable = $rows !== [] && $blocked === [] && $conflicts === [] && array_intersect_key($needs, $installs) === [];

            $digest = $rows;
            ksort($digest, SORT_STRING);
            return [
                'rows' => array_values($rows),
                'skipped' => $result['skipped'],
                'blocked' => $blocked,
                'needs' => $needs,
                'conflicts' => $conflicts,
                'updates_modmenu' => isset($rows[self::SELF]),
                'runnable' => $runnable,
                'ready' => $runnable && $result['skipped'] === [],
                'digest' => hash('sha256', json_encode(array_values($digest), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)),
            ];
        } finally {
            $this->catalog = $saved;
        }
    }

    /** Active plugins and other selected plugins that the install $name conflicts with, declared on either side. */
    private function selectionConflicts(string $name, array $rows, array $catalog): array
    {
        $declares = static function (string $plugin) use ($catalog): array {
            $entry = self::entryIn($catalog, $plugin) ?? [];
            return array_merge(self::normalizeConflicts($entry['conflicts'] ?? []), self::normalizeReplaces($entry['replaces'] ?? []));
        };
        $mine = $declares($name);
        $clashes = $this->activeConflicts($name, $mine);
        foreach (array_keys($rows) as $other) {
            $other = (string) $other;
            if ($other !== $name && (in_array($other, $mine, true) || in_array($name, $declares($other), true))) {
                $clashes[] = $other;
            }
        }
        $clashes = array_values(array_unique($clashes));
        sort($clashes);
        return $clashes;
    }

    private function applyUpdateRow(array $row, array &$result): void
    {
        try {
            $this->updateFromUrl($row['download'], $row['plugin']);
            $result['updated'][] = $row['plugin'];
        } catch (ModMenuException $e) {
            $result['failed'][$row['plugin']] = $e->getMessage();
        }
    }

    /**
     * Warning appended to update flashes: '' when $name has no active
     * conflicts, else "Conflicts with A, B: disable one."
     */
    public function conflictWarning(string $name): string
    {
        $conflicts = $this->activeConflicts($name);
        return $conflicts === [] ? '' : t('Conflicts with %s: disable one.', implode(', ', $conflicts));
    }

    /**
     * name => ['status' => 'active'|'disabled', 'requires' => [dep objects]] for
     * every installed plugin — the input the reverse-dependency check needs.
     */
    public function installedPluginsDeps(): array
    {
        $out = [];
        foreach ($this->listInstalled() as $p) {
            $out[$p['name']] = [
                'status'   => $p['status'],
                'requires' => $p['requires'] ?? [],
            ];
        }
        return $out;
    }

    /**
     * Every declared `requires` entry classified against what is installed,
     * satisfied ones included (status satisfied|outdated|missing|disabled), for
     * the Installed tab's per-requirement lines. Pass $installedMap to reuse one
     * folder scan across many plugins.
     */
    public function requirementStates(array $requires, array $catalog, ?array $installedMap = null): array
    {
        return (new DependencyResolver($this->container))
            ->resolveForward($requires, 'requires', $installedMap ?? $this->installedMap(), $catalog)['deps'];
    }

    /**
     * Classified unmet deps (requires + recommends) for one plugin, for display.
     * Satisfied deps are omitted; each entry carries its 'kind'. Pass
     * $installedMap to reuse one folder scan.
     */
    public function unmetDepsFor(array $requires, array $recommends, array $catalog, ?array $installedMap = null): array
    {
        $resolver = new DependencyResolver($this->container);
        $map = $installedMap ?? $this->installedMap();
        $all = array_merge(
            $resolver->resolveForward($requires, 'requires', $map, $catalog)['deps'],
            $resolver->resolveForward($recommends, 'recommends', $map, $catalog)['deps']
        );
        return array_values(array_filter($all, static fn ($d) => $d['status'] !== 'satisfied'));
    }

    private function assertNoActiveDependents(string $name, ?string $replacement = null): void
    {
        $map = $this->installedMap();
        $deps = $this->installedPluginsDeps();
        // Names compare by PluginName::key(): superseded_by may spell the folder differently.
        $folder = $replacement === null ? null : PluginName::find($map, $replacement);
        $declared = $map[$name]['deprecated']['superseded_by'] ?? null;
        if ($folder !== null && is_string($declared) && PluginName::same($declared, $folder)) {
            // Preserve dependencies that the verified replacement will satisfy after the switch.
            $after = $map;
            $after[$name]['status'] = 'disabled';
            $after[$folder]['status'] = 'active';
            foreach ($deps as &$plugin) {
                $plugin['requires'] = array_filter($plugin['requires'],
                    static fn ($dep) => ! DependencyResolver::isSatisfied($dep, $after));
            }
            unset($plugin);
        }
        $resolver = new DependencyResolver($this->container);
        $blockers = $resolver->resolveReverse($name, $deps, $map);
        if ($blockers !== []) {
            $names = implode(', ', array_map(static fn ($b) => $b['plugin'], $blockers));
            throw new ModMenuException(t('"%s" is required by: %s. Disable or remove those first.', $name, $names));
        }
    }

    /**
     * Forward verdict for activating a plugin with the given `requires`.
     * satisfied=true → act directly. Otherwise 'plan' is the deps-first closure;
     * 'blocked'=true when a required dep cannot be auto-resolved.
     */
    public function forwardCheck(array $requires, array $catalog, ?array $installedMap = null, ?string $sourceId = null): array
    {
        $resolver = new DependencyResolver($this->container);
        $map = $installedMap ?? $this->installedMap();
        $forward = $resolver->resolveForward($requires, 'requires', $map, $catalog, $sourceId);
        if ($forward['satisfied']) {
            return ['satisfied' => true, 'plan' => [], 'blocked' => false, 'requires' => $forward['deps']];
        }
        $plan = $resolver->resolveClosure($requires, $map, $catalog, $sourceId);
        $blocked = false;
        foreach ($plan as $step) {
            if ($step['action'] === 'unresolvable') {
                $blocked = true;
                break;
            }
        }
        return ['satisfied' => false, 'plan' => $plan, 'blocked' => $blocked, 'requires' => $forward['deps']];
    }

    /** ModMenu must remain loadable to recover an interrupted dependency plan. */
    public static function planUpdatesModMenu(array $plan): bool
    {
        foreach ($plan as $step) {
            if (in_array($step['action'] ?? '', ['install', 'update'], true)
                && PluginName::same((string) ($step['plugin'] ?? ''), self::SELF)) {
                return true;
            }
        }
        return false;
    }

    private static function assertNoDependencySelfUpdate(array $plan): void
    {
        if (self::planUpdatesModMenu($plan)) {
            throw new ModMenuException(e(self::DEPENDENCY_SELF_UPDATE_MESSAGE));
        }
    }

    /**
     * Execute a resolve plan deps-first, then activate the target. Aborts before
     * any action if the plan contains an unresolvable step (no partial activation).
     *
     * @param string $action  'enable' | 'install'
     * @param string $target  target's own download URL (only used when action='install')
     * @param array  $plan    ordered steps from forwardCheck()
     */
    public function resolveAndActivate(string $name, string $action, string $target, array $plan): void
    {
        $this->guard()->assertCanStart();
        self::assertNoDependencySelfUpdate($plan);
        if ($action === 'install') {
            // Before any dependency is installed or enabled for it.
            $this->assertListedAs($name);
        }
        $this->withPluginLocks(array_merge([$name], self::planPlugins($plan)), fn () => $this->guard()->underCatalog(function (array $doc) use ($name, $action, $target, $plan): void {
            $this->assertPlanSources($plan, $this->dependencySource($name, $doc), $doc);
            $this->runActivation($name, $action, $target, $plan);
        }));
    }

    /**
     * Confirmed conflict resolution: lock the target, dependency plan and the
     * conflicts observed by the controller before checking catalog freshness.
     * Conflicts are derived again under those locks so a stale catalog cannot
     * disable anything before the guarded activation starts.
     *
     * @return string[] names disabled
     */
    public function resolveConflictsAndActivate(
        string $name,
        string $action,
        string $target,
        array $plan,
        array $declared = [],
        array $replaces = [],
        ?string $confirmedDigest = null
    ): array {
        self::assertNoDependencySelfUpdate($plan);
        $conflicts = $this->activeConflicts($name, $declared, $replaces);
        $locks = array_merge([$name], self::planPlugins($plan), $conflicts);

        return $this->withPluginLocks($locks, fn (): array => $this->guard()->underCatalog(function (array $doc) use ($name, $action, $target, $plan, $declared, $replaces, $confirmedDigest): array {
            $conflicts = $this->activeConflicts($name, $declared, $replaces);
            if (! $this->holdsLocks($conflicts)) {
                throw new ModMenuException(t('Plugin conflicts changed; try again.'));
            }
            if ($confirmedDigest !== null
                && ! hash_equals($this->planDigest($plan, $name, $this->catalog, $conflicts), $confirmedDigest)) {
                throw new ModMenuException(t('The dependency plan changed; try again.'));
            }
            $this->assertPlanSources($plan, $this->dependencySource($name, $doc), $doc);
            if ($action === 'install') {
                $this->installPreflight($name, $doc);
            }
            foreach ($plan as $step) {
                if (in_array($step['action'] ?? '', ['install', 'update'], true)) {
                    $this->installPreflight((string) $step['plugin'], $doc);
                }
            }

            $this->runActivation($name, $action, $target, $plan, $conflicts);
            return $conflicts;
        }));
    }

    /** Run a confirmed activation while holding the target, requirement and conflict locks. */
    private function runActivation(string $name, string $action, string $target, array $plan, array $conflicts = []): void
    {
        foreach ($plan as $step) {
            if (in_array($step['action'] ?? '', ['install', 'update'], true)) {
                $this->assertListedAs((string) $step['plugin']);
            }
        }

        $journal = $this->beginJournal([$name, ...self::planPlugins($plan), ...$conflicts]);
        try {
            if (! is_dir($this->disabledDir())) {
                // A conflict move or undo may create this directory.
                $this->recordStep($journal, ['op' => 'rmdir_if_empty', 'role' => 'disabled']);
            }
            foreach ($conflicts as $other) {
                $this->moveWithUndo($journal, $other, 'disabled', 'active', fn () => $this->disable($other));
            }
            $this->resolveDependencies($plan, $journal, keepInstalled: true);
            // Recovery may run after the target is published but before the commit is durable.
            if ($action === 'install') {
                $this->activateWithUndo($journal, $name, fn () => $this->installFromUrl($target, $name), newCopy: true);
            } else {
                $this->activateWithUndo($journal, $name, fn () => $this->enable($name));
            }
            $journal->record(['op' => 'commit']);
        } catch (\Throwable $cause) {
            $errors = [$cause instanceof ModMenuException ? $cause->getMessage() : htmlspecialchars($cause->getMessage())];
            foreach (array_reverse($journal->steps()) as $step) {
                try {
                    $this->undoStep($step);
                } catch (\Throwable $rollbackError) {
                    $errors[] = $rollbackError instanceof ModMenuException ? $rollbackError->getMessage() : htmlspecialchars($rollbackError->getMessage());
                }
            }

            if (count($errors) > 1) {
                $message = $action === 'install'
                    ? e("Couldn't install %s, and turning its requirements off again failed.", htmlspecialchars($name))
                    : e("Couldn't enable %s, and rolling back the change failed.", htmlspecialchars($name));
                throw new ModMenuException($message . ' ' . implode(' ', $errors) . ' ' . self::retryRepairMessage($journal->id), 0, $cause);
            }

            try {
                $this->closeJournal($journal);
            } catch (\Throwable $closeError) {
                $errors[] = $closeError instanceof ModMenuException ? $closeError->getMessage() : htmlspecialchars($closeError->getMessage());
            }
            if ($action !== 'install' && count($errors) === 1) {
                throw $cause;
            }

            $details = implode(' ', $errors);
            $message = $action === 'install'
                ? e("Couldn't install %s. The requirements it added were turned off again.", htmlspecialchars($name)) . ' ' . $details
                : $details;
            throw new ModMenuException($message, 0, $cause);
        }

        $this->journalRecorded(['op' => 'commit']);
        try {
            $this->finalizeCommitted($journal);
            $this->closeJournal($journal);
        } catch (ModMenuException) {
            // Recovery can retry committed cleanup on the next visit or change.
        }
    }

    private function activateWithUndo(OperationJournal $journal, string $name, callable $activate, bool $newCopy = false): void
    {
        $path = $this->activeDir() . '/' . $name;
        clearstatcache(true, $path);
        // A stale install or enable plan may already have an active copy.
        if (@lstat($path) !== false) {
            $activate();
            return;
        }
        $this->moveWithUndo($journal, $name, 'active', 'disabled', $activate, $newCopy);
    }

    /**
     * The source a plugin's dependencies must come from: its binding when
     * bound (only its source counts), else its private catalog entry's
     * source, else null (public).
     */
    private function dependencySource(string $name, array $doc): ?string
    {
        $key = PluginName::key($name);
        return ($key === null ? null : ($doc['bindings'][$key] ?? null))
            ?? self::privateSourceOf($this->catalogEntry($name));
    }

    /** The catalog entry that is the same plugin as $name (PluginName::key), or null. */
    private function catalogEntry(string $name): ?array
    {
        return self::entryIn($this->catalog, $name);
    }

    /**
     * R17: a catalog entry found for $name by key must be named $name byte
     * for byte; nothing is installed, enabled or disabled for a case variant.
     *
     * @throws ModMenuException
     */
    private function assertListedAs(string $name): void
    {
        $listed = $this->listedName($name);
        if ($listed !== null && $listed !== $name) {
            throw new ModMenuException(t(self::LISTED_AS, $listed, $name));
        }
    }

    /** The catalog's own spelling of $name: the entry's `name`, else its key. */
    private function listedName(string $name): ?string
    {
        $found = PluginName::find($this->catalog, $name);
        if ($found === null) {
            return null;
        }
        $listed = $this->catalog[$found]['name'] ?? $found;
        return is_string($listed) ? $listed : $found;
    }

    /** The entry of $catalog that is the same plugin as $name (PluginName::key), or null. */
    private static function entryIn(array $catalog, string $name): ?array
    {
        $found = PluginName::find($catalog, $name);
        $entry = $found === null ? null : $catalog[$found];
        return is_array($entry) ? $entry : null;
    }

    /**
     * A plan from the caller may not install a dependency a private plugin
     * must not get from another source: with a private dependant, every
     * install/update step comes from its source; and the requirements of
     * every private step (installed or enabled, by its binding) planned here
     * come from that step's source.
     *
     * @throws ModMenuException (plan changed)
     */
    private function assertPlanSources(array $plan, ?string $dependantSource, array $doc): void
    {
        $installed = [];
        $requires = [];
        $deps = null;
        foreach ($plan as $step) {
            $plugin = (string) ($step['plugin'] ?? '');
            $action = $step['action'] ?? '';
            if (in_array($action, ['install', 'update'], true)) {
                $entry = $this->catalogEntry($plugin);
                $installed[PluginName::key($plugin) ?? $plugin] = self::privateSourceOf($entry);
                $requires[$plugin] = self::normalizeDeps($entry['requires'] ?? []);
            } elseif ($action === 'enable') {
                $deps ??= $this->installedPluginsDeps();
                $requires[$plugin] = $deps[$plugin]['requires'] ?? [];
            }
        }
        $refuse = static fn () => new ModMenuException(t(self::MIGRATION_PLAN_CHANGED_MESSAGE), self::MIGRATION_PLAN_CHANGED);
        foreach ($installed as $source) {
            if ($dependantSource !== null && $source !== $dependantSource) {
                throw $refuse();
            }
        }
        foreach ($requires as $plugin => $list) {
            $source = $this->dependencySource($plugin, $doc);
            if ($source === null) {
                continue;
            }
            foreach ($list as $dep) {
                $depKey = PluginName::key((string) $dep['plugin']) ?? (string) $dep['plugin'];
                if (array_key_exists($depKey, $installed) && $installed[$depKey] !== $source) {
                    throw $refuse();
                }
            }
        }
    }

    // ── provenance actions ───────────────────────────────────────────────

    /**
     * Bind an installed, unbound plugin to a private source that listed it in
     * this request's fetch. Clears its dismissals.
     */
    public function adopt(string $name, string $sourceId, array $fetchResult): void
    {
        $guard = new MutationGuard($this->container, $fetchResult);
        $guard->assertCanStart();
        $this->guardName($name);
        $key = PluginName::key($name);
        if ($key === null) {
            throw new ModMenuException(t('Invalid plugin name.'));
        }

        $this->withPluginLock($name, fn () => $guard->underCatalog(function (array $doc) use ($guard, $name, $key, $sourceId): void {
            $this->assertInstalledUnbound($name, $key, $doc);
            if (! isset($doc['sources'][$sourceId])) {
                throw new ModMenuException(e(self::PRIVATE_UNAVAILABLE));
            }
            if (! in_array($key, $guard->listed()[$sourceId] ?? [], true)) {
                throw new ModMenuException(e(self::NOT_LISTED, $name));
            }
            $this->beforeCommit($name);
            $this->privateState()->mutate(static function (array $fresh) use ($key, $sourceId, $name): array {
                if (isset($fresh['bindings'][$key]) || ! isset($fresh['sources'][$sourceId])) {
                    throw new ModMenuException(e(MutationGuard::CHANGED));
                }
                $fresh['bindings'][$key] = $sourceId;
                return self::withoutDismissals($fresh, $key);
            });
        }));
    }

    /** One installed folder named exactly $name, with no binding. */
    private function assertInstalledUnbound(string $name, string $key, array $doc): void
    {
        $folders = $this->installedKeys()[$key] ?? [];
        if (count($folders) > 1) {
            throw new ModMenuException(e(self::INSTALLED_DUPLICATE, $name));
        }
        if ($folders !== [$name]) {
            throw new ModMenuException(t('Plugin "%s" is not installed.', $name));
        }
        if (isset($doc['bindings'][$key])) {
            throw new ModMenuException(e('%s is already bound to a private source', $name));
        }
    }

    /** Drop a plugin's binding. Needs no fetch; refused while the state is damaged. */
    public function unbind(string $name): void
    {
        $this->guardName($name);
        $key = PluginName::key($name);
        if ($key === null) {
            throw new ModMenuException(t('Invalid plugin name.'));
        }

        $this->withPluginLock($name, function () use ($name, $key): void {
            if (! isset($this->privateState()->read()['bindings'][$key])) {
                throw new ModMenuException(t(self::NOT_BOUND, $name));
            }
            $this->beforeCommit($name);
            // Re-checked under the provenance lock: a reset or another unbind may have run since.
            $this->privateState()->mutate(static function (array $fresh) use ($key, $name): array {
                if (! isset($fresh['bindings'][$key])) {
                    throw new ModMenuException(t(self::NOT_BOUND, $name));
                }
                unset($fresh['bindings'][$key]);
                return $fresh;
            });
        });
    }

    /**
     * Let public sources update a plugin that a private source lists, by
     * recording a durable dismissal for that source.
     */
    public function dismiss(string $name, string $sourceId, array $fetchResult): void
    {
        $guard = new MutationGuard($this->container, $fetchResult);
        $guard->assertCanStart();
        $this->guardName($name);
        $key = PluginName::key($name);
        if ($key === null) {
            throw new ModMenuException(t('Invalid plugin name.'));
        }

        $this->withPluginLock($name, fn () => $guard->underCatalog(function (array $doc) use ($name, $key, $sourceId): void {
            $this->assertInstalledUnbound($name, $key, $doc);
            $this->privateState()->mutate(static function (array $fresh) use ($name, $key, $sourceId): array {
                if (isset($fresh['bindings'][$key])) {
                    throw new ModMenuException(e(MutationGuard::CHANGED));
                }
                if (! in_array($key, $fresh['seen'][$sourceId] ?? [], true)) {
                    throw new ModMenuException(e(self::NOT_LISTED, $name));
                }
                if (! in_array($key, $fresh['dismissed'][$sourceId] ?? [], true)) {
                    $fresh['dismissed'][$sourceId][] = $key;
                }
                return $fresh;
            });
        }));
    }

    /** A failed activation keeps new copies disabled and keeps updates in place. */
    public function resolveDependencies(array $plan, ?OperationJournal $journal = null, bool $keepInstalled = false): void
    {
        self::assertNoDependencySelfUpdate($plan);
        foreach ($plan as $step) {
            if (($step['action'] ?? '') === 'unresolvable') {
                throw new ModMenuException(t('"%s" cannot be resolved automatically. Install it manually first.', $step['plugin'] ?? '?'));
            }
        }
        foreach ($plan as $step) {
            $name = $step['plugin'];
            switch ($step['action']) {
                case 'install':
                    $url = (string) $step['download'];
                    if ($journal === null) {
                        $this->installFromUrl($url, $name);
                    } elseif ($keepInstalled) {
                        $this->activateWithUndo($journal, $name, fn () => $this->installFromUrl($url, $name), newCopy: true);
                    } else {
                        $this->installForMigration($url, $name, $journal, true);
                    }
                    break;
                case 'enable':
                    if ($journal === null) {
                        $this->enable($name);
                    } elseif ($keepInstalled) {
                        $this->activateWithUndo($journal, $name, fn () => $this->enable($name));
                    } else {
                        $this->moveWithUndo($journal, $name, 'active', 'disabled', fn () => $this->enable($name));
                    }
                    break;
                case 'update':
                    if ($journal !== null && $keepInstalled) {
                        clearstatcache(true);
                        if (! is_dir($this->activeDir() . '/' . $name) && ! is_dir($this->disabledDir() . '/' . $name)) {
                            throw new ModMenuException(t('The dependency plan changed; try again.'));
                        }
                    }
                    if ($journal === null) {
                        $this->installFromUrl((string) $step['download'], $name);
                    } else {
                        $this->downloadAndInstall((string) $step['download'], $name, false, $journal, keepUpdatedCopy: $keepInstalled);
                    }
                    break;
            }
        }
    }

    private function guardName(string $name): void
    {
        if ($name === '' || basename($name) !== $name || str_starts_with($name, '.')) {
            throw new ModMenuException(t('Invalid plugin name.'));
        }
    }

    private function guardSelf(string $name): void
    {
        if ($name === self::SELF) {
            throw new ModMenuException(t('ModMenu cannot disable or remove itself.'));
        }
    }

    protected function removeTree(string $dir): bool
    {
        return PluginSwap::removeTree($dir);
    }

    protected function quarantinePluginCopy(string $path): bool
    {
        return @rename($path, dirname($path) . '/.modmenu-trash-' . bin2hex(random_bytes(8)));
    }
}
