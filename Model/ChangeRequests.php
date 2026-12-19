<?php

namespace Kanboard\Plugin\ModMenu\Model;

use Kanboard\Core\Base;
use Kanboard\Plugin\ModMenu\Exception\ModMenuException;

/**
 * Requests to install or update plugins that wait for an administrator.
 *
 * One settings row per request, modmenu_request_<id>. The stored plan rows are
 * for display: an approval always derives the plan again. State changes run
 * under DATA_DIR/modmenu/requests.lock, so two approvals cannot both start.
 *
 * Stored states: pending, withdrawn, declined, running, done, failed. 'expired'
 * (pending for a day) and 'unknown' (running for 15 minutes) are computed on read.
 */
class ChangeRequests extends Base
{
    public const MAX_PENDING = 10;
    public const KEEP_FINISHED = 20;

    private const PREFIX = 'modmenu_request_';
    private const LOCK_FILE = 'requests.lock';
    private const PENDING_FOR = 86400;
    private const RUNNING_FOR = 900;

    /**
     * @param string[] $names
     * @param array<int, array<string, mixed>> $rows
     */
    public function create(array $names, array $rows, string $digest, int $userId, string $username): array
    {
        return $this->locked(function () use ($names, $rows, $digest, $userId, $username): array {
            $all = $this->all();
            $open = array_filter($all, static fn (array $r) => in_array($r['state'], ['pending', 'running'], true));
            if (count(array_filter($open, static fn (array $r) => $r['state'] === 'pending')) >= self::MAX_PENDING) {
                throw new ModMenuException(t('%d requests are already waiting for approval.', self::MAX_PENDING));
            }
            foreach (array_slice(array_diff_key($all, $open), self::KEEP_FINISHED) as $old) {
                $this->configModel->remove(self::PREFIX . $old['id']);
            }

            return $this->store([
                'id' => 'r' . bin2hex(random_bytes(8)),
                'sequence' => 1 + max([0, ...array_column($all, 'sequence')]),
                'state' => 'pending',
                'names' => $names,
                'rows' => $rows,
                'digest' => $digest,
                'requester_id' => $userId,
                'requested_by' => $username,
                'requested_at' => $this->now(),
                'expires_at' => $this->now() + self::PENDING_FOR,
            ]);
        });
    }

    /** The request with its state as of now, or null when there is none. */
    public function get(string $id): ?array
    {
        if (preg_match('/\Ar[0-9a-f]{16}\z/', $id) !== 1) {
            return null;
        }
        return $this->decode($id, $this->configModel->getOption(self::PREFIX . $id));
    }

    /** The newest requests, newest first. */
    public function recent(int $limit = self::KEEP_FINISHED): array
    {
        return array_slice(array_values($this->all()), 0, $limit);
    }

    /** Requests an administrator can still approve, newest first. */
    public function pending(): array
    {
        return array_values(array_filter($this->all(), static fn (array $r) => $r['state'] === 'pending'));
    }

    public function withdraw(string $id, int $userId): array
    {
        return $this->locked(function () use ($id, $userId): array {
            $request = $this->waiting($id);
            if ((int) $request['requester_id'] !== $userId) {
                throw new ModMenuException(t('Only the requester can withdraw this request.'));
            }
            return $this->store(['state' => 'withdrawn', 'decided_at' => $this->now()] + $request);
        });
    }

    public function decline(string $id, int $userId, string $username): array
    {
        return $this->locked(fn (): array => $this->store($this->decision('declined', $userId, $username) + $this->waiting($id)));
    }

    /** Claim a pending request for one run. $rows is the plan the administrator approved. */
    public function start(string $id, array $rows, int $userId, string $username): array
    {
        return $this->locked(fn (): array => $this->store(['rows' => $rows] + $this->decision('running', $userId, $username) + $this->waiting($id)));
    }

    /**
     * Record how a run ended. A non-empty $message means the run as a whole failed.
     *
     * @param array<int, array{plugin: string, outcome: string, message: string}> $results
     */
    public function finish(string $id, array $results, string $message = ''): array
    {
        return $this->locked(function () use ($id, $results, $message): array {
            $request = $this->get($id);
            if (! in_array($request['state'] ?? '', ['running', 'unknown'], true)) {
                throw new ModMenuException(t('This request is not running.'));
            }
            return $this->store([
                'state' => $message === '' ? 'done' : 'failed',
                'finished_at' => $this->now(),
                'results' => $results,
                'message' => $message,
            ] + $request);
        });
    }

    protected function now(): int
    {
        return time();
    }

    private function decision(string $state, int $userId, string $username): array
    {
        return ['state' => $state, 'decider_id' => $userId, 'decided_by' => $username, 'decided_at' => $this->now()];
    }

    private function waiting(string $id): array
    {
        $request = $this->get($id);
        if ($request === null) {
            throw new ModMenuException(t('No such request.'));
        }
        if ($request['state'] !== 'pending') {
            throw new ModMenuException(t('This request is no longer waiting for approval.'));
        }
        return $request;
    }

    /** Every stored request, newest first. */
    private function all(): array
    {
        $requests = [];
        foreach ($this->db->table($this->configModel::TABLE)->like('option', self::PREFIX . '%')->findAll() as $row) {
            $request = $this->get(substr($row['option'], strlen(self::PREFIX)));
            if ($request !== null) {
                $requests[$request['id']] = $request;
            }
        }
        uasort($requests, static fn (array $a, array $b) => $b['sequence'] <=> $a['sequence']);
        return $requests;
    }

    private function decode(string $id, mixed $json): ?array
    {
        $request = is_string($json) ? json_decode($json, true) : null;
        if (! is_array($request) || ($request['id'] ?? null) !== $id || ! isset($request['state'])) {
            return null;
        }
        if ($request['state'] === 'pending' && $this->now() >= $request['expires_at']) {
            $request['state'] = 'expired';
        } elseif ($request['state'] === 'running' && $this->now() >= $request['decided_at'] + self::RUNNING_FOR) {
            $request['state'] = 'unknown';
        }
        return $request;
    }

    private function store(array $request): array
    {
        ksort($request);
        $json = json_encode($request, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        if (! $this->configModel->save([self::PREFIX . $request['id'] => $json])) {
            throw new ModMenuException(t('ModMenu could not save the change request.'));
        }
        return json_decode($json, true);
    }

    private function locked(callable $fn): array
    {
        $refuse = static fn () => new ModMenuException(t('ModMenu could not lock its change requests.'));
        $dir = PrivateState::defaultDir($this->container);
        SecureFile::ensureDir($dir, $refuse, $refuse);
        $handle = SecureFile::openLockFile($dir . '/' . self::LOCK_FILE, $refuse, $refuse);
        try {
            if (! flock($handle, LOCK_EX)) {
                throw $refuse();
            }
            return $fn();
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
