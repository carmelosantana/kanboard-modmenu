<?php

require_once 'tests/units/Base.php';

use KanboardTests\units\Base;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Controller\PageNotFoundException;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\ModMenu\Controller\ChangeRequestController;
use Kanboard\Plugin\ModMenu\Controller\ModMenuController;
use Kanboard\Plugin\ModMenu\Exception\ModMenuException;
use Kanboard\Plugin\ModMenu\Model\ArchiveDownloader;
use Kanboard\Plugin\ModMenu\Model\ChangeRequests;
use Kanboard\Plugin\ModMenu\Model\McpTools;
use Kanboard\Plugin\ModMenu\Model\PluginManager;
use Kanboard\Plugin\ModMenu\Model\PluginSwap;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

class FixtureChangeRequestController extends ChangeRequestController
{
    public PluginManager $fakeManager;
    public array $catalog = [];
    public array $fields = [];

    protected function manager(): PluginManager
    {
        return $this->fakeManager;
    }

    protected function catalogResult(): array
    {
        return $this->fields + [
            'plugins' => $this->catalog, 'errors' => [], 'private_ok' => true, 'frozen' => false,
            'snapshot' => ['epoch' => str_repeat('0', 32), 'generation' => 0], 'quarantined' => [], 'listed' => [],
        ];
    }
}

/** Approval in the browser: the only place a change request turns into an install. */
class ChangeRequestControllerTest extends Base
{
    private string $root;
    private array $flashes = [];
    private array $redirects = [];
    private array $bodies = [];
    private array $downloads = [];
    private array $notices = [];
    private PluginManager $manager;
    private ChangeRequests $requests;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/modmenu-approve-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/plugins', 0755, true);
        mkdir($this->root . '/disabled', 0755, true);
        $this->container['modMenuPrivateStateDir'] = $this->root . '/state';
        session_set('user', $this->container['userModel']->getById(1));

        $token = $this->getMockBuilder(\Kanboard\Core\Security\Token::class)
            ->setConstructorArgs([$this->container])->onlyMethods(['validateCSRFToken'])->getMock();
        $token->method('validateCSRFToken')->willReturnCallback(static fn ($t) => $t === 'good');
        $this->container['token'] = $token;
        $flash = $this->getMockBuilder(\Kanboard\Core\Session\FlashMessage::class)
            ->setConstructorArgs([$this->container])->onlyMethods(['success', 'failure'])->getMock();
        $flash->method('success')->willReturnCallback(function ($m) { $this->flashes['success'] = $m; });
        $flash->method('failure')->willReturnCallback(function ($m) { $this->flashes['failure'] = $m; });
        $this->container['flash'] = $flash;
        $response = $this->getMockBuilder(\Kanboard\Core\Http\Response::class)
            ->setConstructorArgs([$this->container])->onlyMethods(['redirect', 'html'])->getMock();
        $response->method('redirect')->willReturnCallback(function ($url) { $this->redirects[] = $url; });
        $response->method('html')->willReturnCallback(function ($body) { $this->bodies[] = $body; });
        $this->container['response'] = $response;

        $logger = $this->createMock(\Kanboard\Core\Log\Logger::class);
        $logger->method('notice')->willReturnCallback(function ($message): void { $this->notices[] = (string) $message; });
        $this->container['logger'] = $logger;

        $downloader = $this->createMock(ArchiveDownloader::class);
        $downloader->method('download')->willReturnCallback(function (string $url): string {
            $this->downloads[] = $url;
            $copy = tempnam($this->root, 'download-');
            copy($this->root . '/' . basename($url), $copy);
            return $copy;
        });
        $this->manager = (new PluginManager($this->container))
            ->setDirectories($this->root . '/plugins', $this->root . '/disabled')->setArchiveDownloader($downloader);
        $this->requests = new ChangeRequests($this->container);
    }

    protected function tearDown(): void
    {
        session_set('user', []);
        PluginSwap::removeTree($this->root);
        parent::tearDown();
    }

    /** A release archive and its directory entry. */
    private function release(string $name, string $version, array $fields = []): array
    {
        $file = "$name-$version.zip";
        $zip = new ZipArchive();
        $zip->open($this->root . '/' . $file, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString("$name/Plugin.php", "<?php\nnamespace Kanboard\\Plugin\\$name;\nclass Plugin {}\n");
        $zip->addFromString("$name/plugin.json", json_encode(['name' => $name, 'version' => $version]));
        $zip->close();
        return $fields + [
            'name' => $name, 'version' => $version, 'download' => "https://x/$file", 'source_url' => 'https://x.example/plugins.json',
            'sha256' => hash_file('sha256', $this->root . '/' . $file),
        ];
    }

    private function controller(array $catalog, ?PluginManager $manager = null): FixtureChangeRequestController
    {
        $controller = new FixtureChangeRequestController($this->container);
        $controller->fakeManager = $manager ?? $this->manager;
        $controller->catalog = $catalog;
        return $controller;
    }

    /** @return array{0: string, 1: string} the request id and the digest an admin would see now */
    private function request(array $names, array $catalog): array
    {
        $plan = $this->manager->selectionPlan($names, $catalog);
        $request = $this->requests->create($names, McpTools::displayRows($plan['rows']), $plan['digest'], 9, 'agent.one');
        return [$request['id'], $plan['digest']];
    }

    private function post(string $id, string $digest = '', string $token = 'good', string $method = 'POST'): void
    {
        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => $method], [], [
            'request_id' => $id, 'plan_digest' => $digest, 'csrf_token' => $token,
        ]);
    }

    private function open(string $id): void
    {
        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => 'GET'], ['request_id' => $id]);
    }

    private function assertUntouched(string $id, string $state = 'pending'): void
    {
        $this->assertSame([], $this->downloads);
        $this->assertSame([], glob($this->root . '/plugins/*'));
        $this->assertSame($state, $this->requests->get($id)['state']);
    }

    public static function deniedRoles(): iterable
    {
        foreach (['show', 'approve', 'decline'] as $action) {
            foreach (['logged out' => '', 'user' => Role::APP_USER, 'manager' => Role::APP_MANAGER] as $who => $role) {
                yield "$action as $who" => [$action, $role];
            }
        }
    }

    /**
     * Catches an action that lost its admin check.
     *
     * @dataProvider deniedRoles
     */
    #[DataProvider('deniedRoles')]
    public function testOnlyAnAppAdminSeesOrDecidesARequest(string $action, string $role): void
    {
        $catalog = ['Beta' => $this->release('Beta', '1.0.0')];
        [$id, $digest] = $this->request(['Beta'], $catalog);
        session_set('user', $role === '' ? [] : ['id' => 5, 'username' => 'x', 'role' => $role]);
        $action === 'show' ? $this->open($id) : $this->post($id, $digest);

        try {
            $this->controller($catalog)->$action();
            $this->fail('Allowed');
        } catch (AccessForbiddenException) {
        }
        $this->assertUntouched($id);
        $this->assertSame([], $this->bodies);
    }

    /** Catches a decision that works by link or without the form token. */
    public function testADecisionNeedsAPostWithAValidToken(): void
    {
        $catalog = ['Beta' => $this->release('Beta', '1.0.0')];
        [$id, $digest] = $this->request(['Beta'], $catalog);
        foreach (['approve', 'decline'] as $action) {
            foreach ([['good', 'GET'], ['bad', 'POST']] as [$token, $method]) {
                $this->post($id, $digest, $token, $method);
                try {
                    $this->controller($catalog)->$action();
                    $this->fail("$action allowed with $token $method");
                } catch (AccessForbiddenException) {
                }
                $this->assertUntouched($id);
            }
        }
    }

    public function testAnUnknownRequestIsNotFound(): void
    {
        foreach (['show', 'approve', 'decline'] as $action) {
            $action === 'show' ? $this->open('r0123456789abcdef') : $this->post('r0123456789abcdef');
            try {
                $this->controller([])->$action();
                $this->fail("$action found it");
            } catch (PageNotFoundException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testThePageShowsWhoAsksForWhatAndOffersBothDecisions(): void
    {
        mkdir($this->root . '/plugins/McpServer');
        file_put_contents($this->root . '/plugins/McpServer/Plugin.php', "<?php\nnamespace Kanboard\\Plugin\\McpServer;\n");
        file_put_contents($this->root . '/plugins/McpServer/plugin.json', '{"version":"0.6.1"}');
        $catalog = [
            'Beta' => $this->release('Beta', '1.0.0'),
            'McpServer' => $this->release('McpServer', '0.7.0', ['requires' => [['plugin' => 'Base']]]),
            'Base' => $this->release('Base', '1.0.0'),
        ];
        [$id, $digest] = $this->request(['Beta', 'McpServer'], $catalog);
        $this->open($id);

        $this->controller($catalog)->show();

        $body = $this->bodies[0];
        foreach (['agent.one', 'Beta', 'Install 1.0.0', 'Update 0.6.1 to 0.7.0', 'x.example', substr($catalog['Beta']['sha256'], 0, 12),
            'name="plan_digest" value="' . $digest . '"', 'name="csrf_token"', 'Approve', 'Decline', 'action=approve', 'action=decline',
            'needs Base', 'agents lose their connection'] as $text) {
            $this->assertStringContainsString($text, html_entity_decode($body), $text);
        }
        $this->assertStringNotContainsString('changed since it was requested', $body);
        $this->assertSame([], $this->downloads);
    }

    public function testThePageEscapesDirectoryAndRequesterText(): void
    {
        $catalog = ['Beta' => ['version' => '1.0.0"><script>alert(1)</script>'] + $this->release('Beta', '1.0.0')];
        $plan = $this->manager->selectionPlan(['Beta'], $catalog);
        $request = $this->requests->create(['Beta'], McpTools::displayRows($plan['rows']), $plan['digest'], 9, '<script>who</script>');
        $this->open($request['id']);

        $this->controller($catalog)->show();

        $this->assertStringNotContainsString('<script>alert', $this->bodies[0]);
        $this->assertStringNotContainsString('<script>who', $this->bodies[0]);
    }

    /** Catches: a listing on a trusted site whose archive comes from somewhere else, approved unseen. */
    public function testThePageNamesTheHostTheArchiveComesFrom(): void
    {
        $catalog = ['Beta' => ['download' => 'https://Files.Elsewhere.example/Beta-1.0.0.zip?token=abc'] + $this->release('Beta', '1.0.0')];
        $plan = $this->manager->selectionPlan(['Beta'], $catalog);
        $request = $this->requests->create(['Beta'], McpTools::displayRows($plan['rows']), $plan['digest'], 9, 'agent.one');
        $this->open($request['id']);

        $this->controller($catalog)->show();

        $this->assertStringContainsString('Downloads from files.elsewhere.example', $this->bodies[0]);
        $this->assertStringNotContainsString('token=abc', $this->bodies[0]);
    }

    public function testApproveRunsThePlanAndStoresTheResult(): void
    {
        $catalog = ['Beta' => $this->release('Beta', '1.0.0')];
        [$id, $digest] = $this->request(['Beta'], $catalog);
        $this->post($id, $digest);

        $this->controller($catalog)->approve();

        $this->assertSame('Installed 1: Beta.', $this->flashes['success']);
        $this->assertFileExists($this->root . '/plugins/Beta/Plugin.php');
        $request = $this->requests->get($id);
        $this->assertSame(['done', 'admin'], [$request['state'], $request['decided_by']]);
        $this->assertSame([['plugin' => 'Beta', 'outcome' => 'installed', 'message' => '']], $request['results']);
        $this->assertStringContainsString($id, end($this->redirects));
        $this->assertSame([
            "ModMenu: request $id by agent.one approved by admin: install Beta 1.0.0",
            "ModMenu: request $id finished: Beta installed",
        ], $this->notices);

        // A second click finds nothing left to approve.
        $this->downloads = [];
        $this->post($id, $digest);
        $this->controller($catalog)->approve();
        $this->assertStringContainsString('no longer waiting', $this->flashes['failure']);
        $this->assertSame([], $this->downloads);
    }

    public function testMixedResultsAreStoredPerPluginAndFlashedAsAFailure(): void
    {
        $catalog = ['Beta' => $this->release('Beta', '1.0.0'), 'Gamma' => $this->release('Gamma', '1.0.0')];
        [$id, $digest] = $this->request(['Beta', 'Gamma'], $catalog);
        file_put_contents($this->root . '/Gamma-1.0.0.zip', 'tampered');
        $this->post($id, $digest);

        $this->controller($catalog)->approve();

        $results = array_column($this->requests->get($id)['results'], null, 'plugin');
        $this->assertSame(['installed', 'failed'], [$results['Beta']['outcome'], $results['Gamma']['outcome']]);
        $this->assertStringContainsString('checksum', $results['Gamma']['message']);
        $this->assertSame('done', $this->requests->get($id)['state']);
        $this->assertStringContainsString('Could not change Gamma', $this->flashes['failure']);
        $this->assertArrayNotHasKey('success', $this->flashes);
    }

    /** Catches an approval that trusts the stored plan, or the posted names, over today's directory. */
    public function testAChangedPlanIsRefusedThenShownForReview(): void
    {
        $catalog = ['Beta' => $this->release('Beta', '1.0.0')];
        [$id, $digest] = $this->request(['Beta'], $catalog);
        $newer = ['Beta' => $this->release('Beta', '1.0.1')];
        $this->post($id, $digest);
        $this->controller($newer)->approve();
        $this->assertUntouched($id);
        $this->assertStringContainsString('changed', $this->flashes['failure']);
        $this->assertStringContainsString($id, end($this->redirects));

        $this->open($id);
        $this->controller($newer)->show();
        $this->assertStringContainsString('changed since it was requested', $this->bodies[0]);
        $this->assertStringContainsString('Install 1.0.1', $this->bodies[0]);

        $this->post($id, $this->manager->selectionPlan(['Beta'], $newer)['digest']);
        $this->controller($newer)->approve();
        $this->assertSame(['done', '1.0.1'], [$this->requests->get($id)['state'], $this->requests->get($id)['rows'][0]['to']]);
    }

    public function testAnUnreachablePrivateSourceRefusesBeforeAnyDownload(): void
    {
        $catalog = ['Beta' => $this->release('Beta', '1.0.0')];
        [$id, $digest] = $this->request(['Beta'], $catalog);
        $controller = $this->controller($catalog);
        $controller->fields = ['private_ok' => false];
        $this->post($id, $digest);
        $controller->approve();
        $this->assertUntouched($id);
        $this->assertStringContainsString('Private sources must be reachable', $this->flashes['failure']);

        $this->open($id);
        $controller->show();
        $this->assertStringContainsString('Private sources must be reachable', $this->bodies[0]);
        $this->assertStringNotContainsString('action=approve', $this->bodies[0]);
        $this->assertStringContainsString('action=decline', $this->bodies[0]);
    }

    public function testAPlanThatCanNoLongerRunIsRefused(): void
    {
        $catalog = ['Beta' => $this->release('Beta', '1.0.0')];
        [$id] = $this->request(['Beta'], $catalog);
        $catalog['Beta']['requires'] = [['plugin' => 'Missing']];
        $this->post($id, $this->manager->selectionPlan(['Beta'], $catalog)['digest']);

        $this->controller($catalog)->approve();

        $this->assertUntouched($id);
        $this->assertStringContainsString('cannot run', $this->flashes['failure']);
    }

    /** One name may have been handled on Browse meanwhile. The rest still runs, and the page says what was skipped. */
    public function testANameThatNeedsNothingAnymoreIsSkipped(): void
    {
        $catalog = ['Beta' => $this->release('Beta', '1.0.0'), 'Gamma' => $this->release('Gamma', '1.0.0')];
        [$id] = $this->request(['Beta', 'Gamma'], $catalog);
        $this->manager->applySelected(['Gamma'], $catalog);
        $this->open($id);
        $this->controller($catalog)->show();
        $this->assertStringContainsString('Will be skipped', $this->bodies[0]);
        $this->assertStringContainsString('Already up to date.', $this->bodies[0]);

        $this->post($id, $this->manager->selectionPlan(['Beta', 'Gamma'], $catalog)['digest']);
        $this->controller($catalog)->approve();

        $this->assertSame(['Beta' => 'installed', 'Gamma' => 'skipped'], array_column($this->requests->get($id)['results'], 'outcome', 'plugin'));
        $this->open($id);
        $this->controller($catalog)->show();
        $this->assertStringNotContainsString('Will be skipped', $this->bodies[1]);
        $this->assertStringContainsString('Already up to date.', $this->bodies[1]);
    }

    public function testAnExpiredRequestCannotBeApproved(): void
    {
        $catalog = ['Beta' => $this->release('Beta', '1.0.0')];
        [$id, $digest] = $this->request(['Beta'], $catalog);
        $row = json_decode($this->container['configModel']->getOption('modmenu_request_' . $id), true);
        $this->container['configModel']->save(['modmenu_request_' . $id => json_encode(['expires_at' => time() - 1] + $row)]);
        $this->post($id, $digest);

        $this->controller($catalog)->approve();

        $this->assertUntouched($id, 'expired');
        $this->assertStringContainsString('no longer waiting', $this->flashes['failure']);
    }

    public function testDeclineChangesNothingButTheRequest(): void
    {
        $catalog = ['Beta' => $this->release('Beta', '1.0.0')];
        [$id] = $this->request(['Beta'], $catalog);
        $this->post($id);

        $this->controller($catalog)->decline();

        $this->assertUntouched($id, 'declined');
        $this->assertSame('Request declined. Nothing was changed.', $this->flashes['success']);
        $this->open($id);
        $this->controller($catalog)->show();
        $this->assertStringNotContainsString('action=approve', $this->bodies[0]);
        $this->assertStringContainsString('Declined', $this->bodies[0]);
    }

    public function testARunThatBreaksIsRecordedAsFailed(): void
    {
        foreach ([new ModMenuException('Sources changed; try again'), new RuntimeException('secret detail')] as $error) {
            $manager = $this->createMock(PluginManager::class);
            $manager->method('isConfigured')->willReturn(true);
            $manager->method('selectionPlan')->willReturn(['rows' => [], 'digest' => 'same', 'runnable' => true]);
            $manager->method('applySelected')->willThrowException($error);
            $id = $this->requests->create(['Beta'], [], 'same', 9, 'agent.one')['id'];
            $this->post($id, 'same');

            try {
                $this->controller([], $manager)->approve();
                $this->assertInstanceOf(ModMenuException::class, $error);
            } catch (RuntimeException $e) {
                $this->assertSame($error, $e);
            }
            $request = $this->requests->get($id);
            $this->assertSame('failed', $request['state']);
            $this->assertStringNotContainsString('secret', $request['message']);
        }
    }

    /**
     * Once ModMenu has replaced itself, a class first loaded by this request would come from the new version.
     *
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testNoModMenuClassLoadsAfterModMenuReplacedItself(): void
    {
        $loaded = [];
        $manager = $this->createMock(PluginManager::class);
        $manager->method('isConfigured')->willReturn(true);
        $manager->method('selectionPlan')->willReturn(['rows' => [], 'digest' => 'same', 'runnable' => true]);
        $manager->expects($this->once())->method('applySelected')->with(['ModMenu'], $this->anything(), $this->anything(), 'same')
            ->willReturnCallback(function () use (&$loaded): array {
                class_exists(PluginSwap::class); // The swap itself loads it.
                spl_autoload_register(static function (string $class) use (&$loaded): void {
                    if (str_starts_with($class, 'Kanboard\\Plugin\\ModMenu\\')) {
                        $loaded[] = $class;
                    }
                }, true, true);
                return ['installed' => [], 'updated' => ['ModMenu'], 'skipped' => [], 'failed' => []];
            });
        $id = $this->requests->create(['ModMenu'], [], 'same', 9, 'agent.one')['id'];
        $this->post($id, 'same');

        $this->controller([], $manager)->approve();

        $this->assertSame([], $loaded);
        $this->assertSame('done', $this->requests->get($id)['state']);
        $this->assertStringContainsString('ModMenu updated to', $this->flashes['success']);
        $this->assertStringNotContainsString($id, end($this->redirects));
    }

    public function testInstalledShowsWaitingRequestsOnly(): void
    {
        $catalog = ['Beta' => $this->release('Beta', '1.0.0')];
        [$id] = $this->request(['Beta'], $catalog);
        [$declined] = $this->request(['Beta'], $catalog);
        $this->requests->decline($declined, 1, 'admin');
        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => 'GET']);

        (new ModMenuController($this->container))->show();

        $this->assertStringContainsString('agent.one', $this->bodies[0]);
        $this->assertStringContainsString($id, $this->bodies[0]);
        $this->assertStringNotContainsString($declined, $this->bodies[0]);
        $this->requests->decline($id, 1, 'admin');
        (new ModMenuController($this->container))->show();
        $this->assertStringNotContainsString('waiting for approval', $this->bodies[1]);
    }
}
