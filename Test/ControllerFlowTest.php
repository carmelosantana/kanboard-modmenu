<?php

require_once 'tests/units/Base.php';

use KanboardTests\units\Base;
use Kanboard\Plugin\ModMenu\Controller\ModMenuController;
use Kanboard\Plugin\ModMenu\Controller\UploadController;
use Kanboard\Plugin\ModMenu\Exception\ModMenuException;
use Kanboard\Plugin\ModMenu\Model\ArchiveDownloader;
use Kanboard\Plugin\ModMenu\Model\GithubUrl;
use Kanboard\Plugin\ModMenu\Model\OperationJournal;
use Kanboard\Plugin\ModMenu\Model\PrivateState;
use Kanboard\Plugin\ModMenu\Model\PluginManager;
use Kanboard\Plugin\ModMenu\Model\PluginSwap;
use Kanboard\Plugin\ModMenu\Model\SourceRepository;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Session\FlashMessage;

/** Controller under test with the manager and catalog swapped for fakes. */
class FlowTestController extends ModMenuController
{
    public $fakeManager;
    public $fakeCatalog = [];
    public array $fakeResult = [];
    public ?Closure $afterCatalogResult = null;
    public bool $runMigrateCalled = false;
    public bool $failIfRunMigrateCalled = false;

    protected function manager(): PluginManager
    {
        return $this->fakeManager;
    }

    /** The fetch result of a public-only install with no private state, unless a test overrides fields. */
    protected function catalogResult(): array
    {
        $result = array_replace([
            'plugins' => $this->fakeCatalog,
            'errors' => [],
            'private_ok' => true,
            'frozen' => false,
            'snapshot' => ['epoch' => str_repeat('0', 32), 'generation' => 0],
            'quarantined' => [],
            'listed' => [],
        ], $this->fakeResult);
        if ($this->afterCatalogResult !== null) {
            ($this->afterCatalogResult)();
            $this->afterCatalogResult = null;
        }
        return $result;
    }

    public function runMigrate()
    {
        $this->runMigrateCalled = true;
        if ($this->failIfRunMigrateCalled) {
            return;
        }
        return parent::runMigrate();
    }
}

/**
 * Update-all and the conflict prompt, driven through the real controller
 * actions with an admin session, a valid CSRF token and a fake PluginManager.
 */
class ControllerFlowTest extends Base
{
    private $flashes;
    private $redirects;
    private $bodies;
    private $json = [];
    private string $privateStateDir;

    public function setUp(): void
    {
        parent::setUp();
        $this->privateStateDir = sys_get_temp_dir() . '/modmenu-flow-state-' . bin2hex(random_bytes(8));
        $this->container['modMenuPrivateStateDir'] = $this->privateStateDir;
        $this->flashes = [];
        $this->redirects = [];
        $this->bodies = [];

        // The page layout renders the header for the logged-in user.
        session_set('user', $this->container['userModel']->getById(1));

        $session = $this->getMockBuilder(\Kanboard\Core\User\UserSession::class)
            ->setConstructorArgs([$this->container])->onlyMethods(['isAdmin'])->getMock();
        $session->method('isAdmin')->willReturn(true);
        $this->container['userSession'] = $session;

        $token = $this->getMockBuilder(\Kanboard\Core\Security\Token::class)
            ->setConstructorArgs([$this->container])->onlyMethods(['validateCSRFToken'])->getMock();
        $token->method('validateCSRFToken')->willReturnCallback(fn ($t) => $t === 'good');
        $this->container['token'] = $token;

        $flash = $this->getMockBuilder(\Kanboard\Core\Session\FlashMessage::class)
            ->setConstructorArgs([$this->container])->onlyMethods(['success', 'failure'])->getMock();
        $flash->method('success')->willReturnCallback(function ($m) { $this->flashes['success'] = $m; });
        $flash->method('failure')->willReturnCallback(function ($m) { $this->flashes['failure'] = $m; });
        $this->container['flash'] = $flash;

        $response = $this->getMockBuilder(\Kanboard\Core\Http\Response::class)
            ->setConstructorArgs([$this->container])->onlyMethods(['redirect', 'html', 'json'])->getMock();
        $response->method('redirect')->willReturnCallback(function ($url) { $this->redirects[] = $url; });
        $response->method('json')->willReturnCallback(function ($data) { $this->json[] = $data; });
        $response->method('html')->willReturnCallback(function ($body) { $this->bodies[] = $body; });
        $this->container['response'] = $response;
    }

    private function post(array $values): void
    {
        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => 'POST'], [], $values + ['csrf_token' => 'good']);
    }

    private function controller($manager, array $catalog = []): FlowTestController
    {
        $c = new FlowTestController($this->container);
        $c->fakeManager = $manager;
        $c->fakeCatalog = $catalog;
        return $c;
    }

    private function manager(): PluginManager
    {
        return $this->createMock(PluginManager::class);
    }

    private function migrationFixture(?string $successor = 'Harbor', ?array $harbor = null, ?PluginManager $manager = null): PluginManager
    {
        $root = sys_get_temp_dir() . '/modmenu-migrate-' . bin2hex(random_bytes(8));
        $this->migrationFixtureRoot = $root;
        mkdir($root . '/active/ShadcnTheme', 0755, true);
        file_put_contents($root . '/active/ShadcnTheme/Plugin.php', '<?php');
        file_put_contents($root . '/active/ShadcnTheme/plugin.json', json_encode([
            'deprecated' => ['superseded_by' => $successor],
        ]));
        if ($harbor !== null) {
            mkdir($root . '/disabled/Harbor', 0755, true);
            file_put_contents($root . '/disabled/Harbor/Plugin.php', '<?php');
            file_put_contents($root . '/disabled/Harbor/plugin.json', json_encode($harbor));
        }
        return ($manager ?? new PluginManager($this->container))->setDirectories($root . '/active', $root . '/disabled');
    }

    private ?string $migrationFixtureRoot = null;

    public function testSourcesAddFieldRendersItsPlaceholder(): void
    {
        $this->controller($this->manager())->sources();

        $this->assertMatchesRegularExpression('~<input\b[^>]*id="form-url"[^>]*placeholder="https://example\.com/plugins\.json"~', $this->bodies[0]);
    }

    public function testRemoveSourceRefusesWithoutConfirmation(): void
    {
        $this->migrationFixture();
        $this->container['modMenuPrivateStateDir'] = $this->migrationFixtureRoot.'/state';
        $url = SourceRepository::DEFAULT_SOURCE;
        $repository = new SourceRepository($this->container);
        $this->post(['url' => $url]);

        try {
            $this->controller($this->manager())->removeSource();
        } catch (AccessForbiddenException) {
        }
        $this->assertSame([$url], $repository->getSources());

        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => 'GET'], [], [
            'url' => $url, 'confirmed' => '1', 'csrf_token' => 'good',
        ]);
        try {
            $this->controller($this->manager())->removeSource();
        } catch (AccessForbiddenException) {
        }
        $this->assertSame([$url], $repository->getSources());

        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => 'GET'], ['url' => $url]);
        $this->controller($this->manager())->confirmRemoveSource();
        $this->assertStringContainsString('method="post"', $this->bodies[0]);
        $this->assertStringContainsString('name="csrf_token"', $this->bodies[0]);
        $this->assertStringContainsString('name="confirmed" value="1"', $this->bodies[0]);
        $this->assertStringContainsString('name="url" value="'.$url.'"', $this->bodies[0]);

        $this->post(['url' => $url, 'confirmed' => '1']);
        $this->controller($this->manager())->removeSource();
        $this->assertSame([], $repository->getSources());
    }

    public function testUninstallRefusesWithoutConfirmation(): void
    {
        $manager = $this->migrationFixture();
        $this->container['modMenuPrivateStateDir'] = $this->migrationFixtureRoot.'/state';
        $file = $this->migrationFixtureRoot.'/active/ShadcnTheme/Plugin.php';
        $values = ['name' => 'ShadcnTheme'];
        $this->post($values);
        try {
            $this->controller($manager)->uninstall();
        } catch (AccessForbiddenException) {
        }
        $this->assertFileExists($file);

        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => 'GET'], [], $values + [
            'confirmed' => '1', 'csrf_token' => 'good',
        ]);
        try {
            $this->controller($manager)->uninstall();
        } catch (AccessForbiddenException) {
        }
        $this->assertFileExists($file);

        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => 'GET'], $values);
        $this->controller($manager)->confirm();
        $this->assertStringContainsString('action=uninstall', $this->bodies[0]);
        $this->assertStringContainsString('method="post"', $this->bodies[0]);
        $this->assertStringContainsString('name="csrf_token"', $this->bodies[0]);
        $this->assertStringContainsString('name="confirmed" value="1"', $this->bodies[0]);

        $this->post($values + ['confirmed' => '1']);
        $this->controller($manager)->uninstall();
        $this->assertFileDoesNotExist($file);
    }

    public function tearDown(): void
    {
        PluginSwap::removeTree($this->privateStateDir);
        if ($this->migrationFixtureRoot !== null) {
            \Kanboard\Plugin\ModMenu\Model\PluginSwap::removeTree($this->migrationFixtureRoot);
        }
        parent::tearDown();
    }

    public function testMigrateShowsInstallDisableAndEnableSteps()
    {
        $this->assertMigrationConfirmation(null, true);
    }

    public function testMigrateOmitsInstallStepForInstalledSuccessor()
    {
        $this->assertMigrationConfirmation([], false);
    }

    private function assertMigrationConfirmation(?array $harbor, bool $showInstall): void
    {
        $manager = $this->migrationFixture('Harbor', $harbor);
        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => 'GET'], ['name' => 'ShadcnTheme']);
        $this->controller($manager, ['Harbor' => ['download' => 'https://x/harbor.zip']])->migrate();

        $this->assertCount(1, $this->bodies);
        $body = $this->bodies[0];
        foreach (['Migrate ShadcnTheme to Harbor?', 'Disable ShadcnTheme', 'Enable Harbor',
            'ShadcnTheme stays installed but disabled. Remove it later if you like.', 'runMigrate', 'Cancel'] as $text) {
            $this->assertStringContainsString($text, $body);
        }
        $this->assertSame($showInstall, str_contains($body, 'Install Harbor'));
        $this->migrationDigestFrom($body);
    }

    private function migrationDigestFrom(string $body): string
    {
        $this->assertSame(1, preg_match('/name="plan_digest" value="([a-f0-9]{64})"/', $body, $matches));
        return $matches[1];
    }

    private function confirmMigration(PluginManager $manager, array $catalog = []): string
    {
        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => 'GET'], ['name' => 'ShadcnTheme']);
        $this->controller($manager, $catalog)->migrate();
        return $this->migrationDigestFrom(array_pop($this->bodies));
    }

    /** @dataProvider changedMigrationCatalogs */
    public function testChangedOrMissingDigestReRendersThePlanWithoutDownloading(string $change): void
    {
        $manager = $this->migrationFixture();
        $catalog = [
            'Harbor' => ['download' => 'https://x/harbor.zip', 'sha256' => str_repeat('a', 64)],
            'Foundation' => ['download' => 'https://x/foundation.zip', 'sha256' => str_repeat('b', 64)],
        ];
        if (str_starts_with($change, 'dependency ')) {
            $catalog['Harbor']['requires'] = [['plugin' => 'Foundation']];
        }
        $downloader = $this->createMock(ArchiveDownloader::class);
        $downloader->expects($this->never())->method('download');
        $manager->setArchiveDownloader($downloader);
        $before = scandir($this->migrationFixtureRoot);
        $installed = $manager->installedMap();
        $digest = $this->confirmMigration($manager, $catalog);

        switch ($change) {
            case 'new step':
                $catalog['Harbor']['requires'] = [['plugin' => 'Foundation']];
                break;
            case 'successor URL':
                $catalog['Harbor']['download'] = 'https://x/new-harbor.zip';
                break;
            case 'successor checksum':
                $catalog['Harbor']['sha256'] = str_repeat('c', 64);
                break;
            case 'dependency URL':
                $catalog['Foundation']['download'] = 'https://x/new-foundation.zip';
                break;
            case 'dependency checksum':
                $catalog['Foundation']['sha256'] = str_repeat('d', 64);
                break;
        }
        $post = ['name' => 'ShadcnTheme'];
        if ($change !== 'missing') {
            $post['plan_digest'] = $digest;
        }
        $hasDependencies = str_starts_with($change, 'dependency ');
        if ($hasDependencies) {
            $post['action'] = 'migrate';
        }
        $this->post($post);
        $controller = $this->controller($manager, $catalog);
        $hasDependencies ? $controller->resolve() : $controller->runMigrate();

        $this->assertSame(['failure' => 'The plan changed since you confirmed it. Review it again.'], $this->flashes);
        $this->assertSame([], $this->redirects);
        $this->assertCount(1, $this->bodies);
        $newDigest = $this->migrationDigestFrom($this->bodies[0]);
        if ($change === 'missing') {
            $this->assertSame($digest, $newDigest);
        } else {
            $this->assertNotSame($digest, $newDigest);
        }
        $this->assertSame($hasDependencies || $change === 'new step', str_contains($this->bodies[0], 'Install Foundation'));
        $this->assertSame($before, scandir($this->migrationFixtureRoot));
        $this->assertSame($installed, $manager->installedMap());
    }

    public static function changedMigrationCatalogs(): array
    {
        $changes = ['missing', 'new step', 'successor URL', 'successor checksum', 'dependency URL', 'dependency checksum'];
        return array_combine($changes, array_map(static fn ($change) => [$change], $changes));
    }

    public function testRunMigrateRefusesModMenuUpdateBeforeAnyDiskChange(): void
    {
        $manager = $this->migrationFixture('Harbor', ['requires' => [['plugin' => 'ModMenu', 'min_version' => '9.0.0']]]);
        $root = $this->migrationFixtureRoot;
        mkdir($root . '/active/ModMenu');
        file_put_contents($root . '/active/ModMenu/Plugin.php', '<?php');
        $before = scandir($root);
        $installed = $manager->installedMap();
        $catalog = ['ModMenu' => ['download' => 'https://x/modmenu.zip', 'version' => '9.0.0']];
        $downloader = $this->createMock(ArchiveDownloader::class);
        $downloader->expects($this->never())->method('download');
        $manager->setArchiveDownloader($downloader);

        $this->post(['name' => 'ShadcnTheme', 'action' => 'migrate']);
        $this->controller($manager, $catalog)->resolve();

        $this->assertSame(['failure' => "A migration can't update ModMenu itself. Update ModMenu first, then migrate."], $this->flashes);
        $this->assertSame($before, scandir($root));
        $this->assertSame($installed, $manager->installedMap());
    }

    public function testRunMigrateWithoutCsrfChangesNothing()
    {
        $manager = $this->migrationFixture('Harbor', []);
        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => 'POST'], [], ['name' => 'ShadcnTheme']);
        $before = $manager->installedMap();
        try {
            $this->controller($manager)->runMigrate();
            $this->fail('Expected CSRF rejection.');
        } catch (AccessForbiddenException $e) {
            $this->assertSame($before, $manager->installedMap());
        }
    }

    public function testRunMigrateRejectsGetWithValidToken()
    {
        $manager = $this->migrationFixture('Harbor', []);
        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => 'GET'], [], [
            'name' => 'ShadcnTheme', 'csrf_token' => 'good',
        ]);
        $before = $manager->installedMap();
        try {
            $this->controller($manager)->runMigrate();
            $this->fail('Expected GET rejection.');
        } catch (AccessForbiddenException $e) {
            $this->assertSame($before, $manager->installedMap());
        }
    }

    public function testRunMigrateKeepsOldPluginActiveWhenInstallFails()
    {
        $manager = $this->migrationFixture();
        $downloader = $this->createMock(ArchiveDownloader::class);
        $downloader->expects($this->once())->method('download')->with('https://x/harbor.zip')
            ->willThrowException(new ModMenuException('Unable to download the plugin archive.'));
        $manager->setArchiveDownloader($downloader);

        $this->assertMigrationFailure($manager, "Couldn't migrate ShadcnTheme to Harbor, so nothing changed. Couldn't install Harbor, so ShadcnTheme stays active. Unable to download the plugin archive.", [
            'Harbor' => ['download' => 'https://x/harbor.zip', 'sha256' => str_repeat('0', 64)],
        ]);
    }

    public function testRunMigrateWithoutSuccessorChangesNothing()
    {
        $this->assertMigrationFailure($this->migrationFixture(null), 'ShadcnTheme has no successor to migrate to.');
    }

    public function testRunMigrateRejectsSelfReference()
    {
        $this->assertMigrationFailure($this->migrationFixture('ShadcnTheme'), 'ShadcnTheme has no successor to migrate to.');
    }

    public function testRunMigrateWithoutCatalogEntryChangesNothing()
    {
        $manager = $this->migrationFixture();
        $catalog = ['Harbor' => ['download' => 'https://x/harbor.zip']];
        $digest = $this->confirmMigration($manager, $catalog);
        $before = $manager->installedMap();
        $this->post(['name' => 'ShadcnTheme', 'plan_digest' => $digest]);
        $this->controller($manager)->runMigrate();

        $this->assertSame(['failure' => 'The plan changed since you confirmed it. Review it again.'], $this->flashes);
        $this->assertCount(1, $this->bodies);
        $this->assertStringContainsString('Harbor is not in the plugin directory, so nothing changed.', $this->bodies[0]);
        $this->assertStringNotContainsString('name="plan_digest"', $this->bodies[0]);
        $this->assertSame($before, $manager->installedMap());
    }

    private function assertMigrationFailure(PluginManager $manager, string $message, array $catalog = []): void
    {
        $before = $manager->installedMap();
        $post = ['name' => 'ShadcnTheme'];
        if ($catalog !== []) {
            $post['plan_digest'] = $this->confirmMigration($manager, $catalog);
        }
        $this->post($post);
        $this->controller($manager, $catalog)->runMigrate();

        $this->assertSame(['failure' => $message], $this->flashes);
        $this->assertSame($before, $manager->installedMap());
    }

    public function testRunMigrateUsesInstalledSuccessorAndRedirectsToInstalled()
    {
        $manager = $this->migrationFixture('Harbor', []);
        $digest = $this->confirmMigration($manager);
        $this->post(['name' => 'ShadcnTheme', 'successor' => 'Other', 'archive_url' => 'https://x/other.zip', 'plan_digest' => $digest]);
        $this->controller($manager)->runMigrate();

        $this->assertSame(['success' => 'Migrated ShadcnTheme to Harbor. ShadcnTheme stays installed but disabled.'], $this->flashes);
        $this->assertSame([$this->container['helper']->url->to('ModMenuController', 'show', ['plugin' => 'ModMenu'])], $this->redirects);
        $installed = $manager->installedMap();
        $this->assertSame('active', $installed['Harbor']['status']);
        $this->assertSame('disabled', $installed['ShadcnTheme']['status']);
    }

    public function testRunMigrateFlashesTheCleanupWarningAsFailure(): void
    {
        $warning = "The migration finished, but ModMenu couldn&#039;t remove an old copy (journal 0123456789abcdef). Other plugins can still be changed. ModMenu retries the cleanup on each visit.";
        $manager = $this->getMockBuilder(PluginManager::class)->setConstructorArgs([$this->container])
            ->onlyMethods(['migrationCleanupWarning'])->getMock();
        $manager->expects($this->once())->method('migrationCleanupWarning')->willReturn($warning);
        $this->migrationFixture('Harbor', [], $manager);
        $digest = $this->confirmMigration($manager);
        $this->post(['name' => 'ShadcnTheme', 'plan_digest' => $digest]);

        $this->controller($manager)->runMigrate();

        $this->assertSame([
            'failure' => 'Migrated ShadcnTheme to Harbor. ShadcnTheme stays installed but disabled. ' . $warning,
        ], $this->flashes);
        $this->assertSame([$this->container['helper']->url->to('ModMenuController', 'show', ['plugin' => 'ModMenu'])], $this->redirects);
        $installed = $manager->installedMap();
        $this->assertSame('active', $installed['Harbor']['status']);
        $this->assertSame('disabled', $installed['ShadcnTheme']['status']);
    }

    public function testRunMigratePromptsToResolveSuccessorRequirementsAndContinuesAfterConfirmation()
    {
        $manager = $this->migrationFixture('Harbor', ['requires' => [['plugin' => 'Foundation']]]);
        $foundation = $this->migrationFixtureRoot . '/disabled/Foundation';
        mkdir($foundation);
        file_put_contents($foundation . '/Plugin.php', '<?php');
        $before = $manager->installedMap();
        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => 'GET'], ['name' => 'ShadcnTheme']);
        $this->controller($manager)->migrate();

        $this->assertCount(1, $this->bodies);
        $this->assertStringContainsString('Resolve dependencies', $this->bodies[0]);
        $this->assertStringContainsString('Enable Foundation', $this->bodies[0]);
        $this->assertSame($before, $manager->installedMap());

        $digest = $this->migrationDigestFrom($this->bodies[0]);
        $this->post(['name' => 'ShadcnTheme', 'action' => 'migrate', 'plan_digest' => $digest]);
        $this->controller($manager)->resolve();

        $installed = $manager->installedMap();
        $this->assertSame('active', $installed['Foundation']['status']);
        $this->assertSame('active', $installed['Harbor']['status']);
        $this->assertSame('disabled', $installed['ShadcnTheme']['status']);
    }

    public function testRunMigrateRejectsActiveConflictBeforeResolvingDependencies()
    {
        $manager = $this->getMockBuilder(PluginManager::class)
            ->setConstructorArgs([$this->container])->onlyMethods(['resolveDependencies'])->getMock();
        $manager->expects($this->never())->method('resolveDependencies');
        $this->migrationFixture('Harbor', [
            'requires' => [['plugin' => 'Foundation']],
            'conflicts' => ['OtherTheme'],
            'replaces' => ['ShadcnTheme'],
        ], $manager);
        foreach (['disabled/Foundation', 'active/OtherTheme'] as $folder) {
            $path = $this->migrationFixtureRoot . '/' . $folder;
            mkdir($path);
            file_put_contents($path . '/Plugin.php', '<?php');
        }
        $this->assertNotEmpty($manager->migrationCheck('ShadcnTheme', 'Harbor', [])['plan']);
        $before = $manager->installedMap();
        $digest = $this->confirmMigration($manager);
        $this->post(['name' => 'ShadcnTheme', 'action' => 'migrate', 'plan_digest' => $digest]);
        $this->controller($manager)->runMigrate();

        $this->assertSame(['failure' => 'Harbor conflicts with OtherTheme. Disable them first.'], $this->flashes);
        $this->assertSame($before, $manager->installedMap());
    }

    public function testMissingSuccessorPreflightLeavesBothDirectoriesUntouched()
    {
        $manager = $this->migrationFixture();
        $root = $this->migrationFixtureRoot;
        mkdir($root . '/disabled/Foundation', 0755, true);
        file_put_contents($root . '/disabled/Foundation/Plugin.php', '<?php');
        mkdir($root . '/active/OtherTheme');
        file_put_contents($root . '/active/OtherTheme/Plugin.php', '<?php');
        $snapshot = static fn () => [scandir($root . '/active'), scandir($root . '/disabled')];
        $before = $snapshot();

        $zipPath = $root . '/harbor.zip';
        $zip = new ZipArchive();
        $zip->open($zipPath, ZipArchive::CREATE);
        $zip->addFromString('Harbor/Plugin.php', "<?php\n" . 'namespace Kanboard\\Plugin\\Harbor;');
        $zip->close();
        $downloads = [];
        $downloader = $this->createMock(ArchiveDownloader::class);
        $downloader->method('download')->willReturnCallback(function ($url) use (&$downloads, $zipPath, $root) {
            $downloads[] = $url;
            $copy = tempnam($root, 'download-');
            copy($zipPath, $copy);
            return $copy;
        });
        $manager->setArchiveDownloader($downloader);

        $entry = [
            'download' => 'https://x/harbor.zip',
            'sha256' => hash_file('sha256', $zipPath),
            'requires' => [['plugin' => 'Foundation']],
            'replaces' => ['ShadcnTheme'],
        ];
        $this->post(['name' => 'ShadcnTheme']);
        $this->controller($manager, ['Harbor' => $entry])->runMigrate();
        $this->assertSame($before, $snapshot());
        $this->assertCount(1, $this->bodies);
        foreach (['Resolve dependencies', 'Enable Foundation', 'Install Harbor', 'Cancel'] as $text) {
            $this->assertStringContainsString($text, $this->bodies[0]);
        }
        $digest = $this->migrationDigestFrom($this->bodies[0]);

        // Cancel navigates to the Installed tab.
        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => 'GET'], []);
        $this->controller($manager, ['Harbor' => $entry])->show();
        $this->assertSame($before, $snapshot());

        $blocked = array_replace($entry, ['requires' => [['plugin' => 'Unavailable']]]);
        $this->post(['name' => 'ShadcnTheme', 'action' => 'migrate', 'plan_digest' => $digest]);
        $this->controller($manager, ['Harbor' => $blocked])->resolve();
        $this->assertSame(['failure' => 'The plan changed since you confirmed it. Review it again.'], $this->flashes);
        $blockedBody = $this->bodies[array_key_last($this->bodies)];
        $this->assertStringContainsString('&quot;Harbor&quot; has requirements that cannot be installed automatically.', $blockedBody);
        $this->assertStringNotContainsString('name="plan_digest"', $blockedBody);
        $this->assertSame($before, $snapshot());

        $cases = [
            [$entry + ['conflicts' => ['OtherTheme']], 'Harbor conflicts with OtherTheme. Disable them first.'],
            [array_replace($entry, ['replaces' => ['OtherTheme']]), 'Harbor conflicts with OtherTheme. Disable them first.'],
        ];
        foreach ($cases as [$catalogEntry, $message]) {
            $this->post(['name' => 'ShadcnTheme', 'action' => 'migrate', 'plan_digest' => $digest]);
            $this->controller($manager, ['Harbor' => $catalogEntry])->resolve();
            $this->assertSame(['failure' => $message], $this->flashes);
            $this->assertSame($before, $snapshot());
        }
        $this->assertSame([], $downloads);
    }

    public function testResolveMigrationRejectsGetAndMissingCsrf()
    {
        $manager = $this->migrationFixture('Harbor', []);
        $before = $manager->installedMap();
        foreach ([['GET', 'good'], ['POST', '']] as [$method, $token]) {
            $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => $method], [], [
                'name' => 'ShadcnTheme', 'action' => 'migrate', 'csrf_token' => $token,
            ]);
            try {
                $this->controller($manager)->resolve();
                $this->fail('Expected request to be rejected.');
            } catch (AccessForbiddenException $e) {
                $this->assertSame($before, $manager->installedMap());
            }
        }
    }

    /** @dataProvider missingOrInvalidCsrf */
    public function testResolveRejectsCsrfBeforeChoosingTheMigrationBranch(?string $token): void
    {
        $post = ['action' => 'migrate'];
        if ($token !== null) {
            $post['csrf_token'] = $token;
        }
        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => 'POST'], [], $post);
        $controller = $this->controller($this->manager());
        $controller->failIfRunMigrateCalled = true;

        try {
            $controller->resolve();
            $this->fail('Expected CSRF rejection.');
        } catch (AccessForbiddenException $e) {
            $this->assertFalse($controller->runMigrateCalled);
        }
    }

    public static function missingOrInvalidCsrf(): array
    {
        return [
            'missing token' => [null],
            'invalid token' => ['bad'],
        ];
    }

    public function testResolveMigrationChecksAValidCsrfTokenOnce()
    {
        $manager = $this->migrationFixture('Harbor', []);
        $digest = $manager->migrationCheck('ShadcnTheme', 'Harbor', [])['plan_digest'];
        $token = $this->getMockBuilder(\Kanboard\Core\Security\Token::class)
            ->setConstructorArgs([$this->container])->onlyMethods(['validateCSRFToken'])->getMock();
        $token->expects($this->once())->method('validateCSRFToken')->with('good')->willReturn(true);
        $this->container['token'] = $token;
        $this->post(['name' => 'ShadcnTheme', 'action' => 'migrate', 'plan_digest' => $digest]);

        $this->controller($manager)->resolve();

        $this->assertSame(
            ['success' => 'Migrated ShadcnTheme to Harbor. ShadcnTheme stays installed but disabled.'],
            $this->flashes
        );
    }

    public function testRunMigrateShowsUnderlyingMoveErrorAfterRollback()
    {
        $manager = $this->migrationFixture('Harbor', ['requires' => [['plugin' => 'Foundation']]]);
        $root = $this->migrationFixtureRoot;
        mkdir($root . '/disabled/Foundation');
        file_put_contents($root . '/disabled/Foundation/Plugin.php', '<?php');
        // A non-plugin file prevents the old folder being moved.
        file_put_contents($root . '/disabled/ShadcnTheme', 'keep');
        $before = $manager->installedMap();

        $digest = $this->confirmMigration($manager);
        $this->post(['name' => 'ShadcnTheme', 'action' => 'migrate', 'plan_digest' => $digest]);
        $this->controller($manager)->resolve();

        $this->assertSame(['failure' => "Couldn't migrate ShadcnTheme to Harbor, so nothing changed. " .
            t('A copy of "%s" already exists at the destination.', 'ShadcnTheme')], $this->flashes);
        $this->assertSame($before, $manager->installedMap());
        $this->assertSame('keep', file_get_contents($root . '/disabled/ShadcnTheme'));
    }

    public function testRunMigrateReportsIncompleteRollbackWhenRemovalFails(): void
    {
        $manager = new class ($this->container) extends PluginManager {
            public bool $removalAttempted = false;

            public function enable(string $name): void
            {
                if ($name === 'Harbor') {
                    throw new ModMenuException('enable Harbor');
                }
                parent::enable($name);
            }

            protected function removeTree(string $path): bool
            {
                if (basename($path) !== 'Foundation') {
                    return parent::removeTree($path);
                }
                $this->removalAttempted = true;
                return false;
            }

            protected function quarantinePluginCopy(string $path): bool
            {
                return false;
            }
        };
        $this->migrationFixture('Harbor', ['requires' => [['plugin' => 'Foundation']]], $manager);
        $root = $this->migrationFixtureRoot;
        $this->container['modMenuPrivateStateDir'] = $root . '/state';
        $zipPath = $root . '/foundation.zip';
        $zip = new ZipArchive();
        $zip->open($zipPath, ZipArchive::CREATE);
        $zip->addFromString('Foundation/Plugin.php', "<?php\n" . 'namespace Kanboard\Plugin\Foundation;');
        $zip->close();
        $downloader = $this->createMock(ArchiveDownloader::class);
        $downloader->method('download')->willReturn($zipPath);
        $manager->setArchiveDownloader($downloader);
        $activeBefore = scandir($root . '/active');

        $catalog = ['Foundation' => ['download' => 'https://x/foundation.zip', 'sha256' => hash_file('sha256', $zipPath)]];
        $digest = $this->confirmMigration($manager, $catalog);
        $this->post(['name' => 'ShadcnTheme', 'action' => 'migrate', 'plan_digest' => $digest]);
        $this->controller($manager, $catalog)->resolve();

        $this->assertTrue($manager->removalAttempted);
        $pending = OperationJournal::pending($this->recoveryJournalDir());
        $this->assertCount(1, $pending);
        [$id] = $pending;
        $this->assertSame(
            "Couldn't fully roll back the migration from ShadcnTheme to Harbor. enable Harbor Could not remove &quot;Foundation&quot;. Its folder may be a bind mount or read-only."
            . " Open ModMenu's Installed page to retry the repair (journal $id).",
            $this->flashes['failure']
        );
        $this->assertEqualsCanonicalizing(
            [...$activeBefore, OperationJournal::KEY_FILE, OperationJournal::STATE_DIR],
            scandir($root . '/active')
        );
        $this->assertSame('disabled', $manager->installedMap()['Foundation']['status']);
        $this->assertDirectoryExists($root . '/disabled/Harbor');
    }

    // ── Installed tab: requirement states ─────────────────────────────────

    private function journalKeyFile(): string
    {
        return $this->migrationFixtureRoot . '/active/' . OperationJournal::KEY_FILE;
    }

    private function recoveryJournalDir(): string
    {
        return OperationJournal::journalDir($this->journalKeyFile());
    }

    private function interruptedChangeFixture(?PluginManager $manager = null): PluginManager
    {
        $manager = $this->migrationFixture(manager: $manager);
        $root = $this->migrationFixtureRoot;
        mkdir($root . '/disabled');
        rename($root . '/active/ShadcnTheme', $root . '/disabled/ShadcnTheme');
        OperationJournal::begin($this->recoveryJournalDir(), ['ShadcnTheme'], $this->journalKeyFile())
            ->record(['op' => 'move', 'name' => 'ShadcnTheme', 'from' => 'disabled', 'to' => 'active', 'aside' => '0123456789abcdef']);
        return $manager;
    }

    public function testShowRollsBackAndFlashes(): void
    {
        $manager = $this->interruptedChangeFixture();
        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => 'GET']);
        $controller = $this->controller($manager);
        $controller->afterCatalogResult = fn () => $this->fail('Installed fetched the catalog during recovery.');

        $controller->show();

        $this->assertSame('active', $manager->installedMap()['ShadcnTheme']['status']);
        $this->assertSame([], OperationJournal::pending($this->recoveryJournalDir()));
        $this->assertSame(['success' => 'An interrupted ModMenu change was rolled back: ShadcnTheme.'], $this->flashes);
        // This request booted with the plugin set recovery just changed (a moved theme leaves its layout missing),
        // so it redirects and the next request renders the page and the flash.
        $this->assertSame([], $this->bodies);
        $this->assertCount(1, $this->redirects);
        $this->assertStringContainsString('action=show', $this->redirects[0]);
        $this->assertMatchesRegularExpression('/[?&]recovered=1(?:&|$)/', $this->redirects[0]);
    }

    public function testSecondRecoveryOnRedirectedRequestRedirectsAgain(): void
    {
        $manager = $this->interruptedChangeFixture();
        $damaged = $this->recoveryJournalDir() . '/0123456789abcdef';
        file_put_contents($damaged . '.php', "<?php exit; ?>\n{");
        chmod($damaged . '.php', 0600);
        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => 'GET'], ['recovered' => '1']);

        $this->controller($manager)->show();

        $this->assertCount(1, $this->redirects);
        $this->assertSame([], $this->bodies);
        $this->assertMatchesRegularExpression('/[?&]recovered=2(?:&|$)/', $this->redirects[0]);
        $this->assertSame('active', $manager->installedMap()['ShadcnTheme']['status']);
        $this->assertStringContainsString('An interrupted ModMenu change was rolled back: ShadcnTheme.', $this->flashes['success'] ?? '');
        $this->assertFileExists($damaged . '.invalid.php');
    }

    public function testRecoveryRedirectStopsAtThreeHops(): void
    {
        $manager = $this->interruptedChangeFixture();
        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => 'GET'], ['recovered' => '3']);
        $this->container['flash'] = new FlashMessage($this->container);

        $this->controller($manager)->show();

        $this->assertSame([], $this->redirects);
        $this->assertCount(1, $this->bodies);
        $this->assertSame('active', $manager->installedMap()['ShadcnTheme']['status']);
        $this->assertStringContainsString('An interrupted ModMenu change was rolled back: ShadcnTheme.', $this->bodies[0]);
        $this->assertStringContainsString('ModMenu changed plugins again while repairing. Reload this page.', $this->bodies[0]);
    }

    /** @dataProvider mixedRecoveryCases */
    #[\PHPUnit\Framework\Attributes\DataProvider('mixedRecoveryCases')]
    public function testGetRedirectsWhenRecoveryChangesPluginsAndAnotherJournalCannotRecover(string $action, string $other): void
    {
        $manager = $this->interruptedChangeFixture();
        $dir = $this->recoveryJournalDir();
        $root = $this->migrationFixtureRoot;
        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => 'GET']);
        $this->container['modMenuDirectoryDownloader'] = new ArchiveDownloader(
            static fn () => ['140.82.112.3'],
            static function ($url, $address, $header, $write) {
                $write(null, '[]');
                return [200, null];
            }
        );
        $controller = $this->controller($manager);
        if ($other === 'damaged') {
            $id = '0123456789abcdef';
            $path = $dir . '/' . $id . '.php';
            file_put_contents($path, "<?php exit; ?>\n{");
            chmod($path, 0600);

            $controller->$action();

            $this->assertFileExists($dir . '/' . $id . '.invalid.php');
            $this->assertStringContainsString('A damaged ModMenu journal was set aside: ' . $id, $this->flashes['success'] ?? '');
            $this->assertSame([], OperationJournal::pending($dir));
        } else {
            $before = OperationJournal::pending($dir);
            $holder = (new PluginManager($this->container))->setDirectories($root . '/active', $root . '/disabled');
            $live = $holder->withPluginLocks(['Foundation'], function () use ($dir, $before, $controller, $action): array {
                OperationJournal::begin($dir, ['Foundation'], $this->journalKeyFile());
                $live = array_values(array_diff(OperationJournal::pending($dir), $before));
                $controller->$action();
                return $live;
            });

            $this->assertSame($live, OperationJournal::pending($dir));
        }

        $this->assertSame('active', $manager->installedMap()['ShadcnTheme']['status']);
        $this->assertStringContainsString('An interrupted ModMenu change was rolled back: ShadcnTheme.', implode(' ', $this->flashes));
        $this->assertSame([], $this->bodies);
        $this->assertCount(1, $this->redirects);
        $this->assertStringContainsString('action=' . $action, $this->redirects[0]);
        $this->assertMatchesRegularExpression('/[?&]recovered=1(?:&|$)/', $this->redirects[0]);
    }

    public static function mixedRecoveryCases(): iterable
    {
        foreach (['show', 'directory'] as $action) {
            foreach (['damaged', 'busy'] as $other) {
                yield "$action with a $other journal" => [$action, $other];
            }
        }
    }

    public function testShowWithOnlyADamagedJournalRendersWithoutRedirect(): void
    {
        $manager = $this->interruptedChangeFixture();
        $dir = $this->recoveryJournalDir();
        [$id] = OperationJournal::pending($dir);
        file_put_contents($dir . '/' . $id . '.php', "<?php exit; ?>\n{");
        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => 'GET']);

        $this->controller($manager)->show();

        $this->assertSame([], $this->redirects);
        $this->assertCount(1, $this->bodies);
        $this->assertSame('disabled', $manager->installedMap()['ShadcnTheme']['status']);
        $this->assertContains('A damaged ModMenu journal was set aside: ' . $id, $this->flashes);
        $this->assertFileExists($dir . '/' . $id . '.invalid.php');
    }

    public function testShowRendersWithoutRedirectWhenRecoveryFails(): void
    {
        $manager = $this->interruptedChangeFixture();
        file_put_contents($this->migrationFixtureRoot . '/active/ShadcnTheme', 'keep');
        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => 'GET']);

        $this->controller($manager)->show();

        $this->assertSame([], $this->redirects);
        $this->assertCount(1, $this->bodies);
    }

    public function testShowWithNothingPendingRendersWithoutRedirect(): void
    {
        $manager = $this->interruptedChangeFixture();
        $dir = $this->recoveryJournalDir();
        foreach (OperationJournal::pending($dir) as $id) {
            unlink($dir . '/' . $id . '.php');
        }
        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => 'GET']);

        $this->controller($manager)->show();

        $this->assertSame([], $this->redirects);
        $this->assertCount(1, $this->bodies);
    }

    /** @dataProvider recoveryFlashCases */
    public function testShowPreservesPendingFlashes(string $state, string $previousFailure, bool $expectFailure): void
    {
        $manager = $this->interruptedChangeFixture();
        $dir = $this->recoveryJournalDir();
        [$id] = OperationJournal::pending($dir);
        $notice = match ($state) {
            'damaged' => 'A damaged ModMenu journal was set aside: ' . $id,
            'blocked' => "ModMenu couldn't finish rolling back an interrupted change to ShadcnTheme (journal $id): Could not restore \"ShadcnTheme\": plugins/ShadcnTheme is in the way. Move it out of the way, then retry. Fix that, then open ModMenu's Installed page to retry.",
            default => 'An interrupted ModMenu change was rolled back: ShadcnTheme.',
        };
        if ($state === 'damaged') {
            file_put_contents($dir . '/' . $id . '.php', "<?php exit; ?>\n{");
        } elseif ($state === 'blocked') {
            file_put_contents($this->migrationFixtureRoot . '/active/ShadcnTheme', 'keep');
        }
        $flash = new FlashMessage($this->container);
        $this->container['flash'] = $flash;
        $flash->success('Previous change succeeded.');
        if ($previousFailure !== '') {
            $flash->failure($previousFailure);
        }
        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => 'GET']);

        $this->controller($manager)->show();
        if ($this->redirects !== []) {
            // A recovery that finished redirects; the flash renders on the next request.
            $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => 'GET'], ['recovered' => '1']);
            $this->controller($manager)->show();
        }

        $class = $expectFailure ? 'alert-error' : 'alert-success';
        $this->assertSame(1, preg_match('/<div class="alert ' . $class . '[^"]*">([^<]+)<\/div>/', $this->bodies[0], $alert));
        $message = html_entity_decode($alert[1], ENT_QUOTES);
        $this->assertStringContainsString('Previous change succeeded.', $message);
        $this->assertStringContainsString($notice, $message);
        if ($previousFailure !== '') {
            $this->assertStringContainsString($previousFailure, $message);
        }
    }

    public static function recoveryFlashCases(): iterable
    {
        yield 'rollback and pending success' => ['rolled back', '', false];
        yield 'rollback and both pending flashes' => ['rolled back', 'Previous change failed.', true];
        yield 'damaged journal and pending success' => ['damaged', '', false];
        yield 'failed rollback and both pending flashes' => ['blocked', 'Previous change failed.', true];
    }

    public function testDirectoryRecoversBeforeFetching(): void
    {
        $manager = $this->interruptedChangeFixture();
        $this->container['modMenuDirectoryDownloader'] = new ArchiveDownloader(
            static fn () => ['140.82.112.3'],
            function ($url, $address, $header, $write) use ($manager) {
                $this->assertSame('active', $manager->installedMap()['ShadcnTheme']['status']);
                $write(null, '[]');
                return [200, null];
            }
        );

        $this->controller($manager)->directory();

        $this->assertSame([], OperationJournal::pending($this->recoveryJournalDir()));
        $this->assertContains('An interrupted ModMenu change was rolled back: ShadcnTheme.', $this->flashes);
        $this->assertSame([], $this->bodies);
        $this->assertCount(1, $this->redirects);
        $this->assertStringContainsString('action=directory', $this->redirects[0]);
        $this->assertMatchesRegularExpression('/[?&]recovered=1(?:&|$)/', $this->redirects[0]);
    }

    public function testPostActionRecoversFirst(): void
    {
        $manager = $this->interruptedChangeFixture();
        $this->post(['name' => 'ShadcnTheme']);

        // Disable would fail if ShadcnTheme were still parked by the interrupted change.
        $this->controller($manager)->disable();

        $this->assertSame('disabled', $manager->installedMap()['ShadcnTheme']['status']);
        $this->assertSame([], OperationJournal::pending($this->recoveryJournalDir()));
        $this->assertStringContainsString('Plugin disabled.', $this->flashes['success']);
        $this->assertStringContainsString('An interrupted ModMenu change was rolled back: ShadcnTheme.', $this->flashes['success']);
    }

    public function testControllerRefusesChangeWhenJournalAppearsAfterRecovery(): void
    {
        $manager = new class ($this->container) extends PluginManager {
            public Closure $afterRecovery;

            public function recoverInterrupted(?array &$recovery = null): array
            {
                $messages = parent::recoverInterrupted($recovery);
                ($this->afterRecovery)($recovery);
                return $messages;
            }
        };
        $this->migrationFixture(manager: $manager);
        $root = $this->migrationFixtureRoot;
        $manager->afterRecovery = function (array $recovery) use ($root): void {
            $this->assertSame('complete', $recovery['status']);
            $writer = (new PluginManager($this->container))->setDirectories($root . '/active', $root . '/disabled');
            $writer->withPluginLocks(['ShadcnTheme'], function () use ($root, $writer): void {
                $journal = (new ReflectionMethod(PluginManager::class, 'beginJournal'))->invoke($writer, ['ShadcnTheme']);
                $journal->record(['op' => 'move', 'name' => 'ShadcnTheme', 'from' => 'disabled', 'to' => 'active', 'aside' => '0123456789abcdef']);
                mkdir($root . '/disabled');
                $this->assertTrue(rename($root . '/active/ShadcnTheme', $root . '/disabled/ShadcnTheme'));
            });
        };
        $this->post(['name' => 'ShadcnTheme']);

        $this->controller($manager)->enable();

        $this->assertSame(['failure' => "ShadcnTheme has an interrupted ModMenu change that must be repaired first. Open ModMenu's Installed page to retry the repair."], $this->flashes);
        $this->assertSame('disabled', $manager->installedMap()['ShadcnTheme']['status']);
        $this->assertDirectoryDoesNotExist($root . '/active/ShadcnTheme');
        $this->assertCount(1, OperationJournal::pending($this->recoveryJournalDir()));
    }

    public function testFailedRecoveryBlocksInstallUntilTheNextPostCanRecover(): void
    {
        $manager = $this->getMockBuilder(PluginManager::class)->setConstructorArgs([$this->container])
            ->onlyMethods(['renameDir', 'installFromUrl'])->getMock();
        $this->interruptedChangeFixture($manager);
        $dir = $this->recoveryJournalDir();
        $before = OperationJournal::pending($dir);
        $canRecover = false;
        $manager->method('renameDir')->willReturnCallback(
            static function (string $from, string $to) use (&$canRecover): bool {
                return $canRecover && rename($from, $to);
            }
        );
        $url = 'https://x/shadcn.zip';
        $manager->expects($this->once())->method('installFromUrl')->with($url, 'ShadcnTheme')
            ->willReturnCallback(function () use ($manager, $dir): string {
                $this->assertSame([], OperationJournal::pending($dir));
                $this->assertSame('active', $manager->installedMap()['ShadcnTheme']['status']);
                return 'ShadcnTheme';
            });

        $catalog = ['ShadcnTheme' => ['download' => $url, 'sha256' => str_repeat('a', 64)]];
        $this->post(['name' => 'ShadcnTheme']);
        $this->controller($manager, $catalog)->install();

        $this->assertSame($before, OperationJournal::pending($dir));
        $this->assertSame('disabled', $manager->installedMap()['ShadcnTheme']['status']);
        [$id] = $before;
        $detail = 'Could not move "ShadcnTheme". Its folder may be a bind mount or read-only.';
        $notice = "ModMenu couldn't finish rolling back an interrupted change to ShadcnTheme (journal $id): $detail Fix that, then open ModMenu's Installed page to retry.";
        $this->assertSame(htmlspecialchars($notice), $this->flashes['failure']);

        $canRecover = true;
        $this->controller($manager, $catalog)->install();

        $this->assertStringContainsString('Plugin installed.', $this->flashes['success']);
        $this->assertStringContainsString('An interrupted ModMenu change was rolled back: ShadcnTheme.', $this->flashes['success']);
    }

    public function testBusyRecoveryBlocksPostIncludingUpload(): void
    {
        $manager = $this->getMockBuilder(PluginManager::class)->setConstructorArgs([$this->container])
            ->onlyMethods(['installFromFile'])->getMock();
        $this->interruptedChangeFixture($manager);
        $manager->expects($this->never())->method('installFromFile');
        $dir = $this->recoveryJournalDir();
        $before = OperationJournal::pending($dir);
        $upload = $this->getMockBuilder(UploadController::class)->setConstructorArgs([$this->container])
            ->onlyMethods(['manager'])->getMock();
        $upload->method('manager')->willReturn($manager);
        $lockPath = OperationJournal::stateDir($this->journalKeyFile()) . '/recover.lock';
        $lock = fopen($lockPath, 'x');
        chmod($lockPath, 0600);
        $files = $_FILES;
        $_FILES = ['plugin' => ['name' => 'Alpha.zip', 'error' => UPLOAD_ERR_OK, 'tmp_name' => 'unused']];
        try {
            $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB));
            $this->post(['name' => 'ShadcnTheme', 'confirmed' => '1']);
            $this->controller($manager)->uninstall();
            $message = 'ModMenu is still repairing an interrupted change (ShadcnTheme). Try again in a moment.';
            $this->assertSame(['failure' => $message], $this->flashes);
            $this->assertSame('disabled', $manager->installedMap()['ShadcnTheme']['status']);

            $this->flashes = [];
            $upload->upload();
            $this->assertSame(['failure' => $message], $this->flashes);
            $this->assertSame($before, OperationJournal::pending($dir));
        } finally {
            $_FILES = $files;
            fclose($lock);
        }
    }

    /** @dataProvider cleanupWarningOutcomes */
    #[\PHPUnit\Framework\Attributes\DataProvider('cleanupWarningOutcomes')]
    public function testShowRendersCleanupWarningsAsFailures(string $outcome): void
    {
        [$manager, , $notice] = $outcome === 'cleanup_pending' ? $this->cleanupPendingFixture() : $this->cleanupFailedFixture();
        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => 'GET']);
        $this->container['flash'] = new FlashMessage($this->container);

        $this->controller($manager)->show();

        $this->assertSame([], $this->redirects);
        $this->assertCount(1, $this->bodies);
        $this->assertMatchesRegularExpression('/<div class="alert alert-error[^"]*">[^<]*' . preg_quote($notice, '/') . '[^<]*<\/div>/', $this->bodies[0]);
    }

    public function testCleanupPendingDoesNotBlockUnrelatedChanges(): void
    {
        [$manager, $journal, $notice] = $this->cleanupPendingFixture();
        $this->post(['name' => 'Harbor']);

        $this->controller($manager)->enable();

        $this->assertSame('active', $manager->installedMap()['Harbor']['status']);
        $this->assertSame(['failure' => 'Plugin enabled. ' . $notice], $this->flashes);
        $this->assertFileExists($this->recoveryJournalDir() . '/' . $journal->id . '.php');

        $archive = $this->migrationFixtureRoot . '/theme.zip';
        $zip = new ZipArchive();
        $zip->open($archive, ZipArchive::CREATE);
        $zip->addFromString('ShadcnTheme/Plugin.php', '<?php');
        $zip->addFromString('ShadcnTheme/plugin.json', '{"version":"3.0.0"}');
        $zip->close();
        $downloader = $this->createMock(ArchiveDownloader::class);
        $downloader->method('download')->willReturn($archive);
        $manager->setArchiveDownloader($downloader);
        $catalog = ['ShadcnTheme' => ['download' => 'https://x/theme.zip', 'sha256' => hash_file('sha256', $archive)]];
        $this->flashes = [];
        $this->post(['name' => 'ShadcnTheme']);

        $this->controller($manager, $catalog)->update();

        $this->assertSame("ShadcnTheme has an interrupted ModMenu change that must be repaired first. Open ModMenu's Installed page to retry the repair. " . $notice, $this->flashes['failure']);
        $this->assertSame('2.0.0', $manager->installedMap()['ShadcnTheme']['version']);
    }

    public function testRollbackBlockedBlocksAllChanges(): void
    {
        [$manager, $notice] = $this->rollbackBlockedFixture();
        $this->post(['name' => 'Harbor']);

        $this->controller($manager)->enable();

        $this->assertSame('disabled', $manager->installedMap()['Harbor']['status']);
        $this->assertSame(['failure' => $notice], $this->flashes);
    }

    /** @dataProvider uploadRecoveryOutcomes */
    #[\PHPUnit\Framework\Attributes\DataProvider('uploadRecoveryOutcomes')]
    public function testUploadHonorsRecoveryOutcome(string $outcome): void
    {
        $recoveryMethod = $outcome === 'cleanup_failed' ? 'recoverInterrupted' : 'activeSwap';
        $manager = $this->getMockBuilder(PluginManager::class)->setConstructorArgs([$this->container])
            ->onlyMethods(['installFromFile', $recoveryMethod])->getMock();
        $blocked = $outcome === 'rollback_blocked';
        $notice = match ($outcome) {
            'rollback_blocked' => $this->rollbackBlockedFixture($manager)[1],
            'cleanup_pending' => $this->cleanupPendingFixture($manager)[2],
            'cleanup_failed' => $this->cleanupFailedFixture($manager)[2],
        };
        $manager->expects($blocked ? $this->never() : $this->once())->method('installFromFile')->with('unused')->willReturn('Alpha');
        $controller = $this->getMockBuilder(UploadController::class)->setConstructorArgs([$this->container])
            ->onlyMethods(['manager'])->getMock();
        $controller->method('manager')->willReturn($manager);
        $this->container['modMenuDirectoryDownloader'] = new ArchiveDownloader(
            static fn () => ['140.82.112.3'],
            static function ($url, $address, $header, $write) {
                $write(null, '[]');
                return [200, null];
            }
        );
        $files = $_FILES;
        $_FILES = ['plugin' => ['name' => 'Alpha.zip', 'error' => UPLOAD_ERR_OK, 'tmp_name' => 'unused']];
        try {
            $this->post([]);
            $controller->upload();
        } finally {
            $_FILES = $files;
        }

        $this->assertSame(['failure' => $blocked ? $notice : 'Plugin &quot;Alpha&quot; installed. ' . $notice], $this->flashes);
    }

    public static function uploadRecoveryOutcomes(): iterable
    {
        yield 'rollback blocked' => ['rollback_blocked'];
        yield from self::cleanupWarningOutcomes();
    }

    public static function cleanupWarningOutcomes(): iterable
    {
        yield 'cleanup pending' => ['cleanup_pending'];
        yield 'cleanup failed' => ['cleanup_failed'];
    }

    private function cleanupPendingFixture(?PluginManager $manager = null): array
    {
        $manager ??= $this->getMockBuilder(PluginManager::class)->setConstructorArgs([$this->container])
            ->onlyMethods(['activeSwap'])->getMock();
        $this->migrationFixture(harbor: ['version' => '1.0.0'], manager: $manager);
        $active = $this->migrationFixtureRoot . '/active';
        $previous = $active . '/.modmenu-previous-ShadcnTheme';
        file_put_contents($active . '/ShadcnTheme/plugin.json', '{"version":"2.0.0"}');
        mkdir($previous);
        $swap = $this->getMockBuilder(PluginSwap::class)->setConstructorArgs([$active])
            ->onlyMethods(['discard'])->getMock();
        $swap->method('discard')->with($previous)->willReturn(false);
        $manager->method('activeSwap')->willReturn($swap);
        $journal = OperationJournal::begin($this->recoveryJournalDir(), ['ShadcnTheme'], $this->journalKeyFile());
        $journal->record([
            'op' => 'finalize',
            'name' => 'ShadcnTheme',
            'copy' => PluginSwap::fingerprint($active . '/ShadcnTheme'),
        ]);
        $journal->record(['op' => 'commit']);
        $notice = "An interrupted ModMenu change to ShadcnTheme finished, but ModMenu couldn't remove an old copy (journal {$journal->id}): Could not discard .modmenu-previous-ShadcnTheme. Other plugins can still be changed. ModMenu retries the cleanup on each visit.";
        return [$manager, $journal, htmlspecialchars($notice)];
    }

    private function rollbackBlockedFixture(?PluginManager $manager = null): array
    {
        $manager = $this->interruptedChangeFixture($manager);
        $root = $this->migrationFixtureRoot;
        file_put_contents($root . '/active/ShadcnTheme', 'keep');
        mkdir($root . '/disabled/Harbor');
        file_put_contents($root . '/disabled/Harbor/Plugin.php', '<?php');
        [$id] = OperationJournal::pending($this->recoveryJournalDir());
        $notice = "ModMenu couldn't finish rolling back an interrupted change to ShadcnTheme (journal $id): Could not restore \"ShadcnTheme\": plugins/ShadcnTheme is in the way. Move it out of the way, then retry. Fix that, then open ModMenu's Installed page to retry.";
        return [$manager, htmlspecialchars($notice)];
    }

    private function cleanupFailedFixture(?PluginManager $manager = null): array
    {
        $manager ??= $this->getMockBuilder(PluginManager::class)->setConstructorArgs([$this->container])
            ->onlyMethods(['recoverInterrupted'])->getMock();
        $this->migrationFixture(harbor: ['version' => '1.0.0'], manager: $manager);
        $path = $this->migrationFixtureRoot . '/disabled/Harbor';
        $notice = t("ModMenu couldn't fully remove a leftover copy of %s. It is hidden and safe to delete: %s", 'Harbor', $path);
        $manager->expects($this->once())->method('recoverInterrupted')->willReturnCallback(static function (?array &$recovery) use ($notice): array {
            $recovery = ['status' => 'complete', 'journals' => [], 'folders' => [], 'changed' => false, 'cleanup_failed' => [$notice]];
            return [$notice];
        });
        return [$manager, null, $notice];
    }

    public function testUploadRecoversAfterCsrfAndBeforeInstalling(): void
    {
        $manager = $this->getMockBuilder(PluginManager::class)->setConstructorArgs([$this->container])
            ->onlyMethods(['installFromFile'])->getMock();
        $this->interruptedChangeFixture($manager);
        $dir = $this->recoveryJournalDir();
        $controller = $this->getMockBuilder(UploadController::class)->setConstructorArgs([$this->container])
            ->onlyMethods(['manager'])->getMock();
        $controller->method('manager')->willReturn($manager);
        $manager->expects($this->once())->method('installFromFile')->willReturnCallback(function () use ($manager, $dir) {
            $this->assertSame('active', $manager->installedMap()['ShadcnTheme']['status']);
            $this->assertSame([], OperationJournal::pending($dir));
            return 'Alpha';
        });

        $files = $_FILES;
        $_FILES = ['plugin' => ['name' => 'Alpha.zip', 'error' => UPLOAD_ERR_OK, 'tmp_name' => 'unused']];
        try {
            $this->post(['csrf_token' => 'bad']);
            try {
                $controller->upload();
                $this->fail('Expected an invalid CSRF token to block the upload.');
            } catch (AccessForbiddenException) {
                $this->assertCount(1, OperationJournal::pending($dir));
                $this->assertSame([], $this->flashes);
            }

            $this->post([]);
            $controller->upload();
        } finally {
            $_FILES = $files;
        }

        $this->assertSame([
            'success' => 'Plugin &quot;Alpha&quot; installed. An interrupted ModMenu change was rolled back: ShadcnTheme.',
        ], $this->flashes);
    }

    public function testInvalidCsrfDoesNotRecoverOnPost(): void
    {
        $manager = $this->interruptedChangeFixture();
        $this->post(['name' => 'ShadcnTheme', 'csrf_token' => 'bad']);

        try {
            $this->controller($manager)->disable();
            $this->fail('Expected an invalid CSRF token to block the request.');
        } catch (AccessForbiddenException) {
            $this->assertSame('disabled', $manager->installedMap()['ShadcnTheme']['status']);
            $this->assertCount(1, OperationJournal::pending($this->recoveryJournalDir()));
            $this->assertSame([], $this->flashes);
        }
    }

    public function testInstalledTabShowsAMetRequirementAsAGreenCheck()
    {
        $requires = [['plugin' => 'Dep', 'min_version' => '1.0.0']];
        $m = $this->manager();
        $m->method('listInstalled')->willReturn([[
            'name' => 'Needy', 'title' => 'Needy', 'version' => '1.0.0', 'author' => '', 'description' => '',
            'status' => 'active', 'requires' => $requires, 'recommends' => [],
        ]]);
        $map = ['Dep' => ['version' => '1.2.0', 'status' => 'active']];
        $m->expects($this->once())->method('installedMap')->willReturn($map);
        $m->expects($this->once())->method('requirementStates')->with($requires, [], $map)->willReturn([[
            'kind' => 'requires', 'plugin' => 'Dep', 'status' => 'satisfied', 'action' => 'none',
            'installed_version' => '1.2.0', 'min_version' => '1.0.0', 'reason' => '', 'download' => null,
        ]]);
        // Requires are classified once, by requirementStates; unmetDepsFor only supplies recommends.
        $m->expects($this->once())->method('unmetDepsFor')->with([], [], [], $map)->willReturn([]);
        $m->method('activeConflicts')->willReturn([]);

        $this->controller($m)->show();

        $this->assertCount(1, $this->bodies);
        $this->assertStringContainsString('modmenu-dep--met', $this->bodies[0]);
        $this->assertStringNotContainsString('modmenu-dep--required', $this->bodies[0]);
    }

    // ── Browse tab: default order and categories ──────────────────────────

    public function testBrowseRendersNewestUpdatedFirstWithCategoryCounts()
    {
        $listing = [
            ['name' => 'OldOne', 'title' => 'Old one', 'version' => '1.0.0', 'category' => 'Fun', 'last_updated' => '2026-01-02'],
            ['name' => 'NoDate', 'title' => 'No date', 'version' => '1.0.0'],
            ['name' => 'NewOne', 'title' => 'New one', 'version' => '1.0.0', 'category' => 'Fun', 'last_updated' => '2026-11-17'],
        ];
        $this->container['modMenuDirectoryDownloader'] = new ArchiveDownloader(
            static fn () => ['140.82.112.3'],
            static function ($url, $address, $header, $write) use ($listing) {
                $write(null, json_encode($listing));
                return [200, null];
            }
        );

        $m = $this->manager();
        $m->method('activeConflicts')->willReturn([]);
        $m->method('updatesAvailable')->willReturn([]);
        $this->controller($m)->directory();

        $this->assertCount(1, $this->bodies);
        $body = $this->bodies[0];
        $new = strpos($body, 'data-title="New one"');
        $old = strpos($body, 'data-title="Old one"');
        $none = strpos($body, 'data-title="No date"');
        $this->assertNotFalse($new);
        $this->assertTrue($new < $old && $old < $none, 'newest update first, undated last');
        $this->assertMatchesRegularExpression('#data-category="Fun" aria-pressed="false">\s*Fun <span class="modmenu-chip__n">2</span>#', $body);
        $this->assertMatchesRegularExpression('#data-category="Other" aria-pressed="false">\s*Other <span class="modmenu-chip__n">1</span>#', $body);
    }

    public function testBrowseRendersTheLatestHeroFromScreenshottedEntries()
    {
        $listing = [
            ['name' => 'Shot', 'title' => 'Shot', 'version' => '1.0.0', 'last_updated' => '2026-11-30', 'screenshots' => ['https://img.example.com/a.webp']],
            ['name' => 'Plain', 'title' => 'Plain', 'version' => '1.0.0', 'last_updated' => '2026-12-01'],
        ];
        $this->container['modMenuDirectoryDownloader'] = new ArchiveDownloader(
            static fn () => ['140.82.112.3'],
            static function ($url, $address, $header, $write) use ($listing) {
                $write(null, json_encode($listing));
                return [200, null];
            }
        );
        $m = $this->manager();
        $m->method('activeConflicts')->willReturn([]);
        $m->method('updatesAvailable')->willReturn([]);

        $this->controller($m)->directory();

        $this->assertSame(1, substr_count($this->bodies[0], 'class="modmenu-hero__slide"'));
        $this->assertStringContainsString('img.example.com', $this->bodies[0]);
        // One source configured: no Source filter.
        $this->assertStringNotContainsString('id="modmenu-source"', $this->bodies[0]);
    }

    // ── Installed tab: catalog facts fetched after the page loads ──────────

    public function testInstalledCatalogReportsUpdatesDatesAndSourcesOfInstalledPlugins()
    {
        $m = $this->manager();
        $m->method('listInstalled')->willReturn([
            ['name' => 'Alpha', 'status' => 'active'],
            ['name' => 'Beta', 'status' => 'disabled'],
            ['name' => 'Local', 'status' => 'active'],
        ]);
        $catalog = [
            'Alpha' => ['name' => 'Alpha', 'version' => '1.1.0', 'last_updated' => '2026-11-30', 'source_url' => 'https://raw.githubusercontent.com/acme/dir/main/plugins.json'],
            'Beta' => ['name' => 'Beta', 'version' => '2.0.0', 'last_updated' => '2026-10-01', 'source_url' => 'https://plugins.example.com/plugins.json'],
            'Other' => ['name' => 'Other', 'version' => '1.0.0', 'last_updated' => '2026-12-01'],
        ];
        $m->expects($this->once())->method('updatesAvailable')->with($catalog)
            ->willReturn([['plugin' => 'Alpha', 'from' => '1.0.0', 'to' => '1.1.0', 'download' => 'https://x/a.zip']]);

        $this->controller($m, $catalog)->installedCatalog();

        $this->assertSame([[
            'plugins' => [
                'Alpha' => ['update' => '1.1.0', 'updated' => '2026-11-30', 'source' => 'acme/dir'],
                'Beta' => ['update' => null, 'updated' => '2026-10-01', 'source' => 'plugins.example.com'],
            ],
        ]], $this->json);
    }

    public function testInstalledCatalogForbiddenForNonAdmin()
    {
        $session = $this->getMockBuilder(\Kanboard\Core\User\UserSession::class)
            ->setConstructorArgs([$this->container])->onlyMethods(['isAdmin'])->getMock();
        $session->method('isAdmin')->willReturn(false);
        $this->container['userSession'] = $session;
        $m = $this->manager();
        $m->expects($this->never())->method('updatesAvailable');

        $this->expectException(AccessForbiddenException::class);
        $this->controller($m)->installedCatalog();
    }

    // ── Update all ─────────────────────────────────────────────────────────

    public function testUpdateAllFlashesCountAndFailures()
    {
        $m = $this->manager();
        $m->expects($this->once())->method('updateAll')->with(['A' => ['x']])
            ->willReturn(['updated' => ['Alpha', 'Beta'], 'failed' => ['Gamma' => 'checksum mismatch']]);
        $this->post([]);

        $this->controller($m, ['A' => ['x']])->updateAll();

        // Core shows only the success flash when both are set, so a partial run is one failure message.
        $this->assertArrayNotHasKey('success', $this->flashes);
        $this->assertStringContainsString('Updated 2: Alpha, Beta.', $this->flashes['failure']);
        $this->assertStringContainsString('Gamma (checksum mismatch)', $this->flashes['failure']);
        $this->assertStringContainsString('directory', end($this->redirects));
    }

    public function testUpdateAllWithNothingToDoSaysSo()
    {
        $m = $this->manager();
        $m->method('updateAll')->willReturn(['updated' => [], 'failed' => []]);
        $this->post([]);

        $this->controller($m)->updateAll();

        $this->assertSame('Everything is up to date.', $this->flashes['success']);
    }

    public function testUpdateAllRequiresCsrf()
    {
        $m = $this->manager();
        $m->expects($this->never())->method('updateAll');
        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => 'POST'], [], ['csrf_token' => 'bad']);

        $this->expectException(AccessForbiddenException::class);
        $this->controller($m)->updateAll();
    }

    public function testUpdateAllForbiddenForNonAdmin()
    {
        $id = $this->container['userModel']->create(['username' => 'bob', 'role' => 'app-user']);
        session_set('user', $this->container['userModel']->getById($id));
        $session = $this->getMockBuilder(\Kanboard\Core\User\UserSession::class)
            ->setConstructorArgs([$this->container])->onlyMethods(['isAdmin'])->getMock();
        $session->method('isAdmin')->willReturn(false);
        $this->container['userSession'] = $session;
        $this->post([]);

        $this->expectException(AccessForbiddenException::class);
        $this->controller($this->manager())->updateAll();
    }

    public function testUpdateAllThatUpdatedModMenuGoesBackToInstalled()
    {
        $m = $this->manager();
        $m->method('updateAll')->willReturn(['updated' => ['Alpha', 'ModMenu'], 'failed' => []]);
        $this->post([]);

        $this->controller($m)->updateAll();

        $this->assertStringContainsString('ModMenu updated to', $this->flashes['success']);
        $this->assertStringContainsString('Updated 2', $this->flashes['success']);
        $this->assertStringNotContainsString('directory', end($this->redirects));
    }

    // ── Apply selected (bulk install and update) ───────────────────────────

    public function testApplySelectedPassesTheTickedNamesAndFlashesWhatHappened()
    {
        $m = $this->manager();
        $m->expects($this->once())->method('applySelected')->with(['Alpha', 'Beta'], ['A' => ['x']], $this->anything())
            ->willReturn(['installed' => ['Beta'], 'updated' => ['Alpha'], 'skipped' => [], 'failed' => []]);
        $this->post(['names' => ['Alpha', 'Beta'], 'back' => 'browse']);

        $this->controller($m, ['A' => ['x']])->applySelected();

        $this->assertSame('Installed 1: Beta. Updated 1: Alpha.', $this->flashes['success']);
        $this->assertStringContainsString('directory', end($this->redirects));
    }

    public function testApplySelectedReportsSkippedAndFailedAsOneFailure()
    {
        $m = $this->manager();
        $m->method('applySelected')->willReturn([
            'installed' => ['Beta'], 'updated' => [],
            'skipped' => ['Child' => 'Needs Base. Tick it too, or install Child on its own.'],
            'failed' => ['Gamma' => 'checksum mismatch'],
        ]);
        $this->post(['names' => ['Beta', 'Child', 'Gamma'], 'back' => 'browse']);

        $this->controller($m)->applySelected();

        $this->assertArrayNotHasKey('success', $this->flashes);
        $this->assertStringContainsString('Installed 1: Beta.', $this->flashes['failure']);
        $this->assertStringContainsString('Skipped Child (Needs Base. Tick it too, or install Child on its own.)', $this->flashes['failure']);
        $this->assertStringContainsString('Could not change Gamma (checksum mismatch)', $this->flashes['failure']);
    }

    public function testApplySelectedWithNothingTickedChangesNothing()
    {
        foreach ([[], ['names' => 'Alpha'], ['names' => []], ['names' => [['nested']]]] as $values) {
            $m = $this->manager();
            $m->expects($this->never())->method('applySelected');
            $this->flashes = [];
            $this->post($values + ['back' => 'installed']);

            $this->controller($m)->applySelected();

            $this->assertSame('Select at least one plugin.', $this->flashes['failure']);
            $this->assertStringNotContainsString('directory', end($this->redirects));
        }
    }

    public function testApplySelectedGoesBackToInstalledWhenAskedOrWhenModMenuUpdated()
    {
        $m = $this->manager();
        $m->method('applySelected')->willReturn(['installed' => [], 'updated' => ['Alpha', 'ModMenu'], 'skipped' => [], 'failed' => []]);
        $this->post(['names' => ['Alpha', 'ModMenu'], 'back' => 'browse']);

        $this->controller($m)->applySelected();

        $this->assertStringContainsString('ModMenu updated to', $this->flashes['success']);
        $this->assertStringNotContainsString('directory', end($this->redirects));
    }

    public function testApplySelectedRefusesMoreThanAHundredNames()
    {
        $m = $this->manager();
        $m->expects($this->never())->method('applySelected');
        $this->post(['names' => array_map(fn ($i) => "P$i", range(1, 101)), 'back' => 'browse']);

        $this->controller($m)->applySelected();

        $this->assertSame('Select at most 100 plugins at a time.', $this->flashes['failure']);
    }

    public function testApplySelectedRequiresCsrf()
    {
        $m = $this->manager();
        $m->expects($this->never())->method('applySelected');
        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => 'POST'], [], ['csrf_token' => 'bad', 'names' => ['Alpha']]);

        $this->expectException(AccessForbiddenException::class);
        $this->controller($m)->applySelected();
    }

    public function testApplySelectedForbiddenForNonAdmin()
    {
        $session = $this->getMockBuilder(\Kanboard\Core\User\UserSession::class)
            ->setConstructorArgs([$this->container])->onlyMethods(['isAdmin'])->getMock();
        $session->method('isAdmin')->willReturn(false);
        $this->container['userSession'] = $session;
        $m = $this->manager();
        $m->expects($this->never())->method('applySelected');
        $this->post(['names' => ['Alpha']]);

        $this->expectException(AccessForbiddenException::class);
        $this->controller($m)->applySelected();
    }

    // ── Conflict prompt: enable ────────────────────────────────────────────

    public function testEnableWithActiveConflictShowsTheDependencyPlanAndDoesNotEnable()
    {
        $m = $this->manager();
        $m->method('activeConflicts')->willReturn(['ShadcnTheme']);
        $m->method('installedPluginsDeps')->willReturn([
            'BattleLobby' => ['requires' => [['plugin' => 'Foundation']]],
        ]);
        $m->method('forwardCheck')->willReturn([
            'satisfied' => false,
            'blocked' => false,
            'plan' => [['plugin' => 'Foundation', 'action' => 'enable']],
        ]);
        $m->method('planDigest')->willReturn(str_repeat('a', 64));
        $m->expects($this->never())->method('enable');
        $this->post(['name' => 'BattleLobby']);

        $this->controller($m)->enable();

        $this->assertCount(1, $this->bodies);
        $this->assertStringContainsString('BattleLobby conflicts with ShadcnTheme', $this->bodies[0]);
        $this->assertStringContainsString('Enable Foundation', $this->bodies[0]);
        $this->assertStringContainsString('name="plan_digest" value="' . str_repeat('a', 64) . '"', $this->bodies[0]);
        $this->assertStringContainsString('resolveConflict', $this->bodies[0]);
        $this->assertSame([], $this->redirects);
    }

    public function testEnableWithoutConflictAndWithoutPrivateStateUsesTheGuardedActivationPath()
    {
        $manager = $this->migrationFixture(null, ['version' => '1.0.0']);
        $stateDir = $this->migrationFixtureRoot . '/private';
        $this->container['modMenuPrivateStateDir'] = $stateDir;
        $this->post(['name' => 'Harbor']);

        $this->controller($manager)->enable();

        $this->assertSame('Plugin enabled.', $this->flashes['success']);
        $this->assertSame('active', array_column($manager->listInstalled(), 'status', 'name')['Harbor']);
        $this->assertFileDoesNotExist($stateDir . '/private-state.json');
    }

    public function testEnableWithoutConflictSucceedsWithAFreshPrivateBinding(): void
    {
        $manager = $this->migrationFixture(null, ['version' => '1.0.0']);
        $this->container['modMenuPrivateStateDir'] = $this->migrationFixtureRoot . '/private';
        $url = 'https://raw.githubusercontent.com/acme/dir/main/plugins.json';
        (new SourceRepository($this->container))->addPrivateSource($url, 'vault://1/token', ['harbor']);
        $sourceId = GithubUrl::source($url)['id'];
        $state = new PrivateState($this->container);
        $snapshot = $state->mutate(static function (array $doc) use ($sourceId): array {
            $doc['bindings']['harbor'] = $sourceId;
            $doc['generation']++;
            return $doc;
        });
        $this->post(['name' => 'Harbor']);
        $controller = $this->controller($manager);
        $controller->fakeResult = [
            'snapshot' => ['epoch' => $snapshot['epoch'], 'generation' => $snapshot['generation']],
        ];

        $controller->enable();

        $this->assertSame(['success' => 'Plugin enabled.'], $this->flashes);
        $this->assertSame('active', array_column($manager->listInstalled(), 'status', 'name')['Harbor']);
    }

    public function testEnableSuccessorPromptsToDisableActiveReplacedPlugin()
    {
        $m = $this->getMockBuilder(PluginManager::class)
            ->setConstructorArgs([$this->container])->onlyMethods(['listInstalled', 'enable'])->getMock();
        $m->method('listInstalled')->willReturn([
            ['name' => 'Harbor', 'status' => 'disabled', 'version' => '2.0.0', 'conflicts' => [], 'replaces' => ['ShadcnTheme'], 'deprecated' => null],
            ['name' => 'ShadcnTheme', 'status' => 'active', 'version' => '1.3.0', 'conflicts' => [], 'replaces' => [], 'deprecated' => null],
        ]);
        $m->expects($this->never())->method('enable');
        $this->post(['name' => 'Harbor']);

        $this->controller($m)->enable();

        $this->assertCount(1, $this->bodies);
        $this->assertStringContainsString('Harbor conflicts with ShadcnTheme', $this->bodies[0]);
        $this->assertStringContainsString('resolveConflict', $this->bodies[0]);
        $this->assertSame([], $this->redirects);
    }

    public function testCatalogListedEnableAcceptsTheDigestRenderedByItsConflictPrompt()
    {
        $manager = $this->migrationFixture('Harbor', [
            'version' => '2.0.0',
            'replaces' => ['ShadcnTheme'],
        ]);
        $catalog = ['Harbor' => [
            'name' => 'Harbor',
            'download' => 'https://example.com/harbor.zip',
            'sha256' => str_repeat('a', 64),
            'source_id' => str_repeat('b', 64),
            'replaces' => ['ShadcnTheme'],
        ]];
        $this->post(['name' => 'Harbor']);

        $this->controller($manager, $catalog)->enable();

        $this->assertCount(1, $this->bodies);
        $digest = $this->migrationDigestFrom($this->bodies[0]);
        $this->post([
            'name' => 'Harbor',
            'action' => 'enable',
            'decision' => 'confirm',
            'plan_digest' => $digest,
        ]);

        $this->controller($manager, $catalog)->resolveConflict();

        $this->assertSame(['success' => 'Disabled ShadcnTheme. Plugin enabled.'], $this->flashes);
        $installed = array_column($manager->listInstalled(), 'status', 'name');
        $this->assertSame('active', $installed['Harbor']);
        $this->assertSame('disabled', $installed['ShadcnTheme']);
    }

    public function testEnableConflictConfirmationUsesThePrivateSourcesSnapshot(): void
    {
        $manager = $this->migrationFixture('Harbor', [
            'version' => '2.0.0',
            'replaces' => ['ShadcnTheme'],
        ]);
        $stateDir = $this->migrationFixtureRoot . '/private';
        $this->container['modMenuPrivateStateDir'] = $stateDir;
        $snapshot = (new PrivateState($this->container))->reset();
        $catalog = ['Harbor' => [
            'name' => 'Harbor',
            'download' => 'https://example.com/harbor.zip',
        ]];
        $result = [
            'snapshot' => ['epoch' => $snapshot['epoch'], 'generation' => $snapshot['generation']],
        ];
        $this->post(['name' => 'Harbor']);
        $prompt = $this->controller($manager, $catalog);
        $prompt->fakeResult = $result;

        $prompt->enable();

        $digest = $this->migrationDigestFrom($this->bodies[0]);
        $this->post([
            'name' => 'Harbor',
            'action' => 'enable',
            'decision' => 'confirm',
            'plan_digest' => $digest,
        ]);
        $confirm = $this->controller($manager, $catalog);
        $confirm->fakeResult = $result;

        $confirm->resolveConflict();

        $this->assertSame(['success' => 'Disabled ShadcnTheme. Plugin enabled.'], $this->flashes);
        $installed = array_column($manager->listInstalled(), 'status', 'name');
        $this->assertSame('active', $installed['Harbor']);
        $this->assertSame('disabled', $installed['ShadcnTheme']);
    }

    public function testEnableConfirmationDisablesOnlyConflictsShownByThePrompt(): void
    {
        $manager = $this->migrationFixture('Harbor', [
            'version' => '2.0.0',
            'replaces' => ['ShadcnTheme'],
        ]);
        $root = $this->migrationFixtureRoot;
        mkdir($root . '/active/CatalogOnly');
        file_put_contents($root . '/active/CatalogOnly/Plugin.php', "<?php\nnamespace Kanboard\\Plugin\\CatalogOnly;\n");
        file_put_contents($root . '/active/CatalogOnly/plugin.json', '{"version":"1.0.0"}');
        $catalog = ['Harbor' => [
            'name' => 'Harbor',
            'download' => 'https://example.com/harbor.zip',
            'conflicts' => ['CatalogOnly'],
        ]];
        $this->post(['name' => 'Harbor']);

        $this->controller($manager, $catalog)->enable();

        $this->assertStringContainsString('Harbor conflicts with ShadcnTheme', $this->bodies[0]);
        $this->assertStringNotContainsString('CatalogOnly', $this->bodies[0]);
        $digest = $this->migrationDigestFrom($this->bodies[0]);
        $this->post([
            'name' => 'Harbor',
            'action' => 'enable',
            'decision' => 'confirm',
            'plan_digest' => $digest,
        ]);

        $this->controller($manager, $catalog)->resolveConflict();

        $this->assertSame(['success' => 'Disabled ShadcnTheme. Plugin enabled.'], $this->flashes);
        $installed = array_column($manager->listInstalled(), 'status', 'name');
        $this->assertSame('active', $installed['Harbor']);
        $this->assertSame('disabled', $installed['ShadcnTheme']);
        $this->assertSame('active', $installed['CatalogOnly']);
    }

    public function testResolveConflictConfirmDisablesThenEnables()
    {
        $m = $this->manager();
        $plan = [['plugin' => 'Foundation', 'action' => 'enable']];
        $m->method('installedPluginsDeps')->willReturn([
            'BattleLobby' => ['requires' => [['plugin' => 'Foundation']]],
        ]);
        $m->method('forwardCheck')->willReturn(['satisfied' => false, 'blocked' => false, 'plan' => $plan]);
        $m->method('planDigest')->willReturn(str_repeat('a', 64));
        $m->method('conflictWarning')->willReturn('');
        $m->expects($this->once())->method('resolveConflictsAndActivate')
            ->with('BattleLobby', 'enable', '', $plan, [], [], str_repeat('a', 64))->willReturn(['ShadcnTheme']);
        $this->post([
            'name' => 'BattleLobby',
            'action' => 'enable',
            'decision' => 'confirm',
            'plan_digest' => str_repeat('a', 64),
        ]);

        $this->controller($m)->resolveConflict();

        $this->assertStringContainsString('Disabled ShadcnTheme', $this->flashes['success']);
        $this->assertStringContainsString('Plugin and its dependencies enabled.', $this->flashes['success']);
    }

    public function testResolveConflictRefusesAMismatchedPlanDigestBeforeAnyMutation()
    {
        $manager = $this->migrationFixture();
        $root = $this->migrationFixtureRoot;
        foreach (['active/Rival', 'disabled/Foundation'] as $folder) {
            mkdir($root . '/' . $folder, 0755, true);
            file_put_contents($root . '/' . $folder . '/Plugin.php', '<?php');
            file_put_contents($root . '/' . $folder . '/plugin.json', '{"version":"1.0.0"}');
        }
        $catalog = [
            'Harbor' => [
                'name' => 'Harbor',
                'download' => 'https://x/harbor.zip',
                'conflicts' => ['Rival'],
                'requires' => [['plugin' => 'Foundation']],
            ],
        ];
        $downloader = $this->createMock(ArchiveDownloader::class);
        $downloader->expects($this->never())->method('download');
        $manager->setArchiveDownloader($downloader);
        $this->post([
            'name' => 'Harbor',
            'action' => 'install',
            'decision' => 'confirm',
            'plan_digest' => str_repeat('b', 64),
        ]);

        $this->controller($manager, $catalog)->resolveConflict();

        $this->assertSame(['failure' => 'The dependency plan changed; try again.'], $this->flashes);
        $installed = array_column($manager->listInstalled(), 'status', 'name');
        $this->assertSame('active', $installed['Rival']);
        $this->assertSame('disabled', $installed['Foundation']);
        $this->assertArrayNotHasKey('Harbor', $installed);
    }

    public function testInstallConflictConfirmationRefusesWhenTheCatalogConflictSetChanged(): void
    {
        $manager = $this->migrationFixture();
        $root = $this->migrationFixtureRoot;
        foreach (['Rival', 'Replacement'] as $name) {
            mkdir($root . '/active/' . $name);
            file_put_contents($root . '/active/' . $name . '/Plugin.php', "<?php\nnamespace Kanboard\\Plugin\\{$name};\n");
            file_put_contents($root . '/active/' . $name . '/plugin.json', '{"version":"1.0.0"}');
        }
        $firstCatalog = ['Harbor' => [
            'name' => 'Harbor',
            'download' => 'https://x/harbor.zip',
            'conflicts' => ['Rival'],
            'requires' => [],
        ]];
        $this->post(['name' => 'Harbor']);
        $this->controller($manager, $firstCatalog)->install();
        $digest = $this->migrationDigestFrom($this->bodies[0]);

        $downloader = $this->createMock(ArchiveDownloader::class);
        $downloader->method('download')->willThrowException(new ModMenuException('Download must not start.'));
        $manager->setArchiveDownloader($downloader);
        $changedCatalog = ['Harbor' => [
            'name' => 'Harbor',
            'download' => 'https://x/harbor.zip',
            'replaces' => ['Replacement'],
            'requires' => [],
        ]];
        $this->post([
            'name' => 'Harbor',
            'action' => 'install',
            'decision' => 'confirm',
            'plan_digest' => $digest,
        ]);

        $this->controller($manager, $changedCatalog)->resolveConflict();

        $this->assertSame(['failure' => 'The dependency plan changed; try again.'], $this->flashes);
        $installed = array_column($manager->listInstalled(), 'status', 'name');
        $this->assertSame('active', $installed['Rival']);
        $this->assertSame('active', $installed['Replacement']);
        $this->assertArrayNotHasKey('Harbor', $installed);
    }

    public function testResolveConflictCancelLeavesPluginInactive()
    {
        $m = $this->manager();
        $m->expects($this->never())->method('disableConflicts');
        $m->expects($this->never())->method('enable');
        $m->method('activeConflicts')->willReturn(['ShadcnTheme']);
        $this->post(['name' => 'BattleLobby', 'action' => 'enable', 'decision' => 'cancel']);

        $this->controller($m)->resolveConflict();

        $this->assertStringContainsString('BattleLobby stays inactive', $this->flashes['failure']);
        $this->assertStringContainsString('ShadcnTheme', $this->flashes['failure']);
    }

    public function testResolveConflictRequiresCsrf()
    {
        $m = $this->manager();
        $m->expects($this->never())->method('disableConflicts');
        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => 'POST'], [], ['name' => 'X', 'decision' => 'confirm', 'csrf_token' => 'bad']);

        $this->expectException(AccessForbiddenException::class);
        $this->controller($m)->resolveConflict();
    }

    // ── Conflict prompt: install ───────────────────────────────────────────

    public function testInstallChecksCatalogDeclaredConflicts()
    {
        $catalog = ['Harbor' => ['download' => 'https://x/h.zip', 'conflicts' => ['BattleLobby'], 'replaces' => ['ShadcnTheme']]];
        $m = $this->manager();
        $m->expects($this->once())->method('activeConflicts')->with('Harbor', ['BattleLobby'], ['ShadcnTheme'])->willReturn(['ShadcnTheme']);
        $m->method('forwardCheck')->willReturn(['satisfied' => true, 'blocked' => false, 'plan' => []]);
        $m->method('planDigest')->willReturn(str_repeat('a', 64));
        $m->expects($this->never())->method('installFromUrl');
        $this->post(['name' => 'Harbor', 'archive_url' => 'https://x/h.zip']);

        $this->controller($m, $catalog)->install();

        $this->assertStringContainsString('Harbor conflicts with ShadcnTheme', $this->bodies[0]);
    }

    // R3-01 / R4-01: the controller finds a catalog entry by key, and refuses a posted
    // name that is not the entry's own name (R17) before any conflict or dependency step.

    private const MISSPELLED = 'The directory lists this plugin as &quot;SECRET&quot;, not &quot;Secret&quot;. Nothing was installed.';

    /** @dataProvider misspelledActions */
    public function testMisspelledNameIsRefusedBeforeAnySideEffect(string $action, array $post)
    {
        $catalog = ['SECRET' => [
            'name' => 'SECRET', 'download' => 'https://x/s.zip', 'conflicts' => ['Rival'], 'replaces' => ['Old'],
            'private' => true, 'source_id' => str_repeat('a', 64), 'requires' => [['plugin' => 'Helper']],
        ]];
        $m = $this->manager();
        foreach (['activeConflicts', 'disableConflicts', 'resolveConflictsAndActivate', 'forwardCheck', 'resolveAndActivate', 'installFromUrl'] as $method) {
            $m->expects($this->never())->method($method);
        }
        $this->post(['name' => 'Secret'] + $post);

        $this->controller($m, $catalog)->$action();

        $this->assertSame(self::MISSPELLED, $this->flashes['failure'] ?? null);
        $this->assertSame([], $this->bodies, 'no conflict prompt or plan confirmation');
        $this->assertStringContainsString('directory', end($this->redirects));
    }

    public static function misspelledActions(): array
    {
        return [
            'install' => ['install', []],
            'conflict confirm' => ['resolveConflict', ['action' => 'install', 'decision' => 'confirm']],
            'conflict cancel' => ['resolveConflict', ['action' => 'install', 'decision' => 'cancel']],
            'resolve' => ['resolve', ['action' => 'install']],
            'update' => ['update', []],
        ];
    }

    public function testMisspelledNameLeavesConflictsAndDependenciesAlone()
    {
        $manager = $this->migrationFixture();
        $root = $this->migrationFixtureRoot;
        mkdir($root . '/active/Rival');
        file_put_contents($root . '/active/Rival/Plugin.php', "<?php\nnamespace Kanboard\\Plugin\\Rival;\n");
        file_put_contents($root . '/active/Rival/plugin.json', '{"version":"1.0.0"}');
        $downloader = $this->createMock(ArchiveDownloader::class);
        $downloader->expects($this->never())->method('download');
        $manager->setArchiveDownloader($downloader);
        $catalog = [
            'SECRET' => ['name' => 'SECRET', 'download' => 'https://x/s.zip', 'conflicts' => ['Rival'], 'requires' => [['plugin' => 'Helper']]],
            'Helper' => ['name' => 'Helper', 'download' => 'https://x/h.zip'],
        ];

        $this->post(['name' => 'Secret', 'action' => 'install', 'decision' => 'confirm']);
        $this->controller($manager, $catalog)->resolveConflict();
        $this->assertSame(self::MISSPELLED, $this->flashes['failure'] ?? null);

        $this->flashes = [];
        $this->post(['name' => 'Secret', 'action' => 'install']);
        $this->controller($manager, $catalog)->resolve();
        $this->assertSame(self::MISSPELLED, $this->flashes['failure'] ?? null);

        $this->assertSame(['Rival' => 'active', 'ShadcnTheme' => 'active'], array_column($manager->listInstalled(), 'status', 'name'));
        $this->assertDirectoryDoesNotExist($root . '/active/Helper');
    }

    public function testResolveConflictConfirmInstallPassesCatalogConflicts()
    {
        $catalog = ['Harbor' => ['download' => 'https://x/h.zip', 'conflicts' => ['BattleLobby'], 'replaces' => ['ShadcnTheme']]];
        $m = $this->manager();
        $m->method('forwardCheck')->willReturn(['satisfied' => true, 'blocked' => false, 'plan' => []]);
        $m->method('planDigest')->willReturn(str_repeat('a', 64));
        $m->expects($this->once())->method('resolveConflictsAndActivate')
            ->with('Harbor', 'install', 'https://x/h.zip', [], ['BattleLobby'], ['ShadcnTheme'], str_repeat('a', 64))
            ->willReturn(['ShadcnTheme']);
        $this->post([
            'name' => 'Harbor',
            'action' => 'install',
            'decision' => 'confirm',
            'plan_digest' => str_repeat('a', 64),
        ]);

        $this->controller($m, $catalog)->resolveConflict();

        $this->assertStringContainsString('Plugin installed.', $this->flashes['success']);
        $this->assertStringContainsString('directory', end($this->redirects));
    }

    public function testResolveConflictInstallAppendsAConflictDeclaredByTheInstalledPlugin()
    {
        $catalog = ['Harbor' => ['download' => 'https://x/h.zip']];
        $m = $this->manager();
        $m->method('forwardCheck')->willReturn(['satisfied' => true, 'blocked' => false, 'plan' => []]);
        $m->method('planDigest')->willReturn(str_repeat('a', 64));
        $m->method('resolveConflictsAndActivate')->willReturn(['OldTheme']);
        $m->expects($this->once())->method('conflictWarning')->with('Harbor')
            ->willReturn('Harbor conflicts with InstalledRival. Disable one.');
        $this->post([
            'name' => 'Harbor',
            'action' => 'install',
            'decision' => 'confirm',
            'plan_digest' => str_repeat('a', 64),
        ]);

        $this->controller($m, $catalog)->resolveConflict();

        $this->assertSame(
            'Disabled OldTheme. Plugin installed. Harbor conflicts with InstalledRival. Disable one.',
            $this->flashes['success']
        );
    }

    public function testResolveConflictFailureNamesAConflictThatCouldNotBeReEnabled()
    {
        $m = $this->manager();
        $m->method('installedPluginsDeps')->willReturn([]);
        $m->method('forwardCheck')->willReturn(['satisfied' => true, 'blocked' => false, 'plan' => []]);
        $m->method('planDigest')->willReturn(str_repeat('a', 64));
        $m->method('activeConflicts')->willReturnOnConsecutiveCalls(['Rival'], []);
        $m->method('resolveConflictsAndActivate')->willThrowException(new ModMenuException('Download failed.'));
        $this->post([
            'name' => 'Target',
            'action' => 'enable',
            'decision' => 'confirm',
            'plan_digest' => str_repeat('a', 64),
        ]);

        $this->controller($m)->resolveConflict();

        $this->assertSame(['failure' => 'Disabled Rival. Download failed.'], $this->flashes);
    }

    public function testStaleConflictConfirmationDoesNotDisableTheActivePlugin(): void
    {
        $manager = $this->migrationFixture();
        $root = $this->migrationFixtureRoot;
        mkdir($root . '/active/Rival');
        file_put_contents($root . '/active/Rival/Plugin.php', "<?php\nnamespace Kanboard\\Plugin\\Rival;\n");
        file_put_contents($root . '/active/Rival/plugin.json', '{"version":"1.0.0"}');

        $stateDir = $root . '/private';
        $this->container['modMenuPrivateStateDir'] = $stateDir;
        $state = new PrivateState($this->container);
        $snapshot = $state->reset();

        $archive = $root . '/harbor.zip';
        $zip = new ZipArchive();
        $zip->open($archive, ZipArchive::CREATE);
        $zip->addFromString('Harbor/Plugin.php', "<?php\nnamespace Kanboard\\Plugin\\Harbor;\n");
        $zip->addFromString('Harbor/plugin.json', '{"version":"1.0.0"}');
        $zip->close();
        $downloader = $this->createMock(ArchiveDownloader::class);
        $downloader->method('download')->willReturn($archive);
        $manager->setArchiveDownloader($downloader);

        $catalog = ['Harbor' => [
            'name' => 'Harbor',
            'download' => 'https://example.com/harbor.zip',
            'sha256' => hash_file('sha256', $archive),
            'conflicts' => ['Rival'],
            'requires' => [],
        ]];
        $controller = $this->controller($manager, $catalog);
        $controller->fakeResult = [
            'snapshot' => ['epoch' => $snapshot['epoch'], 'generation' => $snapshot['generation']],
        ];
        $controller->afterCatalogResult = static function () use ($state): void {
            $state->mutate(static function (array $doc): array {
                $doc['generation']++;
                return $doc;
            });
        };
        $this->post([
            'name' => 'Harbor',
            'action' => 'install',
            'decision' => 'confirm',
            'plan_digest' => $manager->planDigest([], 'Harbor', $catalog, ['Rival']),
        ]);

        $controller->resolveConflict();

        $this->assertSame('Sources changed; try again', html_entity_decode($this->flashes['failure'] ?? ''));
        $installed = array_column($manager->listInstalled(), 'status', 'name');
        $this->assertSame('active', $installed['Rival']);
        $this->assertArrayNotHasKey('Harbor', $installed);
    }

    // ── resolve() cannot bypass the gate ───────────────────────────────────

    public function testResolveRefusesWhileAConflictIsActive()
    {
        $m = $this->manager();
        $m->method('activeConflicts')->willReturn(['ShadcnTheme']);
        $m->method('installedPluginsDeps')->willReturn([]);
        $m->method('forwardCheck')->willReturn(['satisfied' => false, 'blocked' => false, 'plan' => [['plugin' => 'Dep', 'action' => 'enable']]]);
        $m->expects($this->never())->method('resolveAndActivate');
        $this->post(['name' => 'BattleLobby', 'action' => 'enable']);

        $this->controller($m)->resolve();

        $this->assertStringContainsString('ShadcnTheme', $this->flashes['failure']);
    }

    // ── catalog-driven install and update ──────────────────────────────────

    public function testFailedInstallFlashesTheRequirementsRollbackAndItsCause(): void
    {
        $manager = $this->migrationFixture();
        $root = $this->migrationFixtureRoot;
        $this->container['modMenuPrivateStateDir'] = $root . '/state';
        mkdir($root . '/disabled/Foundation', 0755, true);
        file_put_contents($root . '/disabled/Foundation/Plugin.php', '<?php');
        file_put_contents($root . '/disabled/Foundation/plugin.json', '{"version":"1.0.0"}');
        $url = 'https://x/target.zip';
        $downloader = $this->createMock(ArchiveDownloader::class);
        $downloader->expects($this->once())->method('download')->with($url)
            ->willThrowException(new ModMenuException('Target download failed.'));
        $manager->setArchiveDownloader($downloader);
        $catalog = ['Target' => [
            'download' => $url,
            'sha256' => str_repeat('0', 64),
            'requires' => [['plugin' => 'Foundation']],
        ]];
        $this->post(['name' => 'Target', 'action' => 'install']);

        $this->controller($manager, $catalog)->resolve();

        $this->assertSame([
            'failure' => "Couldn't install Target. The requirements it added were turned off again. Target download failed.",
        ], $this->flashes);
        $this->assertSame('disabled', $manager->installedMap()['Foundation']['status']);
    }

    /** @dataProvider modMenuDependencyActions */
    public function testPluginChangeAsksTheAdminToUpdateModMenuFirst(string $action, bool $conflict): void
    {
        $requires = [['plugin' => 'ModMenu', 'min_version' => '2.0.0']];
        $manager = $this->migrationFixture('Harbor', ['version' => '1.0.0', 'requires' => $requires]);
        $root = $this->migrationFixtureRoot;
        $this->container['modMenuPrivateStateDir'] = $root . '/state';
        mkdir($root . '/active/ModMenu');
        file_put_contents($root . '/active/ModMenu/Plugin.php', '<?php');
        file_put_contents($root . '/active/ModMenu/plugin.json', '{"version":"1.0.0"}');
        $downloader = $this->createMock(ArchiveDownloader::class);
        $downloader->expects($this->never())->method('download');
        $manager->setArchiveDownloader($downloader);
        $catalog = [
            'Alpha' => [
                'download' => 'https://x/alpha.zip', 'sha256' => str_repeat('0', 64), 'requires' => $requires,
                'conflicts' => $conflict ? ['ShadcnTheme'] : [],
            ],
            'ModMenu' => ['version' => '2.0.0', 'download' => 'https://x/mm.zip', 'sha256' => str_repeat('0', 64)],
        ];
        $before = $manager->installedMap();
        $this->post(['name' => $action === 'enable' ? 'Harbor' : 'Alpha']);

        $this->controller($manager, $catalog)->$action();

        $this->assertSame(['failure' => 'Update ModMenu first, then retry this change.'], $this->flashes);
        $this->assertSame([], $this->bodies);
        $this->assertSame($before, $manager->installedMap());
    }

    public static function modMenuDependencyActions(): array
    {
        return [
            'install' => ['install', false],
            'install with a conflict' => ['install', true],
            'enable' => ['enable', false],
            'update' => ['update', false],
        ];
    }

    /** @dataProvider catalogDownloadActions */
    public function testCatalogDownloadActionsRefuseMismatchedChecksums(string $action, bool $dependency, bool $installed)
    {
        $manager = $this->migrationFixture();
        $root = $this->migrationFixtureRoot;
        $url = 'https://x/alpha.zip';
        if ($installed) {
            mkdir($root . '/active/Alpha');
            file_put_contents($root . '/active/Alpha/Plugin.php', "<?php\nnamespace Kanboard\\Plugin\\Alpha;\n");
            file_put_contents($root . '/active/Alpha/plugin.json', '{"version":"1.0.0"}');
        }
        $path = $root . '/download.zip';
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE);
        $zip->addFromString('Alpha/Plugin.php', "<?php\nnamespace Kanboard\\Plugin\\Alpha;\n");
        $zip->addFromString('Alpha/plugin.json', '{"version":"2.0.0"}');
        $zip->close();
        $downloader = $this->createMock(ArchiveDownloader::class);
        $downloader->expects($this->once())->method('download')->with($url)->willReturn($path);
        $manager->setArchiveDownloader($downloader);

        $catalog = ['Alpha' => ['download' => $url, 'version' => '2.0.0', 'sha256' => str_repeat('0', 64)]];
        if ($dependency) {
            $catalog['Target'] = [
                'download' => 'https://x/target.zip',
                'requires' => [['plugin' => 'Alpha', 'min_version' => '2.0.0']],
            ];
        }
        $before = $manager->installedMap();
        $this->post(['name' => $dependency ? 'Target' : 'Alpha', 'action' => 'install']);

        $this->controller($manager, $catalog)->$action();

        $cause = 'The downloaded archive does not match the checksum in the directory. Nothing was installed.';
        $expected = $dependency
            ? "Couldn't install Target. The requirements it added were turned off again. " . $cause
            : $cause;
        $this->assertSame($expected, $this->flashes['failure'] ?? null);
        $this->assertSame($before, $manager->installedMap());
        $this->assertFileDoesNotExist($path);
    }

    public static function catalogDownloadActions(): array
    {
        return [
            'single install' => ['install', false, false],
            'single update' => ['update', false, true],
            'dependency install' => ['resolve', true, false],
            'dependency update' => ['resolve', true, true],
        ];
    }

    public function testUpdateInstallsTheCatalogDownloadForTheNamedPlugin()
    {
        $catalog = ['Alpha' => ['download' => 'https://x/alpha.zip']];
        $m = $this->manager();
        $m->expects($this->once())->method('updateFromUrl')->with('https://x/alpha.zip', 'Alpha')->willReturn('Alpha');
        $m->method('conflictWarning')->willReturn('');
        $this->post(['name' => 'Alpha', 'archive_url' => 'https://elsewhere/other.zip']);

        $this->controller($m, $catalog)->update();

        $this->assertSame('Plugin updated.', $this->flashes['success']);
    }

    public function testUpdateRefusesAPluginMissingFromTheCatalog()
    {
        $m = $this->manager();
        $m->expects($this->never())->method('updateFromUrl');
        $this->post(['name' => 'Ghost', 'archive_url' => 'https://x/ghost.zip']);

        $this->controller($m, [])->update();

        $this->assertArrayHasKey('failure', $this->flashes);
    }

    public function testInstallByNameUsesTheCatalogDownloadAndExpectedName()
    {
        $catalog = ['Alpha' => ['download' => 'https://x/alpha.zip', 'requires' => []]];
        $m = $this->manager();
        $m->method('activeConflicts')->willReturn([]);
        $m->method('forwardCheck')->willReturn(['satisfied' => true, 'blocked' => false, 'plan' => []]);
        $m->expects($this->once())->method('installFromUrl')->with('https://x/alpha.zip', 'Alpha');
        $this->post(['name' => 'Alpha', 'archive_url' => 'https://elsewhere/other.zip']);

        $this->controller($m, $catalog)->install();

        $this->assertStringContainsString('Plugin installed.', $this->flashes['success']);
    }

    // ── freshness guard on every catalog mutation ──────────────────────────

    /** @dataProvider guardedActions */
    public function testCatalogMutationsRefuseBeforeActingWhenTheGuardCannotStart(string $action, array $post, array $result, string $message)
    {
        $catalog = ['Alpha' => ['download' => 'https://x/alpha.zip', 'requires' => []]];
        $m = $this->manager();
        foreach (['installFromUrl', 'updateAll', 'resolveAndActivate', 'migrate', 'disableConflicts', 'prepareMigration', 'enable'] as $method) {
            $m->expects($this->never())->method($method);
        }
        if ($action === 'resolveConflict') {
            $m->expects($this->once())->method('resolveConflictsAndActivate')
                ->willThrowException(new ModMenuException($message));
        } else {
            $m->expects($this->never())->method('resolveConflictsAndActivate');
        }
        $m->method('activeConflicts')->willReturn([]);
        $m->method('forwardCheck')->willReturn(['satisfied' => true, 'blocked' => false, 'plan' => []]);
        $m->method('planDigest')->willReturn(str_repeat('a', 64));
        $m->method('migrationSuccessor')->willReturn('Alpha');
        $this->post($post);
        $controller = $this->controller($m, $catalog);
        $controller->fakeResult = $result;

        $controller->$action();

        $this->assertSame(['failure' => $message], $this->flashes);
        $this->assertSame([], $this->bodies);
    }

    public static function guardedActions(): array
    {
        $down = [['private_ok' => false], 'Private sources must be reachable to change plugins'];
        $frozen = [['frozen' => true, 'private_ok' => false, 'snapshot' => ['epoch' => null, 'generation' => null]], "ModMenu's private source state is damaged"];
        $cases = [];
        foreach (['down' => $down, 'frozen' => $frozen] as $why => [$result, $message]) {
            $cases["enable $why"] = ['enable', ['name' => 'Alpha'], $result, e($message)];
            $cases["install $why"] = ['install', ['name' => 'Alpha'], $result, e($message)];
            $cases["update $why"] = ['update', ['name' => 'Alpha'], $result, e($message)];
            $cases["update all $why"] = ['updateAll', [], $result, e($message)];
            $cases["resolve $why"] = ['resolve', ['name' => 'Alpha', 'action' => 'install'], $result, e($message)];
            $cases["resolve enable $why"] = ['resolve', ['name' => 'Alpha', 'action' => 'enable'], $result, e($message)];
            $cases["migrate $why"] = ['runMigrate', ['name' => 'Old', 'plan_digest' => str_repeat('a', 64)], $result, e($message)];
            $cases["conflict install $why"] = ['resolveConflict', [
                'name' => 'Alpha',
                'action' => 'install',
                'decision' => 'confirm',
                'plan_digest' => str_repeat('a', 64),
            ], $result, e($message)];
        }
        return $cases;
    }
}
