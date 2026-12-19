<?php

require_once 'tests/units/Base.php';

use KanboardTests\units\Base;
use Kanboard\Plugin\ModMenu\Exception\ModMenuException;
use Kanboard\Plugin\ModMenu\Model\ChangeRequests;
use Kanboard\Plugin\ModMenu\Model\PluginSwap;

class ClockedChangeRequests extends ChangeRequests
{
    public int $time = 1800000000;

    protected function now(): int
    {
        return $this->time;
    }
}

class ChangeRequestsTest extends Base
{
    private const ROWS = [['plugin' => 'Beta', 'action' => 'install', 'from' => null, 'to' => '1.0.0', 'source' => 'x', 'sha256' => 'abc']];

    private string $dir;
    private ClockedChangeRequests $requests;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/modmenu-requests-' . bin2hex(random_bytes(8));
        $this->container['modMenuPrivateStateDir'] = $this->dir;
        $this->requests = new ClockedChangeRequests($this->container);
    }

    protected function tearDown(): void
    {
        PluginSwap::removeTree($this->dir);
        parent::tearDown();
    }

    private function create(int $user = 1): array
    {
        return $this->requests->create(['Beta'], self::ROWS, str_repeat('d', 64), $user, 'admin');
    }

    private function start(string $id): array
    {
        return $this->requests->start($id, self::ROWS, 2, 'boss');
    }

    private function assertRefused(string $message, callable $fn): void
    {
        try {
            $fn();
        } catch (ModMenuException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
            return;
        }
        $this->fail('Not refused: ' . $message);
    }

    public function testCreateStoresAPendingRequestForADay(): void
    {
        $request = $this->create();

        $this->assertMatchesRegularExpression('/\Ar[0-9a-f]{16}\z/', $request['id']);
        $this->assertSame('pending', $request['state']);
        $this->assertSame(['Beta'], $request['names']);
        $this->assertSame(self::ROWS, $request['rows']);
        $this->assertSame('admin', $request['requested_by']);
        $this->assertSame($this->requests->time + 86400, $request['expires_at']);
        $this->assertSame($request, (new ClockedChangeRequests($this->container))->get($request['id']));
        $this->assertSame([$request['id']], array_column($this->requests->pending(), 'id'));
    }

    public function testUnknownOrMalformedIdsFindNothing(): void
    {
        $this->container['configModel']->save(['modmenu_request_bad' => '{"state":"pending"}', 'modmenu_request_r0123456789abcdef' => 'not json']);

        foreach (['', 'bad', 'r0123456789abcdef', 'r0123456789abcdee', "r0123456789abcdef\n", '%', 'r' . str_repeat('_', 16)] as $id) {
            $this->assertNull($this->requests->get($id), $id);
        }
        $this->assertSame([], $this->requests->recent());
    }

    public function testPendingExpiresAfterADayAndCannotStart(): void
    {
        $id = $this->create()['id'];
        $this->requests->time += 86399;
        $this->assertSame('pending', $this->requests->get($id)['state']);
        $this->requests->time += 1;

        $this->assertSame('expired', $this->requests->get($id)['state']);
        $this->assertSame([], $this->requests->pending());
        $this->assertRefused('no longer waiting', fn () => $this->start($id));
        $this->assertRefused('no longer waiting', fn () => $this->requests->withdraw($id, 1));
    }

    public function testOnlyTheRequesterWithdraws(): void
    {
        $id = $this->create()['id'];
        $this->assertRefused('Only the requester', fn () => $this->requests->withdraw($id, 2));
        $this->assertSame('pending', $this->requests->get($id)['state']);

        $this->assertSame('withdrawn', $this->requests->withdraw($id, 1)['state']);
        $this->assertRefused('no longer waiting', fn () => $this->requests->withdraw($id, 1));
        $this->assertRefused('No such request', fn () => $this->requests->withdraw('r0123456789abcdef', 1));
    }

    public function testDeclineNamesWhoDecided(): void
    {
        $request = $this->requests->decline($this->create()['id'], 2, 'boss');

        $this->assertSame(['declined', 'boss', $this->requests->time], [$request['state'], $request['decided_by'], $request['decided_at']]);
        $this->assertRefused('no longer waiting', fn () => $this->start($request['id']));
    }

    public function testASecondApprovalIsRefusedAndTheResultIsKept(): void
    {
        $id = $this->create()['id'];
        $approved = [['to' => '1.0.1'] + self::ROWS[0]];
        $running = $this->requests->start($id, $approved, 2, 'boss');
        $this->assertSame(['running', 'boss', $approved], [$running['state'], $running['decided_by'], $running['rows']]);
        $this->assertRefused('no longer waiting', fn () => $this->start($id));
        $this->assertRefused('no longer waiting', fn () => $this->requests->decline($id, 2, 'boss'));

        $results = [['plugin' => 'Beta', 'outcome' => 'installed', 'message' => '']];
        $done = $this->requests->finish($id, $results);
        $this->assertSame(['done', $results], [$done['state'], $done['results']]);
        $this->assertRefused('not running', fn () => $this->requests->finish($id, []));
    }

    public function testAFailedRunKeepsItsMessage(): void
    {
        $id = $this->create()['id'];
        $this->start($id);

        $failed = $this->requests->finish($id, [], 'It broke.');
        $this->assertSame(['failed', 'It broke.'], [$failed['state'], $failed['message']]);
    }

    public function testARunThatNeverReportsBecomesUnknownAndMayStillFinish(): void
    {
        $id = $this->create()['id'];
        $this->start($id);
        $this->requests->time += 899;
        $this->assertSame('running', $this->requests->get($id)['state']);
        $this->requests->time += 1;
        $this->assertSame('unknown', $this->requests->get($id)['state']);
        $this->assertRefused('no longer waiting', fn () => $this->start($id));

        $this->assertSame('done', $this->requests->finish($id, [])['state']);
    }

    public function testTheEleventhPendingRequestIsRefused(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $ids[] = $this->create()['id'];
        }
        $this->assertRefused('10 requests are already waiting', fn () => $this->create());
        $this->requests->withdraw($ids[0], 1);
        $this->assertSame('pending', $this->create()['state']);
    }

    public function testCreateKeepsTheNewestTwentyFinishedRequests(): void
    {
        $waiting = $this->create()['id'];
        $running = $this->create()['id'];
        $this->start($running);
        for ($i = 0; $i < 22; $i++) {
            $finished[] = $id = $this->create()['id'];
            $this->requests->withdraw($id, 1);
        }
        $newest = $this->create()['id'];

        $this->assertNull($this->requests->get($finished[0]));
        $this->assertNull($this->requests->get($finished[1]));
        $this->assertNotNull($this->requests->get($finished[2]));
        $this->assertNotNull($this->requests->get($waiting));
        $this->assertNotNull($this->requests->get($running));
        $recent = array_column($this->requests->recent(), 'id');
        $this->assertSame([$newest, $finished[21], $finished[20]], array_slice($recent, 0, 3));
        $this->assertCount(20, $recent);
    }

    public function testChangesWaitForTheLock(): void
    {
        $this->create();
        $file = $this->dir . '/requests.lock';
        $this->assertSame('0600', substr(sprintf('%o', fileperms($file)), -4));

        // A lock replaced by a symlink is refused, never followed.
        unlink($file);
        symlink('/etc/hostname', $file);
        $this->assertRefused('lock', fn () => $this->create());
        $this->assertCount(1, $this->requests->pending());
    }
}
