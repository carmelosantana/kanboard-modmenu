<?php

namespace Kanboard\Plugin\ModMenu\Model;

use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Base;
use Kanboard\Plugin\ModMenu\Exception\ModMenuException;

/**
 * The handlers behind mcp-tools.json. McpServer has authenticated the caller; every
 * handler applies the rule of ModMenu's own pages: app administrators only.
 * They browse, preview and file requests. Only ChangeRequestController, in an
 * administrator's browser, installs or updates anything.
 */
class McpTools extends Base
{
    private const MAX_NAMES = 20;
    private const MAX_ROWS = 100;
    private const DEFAULT_ROWS = 50;
    private const STATUSES = ['any', 'available', 'update', 'installed', 'disabled'];

    public function listInstalled(array $args): array
    {
        $this->requireAdmin();
        $manager = $this->manager();
        $map = $manager->installedMap();
        $rows = [];
        foreach ($manager->listInstalled() as $plugin) {
            $rows[] = [
                'name' => (string) $plugin['name'],
                'version' => BatchReport::plain((string) $plugin['version'], 64),
                'status' => $plugin['status'],
                'unmet_requirements' => array_map(static fn (array $dep) => [
                    'plugin' => BatchReport::plain((string) $dep['plugin'], 64),
                    'min_version' => isset($dep['min_version']) ? BatchReport::plain((string) $dep['min_version'], 64) : null,
                    'state' => $dep['status'],
                ], array_slice($manager->unmetDepsFor($plugin['requires'] ?? [], [], [], $map), 0, self::MAX_NAMES)),
            ];
        }
        return self::page($rows, $args);
    }

    public function searchDirectory(array $args): array
    {
        $this->requireAdmin();
        $status = $args['status'] ?? 'any';
        if (! in_array($status, self::STATUSES, true)) {
            throw new InvalidArgumentException('status must be one of: ' . implode(', ', self::STATUSES) . '.');
        }
        $query = mb_strtolower(trim((string) ($args['query'] ?? '')));
        $fetched = $this->fetch();
        $rows = [];
        foreach ($fetched['plugins'] as $plugin) {
            $text = implode("\n", array_filter([$plugin['name'] ?? '', $plugin['title'] ?? '', $plugin['description'] ?? ''], 'is_string'));
            if (($status !== 'any' && $plugin['status'] !== $status) || ($query !== '' && ! str_contains(mb_strtolower($text), $query))) {
                continue;
            }
            $rows[] = [
                'name' => (string) $plugin['name'],
                'version' => self::text($plugin['version'] ?? '', 64),
                'installed_version' => isset($plugin['installed_version']) ? self::text($plugin['installed_version'], 64) : null,
                'status' => $plugin['status'],
                'category' => self::text($plugin['category'] ?? '', 64),
                'source' => self::source($plugin['source_url'] ?? null),
                'description' => self::text($plugin['description'] ?? '', 200),
            ];
        }
        usort($rows, static fn (array $a, array $b) => strcasecmp($a['name'], $b['name']) ?: strcmp($a['name'], $b['name']));
        return self::page($rows, $args) + ['source_errors' => count($fetched['errors'])];
    }

    public function previewChange(array $args): array
    {
        $this->requireAdmin();
        return $this->preview(self::names($args))[0];
    }

    public function listRequests(array $args): array
    {
        $this->requireAdmin();
        $requests = new ChangeRequests($this->container);
        if (isset($args['request_id'])) {
            $request = $requests->get((string) $args['request_id']);
            if ($request === null) {
                throw new InvalidArgumentException('No such request.');
            }
            $versions = array_map(static fn (array $p) => BatchReport::plain((string) $p['version'], 64), $this->manager()->installedMap());
            return ['requests' => [$this->describe($request) + [
                'plan' => $request['rows'],
                'results' => $request['results'] ?? [],
                'message' => $request['message'] ?? '',
                'on_disk' => array_map(static fn (string $name) => ['plugin' => $name, 'version' => $versions[$name] ?? null], $request['names']),
            ]]];
        }
        return ['requests' => array_map(
            fn (array $request) => $this->describe($request) + ['plugins' => $request['names']],
            $requests->recent()
        )];
    }

    public function createRequest(array $args): array
    {
        $this->requireAdmin();
        $names = self::names($args);
        [$preview, $rows] = $this->preview($names);
        if (isset($preview['problem'])) {
            throw new InvalidArgumentException($preview['problem']);
        }
        if (! hash_equals($preview['plan_digest'], (string) ($args['plan_digest'] ?? ''))) {
            throw new InvalidArgumentException('The plan is not the one you previewed. Preview it again.');
        }
        if (! $preview['ready']) {
            throw new InvalidArgumentException('This change is not ready. Preview it again and clear skipped, blocked, needs and conflicts. Only updates may keep unmet needs.');
        }
        $request = $this->attempt(fn () => (new ChangeRequests($this->container))->create(
            $names,
            $rows,
            $preview['plan_digest'],
            (int) $this->userSession->getId(),
            (string) $this->userSession->getUsername()
        ));
        return $this->describe($request) + [
            'plan' => $rows,
            'next_step' => 'Nothing has changed yet. An administrator must open approve_url, or Settings > ModMenu, and approve it. Then check requests.',
        ];
    }

    public function withdrawRequest(array $args): array
    {
        $this->requireAdmin();
        $request = $this->attempt(fn () => (new ChangeRequests($this->container))->withdraw(
            (string) ($args['request_id'] ?? ''),
            (int) $this->userSession->getId()
        ));
        return ['request_id' => $request['id'], 'state' => $request['state']];
    }

    /** Plan rows as a request stores and shows them: no download address. */
    public static function displayRows(array $rows): array
    {
        return array_map(static fn (array $row) => [
            'plugin' => $row['plugin'],
            'action' => $row['action'],
            'from' => $row['from'] === null ? null : self::text($row['from'], 64),
            'to' => self::text($row['to'], 64),
            'source' => self::source($row['source_url']),
            'sha256' => $row['sha256'],
        ], $rows);
    }

    protected function manager(): PluginManager
    {
        return new PluginManager($this->container);
    }

    /** One fetch of every source, see DirectoryClient::fetchAll(). */
    protected function fetch(): array
    {
        return (new DirectoryClient($this->container))->fetchAll();
    }

    /** @return array{0: array, 1: array} the preview and its display rows */
    private function preview(array $names): array
    {
        $fetched = $this->fetch();
        $plan = $this->attempt(fn () => $this->manager()->selectionPlan($names, DirectoryClient::indexByName($fetched['plugins'])));
        $rows = self::displayRows($plan['rows']);
        $preview = [
            'plan' => $rows,
            'skipped' => self::reasons($plan['skipped']),
            'blocked' => self::reasons($plan['blocked']),
            'needs' => self::perPlugin($plan['needs'], 'needs'),
            'conflicts' => self::perPlugin($plan['conflicts'], 'conflicts_with'),
            'updates_modmenu' => $plan['updates_modmenu'],
            'ready' => $plan['ready'],
            'plan_digest' => $plan['digest'],
        ];
        try {
            (new MutationGuard($this->container, $fetched))->assertCanStart();
        } catch (ModMenuException $e) {
            $preview = ['ready' => false, 'problem' => BatchReport::plain($e->getMessage())] + $preview;
        }
        return [$preview, $rows];
    }

    private function describe(array $request): array
    {
        $time = static fn (string $key) => isset($request[$key]) ? gmdate('Y-m-d\TH:i:s\Z', $request[$key]) : null;
        $out = [
            'request_id' => $request['id'],
            'state' => $request['state'],
            'requested_by' => $request['requested_by'],
            'requested_at' => $time('requested_at'),
            'decided_by' => $request['decided_by'] ?? null,
            'decided_at' => $time('decided_at'),
            'finished_at' => $time('finished_at'),
        ];
        if ($request['state'] === 'pending') {
            // Core falls back to http://localhost/ without an application URL, so give a path instead.
            $absolute = (string) $this->configModel->get('application_url') !== '';
            $out['expires_at'] = $time('expires_at');
            $out['approve_url'] = $this->helper->url->to('ChangeRequestController', 'show', ['plugin' => 'ModMenu', 'request_id' => $request['id']], '', $absolute);
        }
        return $out;
    }

    private function requireAdmin(): void
    {
        if (! $this->userSession->isLogged() || ! $this->userSession->isAdmin()) {
            throw new AccessDeniedException();
        }
    }

    /** Run a model call; its refusals reach the caller as plain text. */
    private function attempt(callable $fn): array
    {
        try {
            return $fn();
        } catch (ModMenuException $e) {
            throw new InvalidArgumentException(BatchReport::plain($e->getMessage()), 0, $e);
        }
    }

    private static function names(array $args): array
    {
        $names = $args['names'] ?? null;
        if (! is_array($names) || $names === [] || count($names) > self::MAX_NAMES
            || array_filter($names, static fn ($name) => ! is_string($name) || strlen($name) > 64) !== []) {
            throw new InvalidArgumentException('names must hold 1 to 20 plugin names.');
        }
        return array_values(array_unique($names));
    }

    private static function page(array $rows, array $args): array
    {
        $limit = min(self::MAX_ROWS, max(1, (int) ($args['limit'] ?? self::DEFAULT_ROWS)));
        $offset = max(0, (int) ($args['offset'] ?? 0));
        $next = $offset + $limit;
        return [
            'plugins' => array_slice($rows, $offset, $limit),
            'total' => count($rows),
            'next_offset' => $next < count($rows) ? $next : null,
        ];
    }

    private static function reasons(array $byPlugin): array
    {
        $out = [];
        foreach ($byPlugin as $plugin => $reason) {
            $out[] = ['plugin' => (string) $plugin, 'reason' => BatchReport::plain($reason)];
        }
        return $out;
    }

    private static function perPlugin(array $byPlugin, string $key): array
    {
        $out = [];
        foreach ($byPlugin as $plugin => $items) {
            $out[] = ['plugin' => (string) $plugin, $key => array_slice($items, 0, self::MAX_NAMES)];
        }
        return $out;
    }

    private static function text(mixed $value, int $max): string
    {
        return is_scalar($value) ? BatchReport::plain((string) $value, $max) : '';
    }

    private static function source(mixed $url): string
    {
        return is_string($url) ? self::text(DirectoryClient::sourceLabel($url), 100) : '';
    }
}
