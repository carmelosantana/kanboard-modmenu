<?php

require_once 'tests/units/Base.php';

use JsonRPC\Exception\AccessDeniedException;
use KanboardTests\units\Base;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\ModMenu\Model\ArchiveDownloader;
use Kanboard\Plugin\ModMenu\Model\ChangeRequests;
use Kanboard\Plugin\ModMenu\Model\McpTools;
use Kanboard\Plugin\ModMenu\Model\PluginManager;
use Kanboard\Plugin\ModMenu\Model\PluginSwap;
use PHPUnit\Framework\Attributes\DataProvider;

class FixtureMcpTools extends McpTools
{
    public PluginManager $fakeManager;
    /** Null means a fetch is not expected. */
    public ?array $fetched = null;
    public array $fields = [];

    protected function manager(): PluginManager
    {
        return $this->fakeManager;
    }

    protected function fetch(): array
    {
        if ($this->fetched === null) {
            throw new LogicException('unexpected fetch');
        }
        return $this->fields + [
            'plugins' => $this->fetched, 'errors' => [], 'private_ok' => true, 'frozen' => false,
            'snapshot' => ['epoch' => str_repeat('0', 32), 'generation' => 0], 'quarantined' => [], 'listed' => [],
        ];
    }
}

class McpToolsTest extends Base
{
    private string $root;
    private FixtureMcpTools $tools;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/modmenu-mcp-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/plugins', 0755, true);
        mkdir($this->root . '/disabled', 0755, true);
        $this->container['modMenuPrivateStateDir'] = $this->root . '/state';
        // Any archive download or directory request from these tools is a failure.
        $downloader = $this->createMock(ArchiveDownloader::class);
        $downloader->expects($this->never())->method('download');
        $this->tools = new FixtureMcpTools($this->container);
        $this->tools->fakeManager = (new PluginManager($this->container))
            ->setDirectories($this->root . '/plugins', $this->root . '/disabled')->setArchiveDownloader($downloader);
        $this->login(1, Role::APP_ADMIN);
    }

    protected function tearDown(): void
    {
        session_set('user', []);
        PluginSwap::removeTree($this->root);
        parent::tearDown();
    }

    private function login(int $id, string $role, string $username = 'someone'): void
    {
        session_set('user', $id === 0 ? [] : ['id' => $id, 'username' => $username, 'role' => $role]);
    }

    private function seed(string $name, string $version, array $metadata = [], string $dir = 'plugins'): void
    {
        mkdir("{$this->root}/$dir/$name", 0755, true);
        file_put_contents("{$this->root}/$dir/$name/Plugin.php", "<?php\nnamespace Kanboard\\Plugin\\$name;\n");
        file_put_contents("{$this->root}/$dir/$name/plugin.json", json_encode(['name' => $name, 'version' => $version] + $metadata));
    }

    private static function entry(string $name, string $version, array $fields = []): array
    {
        return $fields + [
            'name' => $name, 'title' => $name, 'version' => $version, 'download' => "https://x/$name.zip", 'status' => 'available',
            'sha256' => hash('sha256', $name . $version), 'source_url' => 'https://raw.githubusercontent.com/owner/repo/main/plugins.json',
            'category' => 'Other', 'description' => "$name description",
        ];
    }

    private function assertRefused(string $message, callable $fn): void
    {
        try {
            $fn();
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
            return;
        }
        $this->fail('Not refused: ' . $message);
    }

    private function tree(): array
    {
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root . '/plugins', FilesystemIterator::SKIP_DOTS)) as $file) {
            $files[(string) $file] = hash_file('sha256', (string) $file);
        }
        ksort($files);
        return $files;
    }

    public static function deniedCalls(): iterable
    {
        $handlers = [
            'listInstalled' => [], 'searchDirectory' => [], 'previewChange' => ['names' => ['Beta']], 'listRequests' => [],
            'createRequest' => ['names' => ['Beta'], 'plan_digest' => str_repeat('a', 64)],
            'withdrawRequest' => ['request_id' => 'r0123456789abcdef'],
        ];
        foreach ($handlers as $handler => $args) {
            foreach (['logged out' => [0, ''], 'user' => [5, Role::APP_USER], 'manager' => [5, Role::APP_MANAGER]] as $who => [$id, $role]) {
                yield "$handler as $who" => [$handler, $args, $id, $role];
            }
        }
    }

    /**
     * Catches a handler that lost its admin check, or that checks only for a login.
     *
     * @dataProvider deniedCalls
     */
    #[DataProvider('deniedCalls')]
    public function testEveryHandlerRefusesAnyoneButAnAppAdmin(string $handler, array $args, int $id, string $role): void
    {
        $this->login($id, $role);

        $this->expectException(AccessDeniedException::class);
        $this->tools->$handler($args);
    }

    public function testInstalledListsWhatIsOnDiskWithoutAFetch(): void
    {
        $this->seed('Alpha', '1.0.0', ['requires' => [['plugin' => 'Base', 'min_version' => '2.0.0', 'reason' => 'why'], ['plugin' => 'Beta']]]);
        $this->seed('Beta', '2.0.0');
        $this->seed('Gone', '3.0.0', [], 'disabled');

        $this->assertSame([
            'plugins' => [
                ['name' => 'Alpha', 'version' => '1.0.0', 'status' => 'active', 'unmet_requirements' => [['plugin' => 'Base', 'min_version' => '2.0.0', 'state' => 'missing']]],
                ['name' => 'Beta', 'version' => '2.0.0', 'status' => 'active', 'unmet_requirements' => []],
            ],
            'total' => 3,
            'next_offset' => 2,
        ], $this->tools->listInstalled(['limit' => 2]));
        $last = $this->tools->listInstalled(['limit' => 2, 'offset' => 2]);
        $this->assertSame([['Gone', 'disabled'], null], [[$last['plugins'][0]['name'], $last['plugins'][0]['status']], $last['next_offset']]);
    }

    public function testDirectoryFiltersPagesAndBoundsText(): void
    {
        $this->tools->fetched = [
            self::entry('Zeta', '1.0.0', ['description' => "Line one\nline two <b>" . str_repeat('x', 400)]),
            self::entry('Alpha', '2.0.0', ['status' => 'update', 'installed_version' => '1.0.0', 'description' => 'Plans the CALENDAR']),
            self::entry('Mid', '1.0.0', ['status' => 'installed', 'installed_version' => '1.0.0', 'title' => 'Calendar']),
        ];
        $this->tools->fields = ['errors' => [['url' => 'https://secret.example/plugins.json', 'message' => 'down']]];

        $all = $this->tools->searchDirectory([]);
        $this->assertSame(['Alpha', 'Mid', 'Zeta'], array_column($all['plugins'], 'name'));
        $this->assertSame([
            'name' => 'Alpha', 'version' => '2.0.0', 'installed_version' => '1.0.0', 'status' => 'update', 'category' => 'Other',
            'source' => 'owner/repo', 'description' => 'Plans the CALENDAR',
        ], $all['plugins'][0]);
        $this->assertSame(200, mb_strlen($all['plugins'][2]['description']));
        $this->assertStringStartsWith('Line one line two', $all['plugins'][2]['description']);
        $this->assertSame([3, 1, null], [$all['total'], $all['source_errors'], $all['next_offset']]);
        $this->assertStringNotContainsString('secret.example', json_encode($all));

        $this->assertSame(['Alpha', 'Mid'], array_column($this->tools->searchDirectory(['query' => 'calendar'])['plugins'], 'name'));
        $this->assertSame(['Alpha'], array_column($this->tools->searchDirectory(['status' => 'update'])['plugins'], 'name'));
        $this->assertSame(3, $this->tools->searchDirectory(['status' => 'any'])['total']);
        $this->assertRefused('status', fn () => $this->tools->searchDirectory(['status' => 'broken']));
        $page = $this->tools->searchDirectory(['limit' => 1, 'offset' => 1]);
        $this->assertSame([['Mid'], 2], [array_column($page['plugins'], 'name'), $page['next_offset']]);
    }

    public function testListsNeverExceedAHundredRows(): void
    {
        $this->tools->fetched = array_map(static fn (int $i) => self::entry('P' . $i, '1.0.0'), range(1, 120));

        $this->assertCount(100, $this->tools->searchDirectory(['limit' => 5000])['plugins']);
        $this->assertCount(50, $this->tools->searchDirectory([])['plugins']);
        $this->assertCount(1, $this->tools->searchDirectory(['limit' => -3, 'offset' => -9])['plugins']);
    }

    public function testPreviewShowsThePlanWithoutDownloadUrls(): void
    {
        $this->seed('Alpha', '1.0.0');
        $this->tools->fetched = [
            self::entry('Alpha', '1.1.0', ['requires' => [['plugin' => 'Base', 'min_version' => '1.0.0']]]),
            self::entry('Beta', '2.0.0'), self::entry('Base', '1.0.0'),
        ];

        $preview = $this->tools->previewChange(['names' => ['Beta', 'Alpha']]);

        $this->assertSame([
            ['plugin' => 'Alpha', 'action' => 'update', 'from' => '1.0.0', 'to' => '1.1.0', 'source' => 'owner/repo', 'sha256' => hash('sha256', 'Alpha1.1.0')],
            ['plugin' => 'Beta', 'action' => 'install', 'from' => null, 'to' => '2.0.0', 'source' => 'owner/repo', 'sha256' => hash('sha256', 'Beta2.0.0')],
        ], $preview['plan']);
        $this->assertSame([['plugin' => 'Alpha', 'needs' => [['plugin' => 'Base', 'action' => 'install', 'min_version' => '1.0.0']]]], $preview['needs']);
        $this->assertSame([[], [], [], false, true], [$preview['skipped'], $preview['blocked'], $preview['conflicts'], $preview['updates_modmenu'], $preview['ready']]);
        $this->assertStringNotContainsString('.zip', json_encode($preview));
    }

    public function testPreviewListsWhatStopsAChange(): void
    {
        $this->seed('OldTheme', '1.0.0');
        $this->tools->fetched = [self::entry('Theme', '1.0.0', ['conflicts' => ['OldTheme']]), self::entry('NoSum', '1.0.0', ['sha256' => ''])];

        $preview = $this->tools->previewChange(['names' => ['theme', 'Theme', 'NoSum']]);

        $this->assertSame([['plugin' => 'theme', 'reason' => 'The directory lists this plugin as "Theme", not "theme". Nothing was installed.']], $preview['skipped']);
        $this->assertSame('NoSum', $preview['blocked'][0]['plugin']);
        $this->assertSame([['plugin' => 'Theme', 'conflicts_with' => ['OldTheme']]], $preview['conflicts']);
        $this->assertFalse($preview['ready']);
    }

    public function testPreviewIsNotReadyWhileSourcesRefuseChanges(): void
    {
        $this->tools->fetched = [self::entry('Beta', '1.0.0')];
        $this->tools->fields = ['private_ok' => false];

        $preview = $this->tools->previewChange(['names' => ['Beta']]);
        $this->assertFalse($preview['ready']);
        $this->assertStringContainsString('Private sources must be reachable', $preview['problem']);
        $this->assertRefused('Private sources must be reachable', fn () => $this->tools->createRequest(['names' => ['Beta'], 'plan_digest' => $preview['plan_digest']]));
    }

    public function testNamesAreCheckedBeforeAnyFetch(): void
    {
        foreach ([[], array_map(static fn (int $i) => "P$i", range(1, 21)), ['a' => ['nested']]] as $names) {
            $this->assertRefused('1 to 20', fn () => $this->tools->previewChange(['names' => $names]));
            $this->assertRefused('1 to 20', fn () => $this->tools->createRequest(['names' => $names, 'plan_digest' => 'x']));
        }
    }

    private function request(array $names = ['Beta']): array
    {
        $digest = $this->tools->previewChange(['names' => $names])['plan_digest'];
        return $this->tools->createRequest(['names' => $names, 'plan_digest' => $digest]);
    }

    public function testCreateStoresARequestAndInstallsNothing(): void
    {
        $this->seed('Alpha', '1.0.0');
        $before = $this->tree();
        $this->tools->fetched = [self::entry('Alpha', '1.1.0'), self::entry('Beta', '2.0.0')];

        $created = $this->request(['Alpha', 'Beta']);

        $this->assertSame('pending', $created['state']);
        $this->assertMatchesRegularExpression('/\Ar[0-9a-f]{16}\z/', $created['request_id']);
        $this->assertSame(['Alpha', 'Beta'], array_column($created['plan'], 'plugin'));
        $this->assertStringContainsString('ChangeRequestController', $created['approve_url']);
        $this->assertStringContainsString($created['request_id'], $created['approve_url']);
        $this->assertStringNotContainsString('http://localhost', $created['approve_url']);
        $this->assertStringContainsString('Settings > ModMenu', $created['next_step']);
        $this->assertMatchesRegularExpression('/\A\d{4}-\d\d-\d\dT[\d:]{8}Z\z/', $created['expires_at']);
        $this->assertSame($before, $this->tree());
    }

    public function testApproveUrlIsAbsoluteOnlyWithAnApplicationUrl(): void
    {
        $this->container['configModel']->save(['application_url' => 'https://kb.example/']);
        $this->container['memoryCache']->flush();
        $this->tools->fetched = [self::entry('Beta', '2.0.0')];

        $this->assertStringStartsWith('https://kb.example/?', $this->request()['approve_url']);
    }

    public function testCreateRefusesAStaleDigest(): void
    {
        $this->tools->fetched = [self::entry('Beta', '2.0.0')];
        $digest = $this->tools->previewChange(['names' => ['Beta']])['plan_digest'];
        $this->tools->fetched = [self::entry('Beta', '2.0.1')];

        $this->assertRefused('Preview it again', fn () => $this->tools->createRequest(['names' => ['Beta'], 'plan_digest' => $digest]));
        $this->assertSame([], $this->tools->listRequests([])['requests']);
    }

    public function testCreateRefusesAPlanThatIsNotReady(): void
    {
        $this->seed('OldTheme', '1.0.0');
        $this->tools->fetched = [
            self::entry('Theme', '1.0.0', ['conflicts' => ['OldTheme']]),
            self::entry('Child', '1.0.0', ['requires' => [['plugin' => 'Base']]]),
            self::entry('Base', '1.0.0'),
        ];

        foreach ([['Theme'], ['Child'], ['Base', 'Missing']] as $names) {
            $this->assertRefused('not ready', fn () => $this->request($names));
        }
        $this->assertSame('pending', $this->request(['Child', 'Base'])['state']);
    }

    public function testCreateRefusesAnEleventhPendingRequest(): void
    {
        $this->tools->fetched = [self::entry('Beta', '2.0.0')];
        for ($i = 0; $i < 10; $i++) {
            $this->request();
        }
        $this->assertRefused('already waiting', fn () => $this->request());
    }

    public function testWithdrawTakesOnlyTheCallersPendingRequest(): void
    {
        $this->tools->fetched = [self::entry('Beta', '2.0.0')];
        $id = $this->request()['request_id'];

        $this->login(7, Role::APP_ADMIN, 'other');
        $this->assertRefused('Only the requester', fn () => $this->tools->withdrawRequest(['request_id' => $id]));
        $this->login(1, Role::APP_ADMIN);
        $this->assertSame(['request_id' => $id, 'state' => 'withdrawn'], $this->tools->withdrawRequest(['request_id' => $id]));
        $this->assertRefused('no longer waiting', fn () => $this->tools->withdrawRequest(['request_id' => $id]));
        $this->assertRefused('No such request', fn () => $this->tools->withdrawRequest(['request_id' => 'r0123456789abcdef']));
    }

    public function testRequestsReportsStateResultsAndVersionsOnDisk(): void
    {
        $this->seed('Alpha', '1.0.0');
        $this->tools->fetched = [self::entry('Alpha', '1.1.0'), self::entry('Beta', '2.0.0')];
        $first = $this->request(['Alpha', 'Beta'])['request_id'];
        $second = $this->request(['Beta'])['request_id'];
        $this->tools->fetched = null; // Reading requests needs no directory.
        $store = new ChangeRequests($this->container);
        $store->start($first, $store->get($first)['rows'], 2, 'boss');
        $store->finish($first, [['plugin' => 'Alpha', 'outcome' => 'failed', 'message' => 'checksum']]);

        $list = $this->tools->listRequests([])['requests'];
        $this->assertSame([[$second, 'pending', ['Beta']], [$first, 'done', ['Alpha', 'Beta']]], array_map(
            static fn (array $r) => [$r['request_id'], $r['state'], $r['plugins']], $list
        ));
        $this->assertArrayHasKey('approve_url', $list[0]);
        $this->assertArrayNotHasKey('approve_url', $list[1]);

        $one = $this->tools->listRequests(['request_id' => $first])['requests'][0];
        $this->assertSame(['someone', 'boss'], [$one['requested_by'], $one['decided_by']]);
        $this->assertSame([['plugin' => 'Alpha', 'outcome' => 'failed', 'message' => 'checksum']], $one['results']);
        $this->assertSame([['plugin' => 'Alpha', 'version' => '1.0.0'], ['plugin' => 'Beta', 'version' => null]], $one['on_disk']);
        $this->assertSame('1.1.0', $one['plan'][0]['to']);
        $this->assertStringNotContainsString('requester_id', json_encode($one));
        $this->assertRefused('No such request', fn () => $this->tools->listRequests(['request_id' => 'r0123456789abcdef']));
    }

    /** The real directory client, so the action and Browse read the same catalog. */
    public function testDirectoryReadsTheConfiguredSources(): void
    {
        $downloader = $this->createMock(ArchiveDownloader::class);
        $downloader->expects($this->once())->method('fetchJson')->willReturn([['name' => 'FromSource', 'version' => '1.0.0', 'download' => 'https://x/a.zip']]);
        $this->container['modMenuDirectoryDownloader'] = $downloader;

        $result = (new McpTools($this->container))->searchDirectory([]);

        $this->assertSame(['FromSource'], array_column($result['plugins'], 'name'));
    }
}
