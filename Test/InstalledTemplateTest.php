<?php

require_once 'tests/units/Base.php';

use Kanboard\Core\Http\Response;
use Kanboard\Plugin\ModMenu\Controller\ModMenuController;
use Kanboard\Plugin\ModMenu\Model\ArchiveDownloader;
use Kanboard\Plugin\ModMenu\Model\PluginManager;
use KanboardTests\units\Base;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Installed tab: ModMenu's own card (self-update hints) and the
 * PLUGIN_INSTALLER explanation.
 */
class InstalledTemplateTest extends Base
{
    private const SELF_LINE = 'This is ModMenu itself. It cannot be disabled or removed here. Update it from Browse.';
    private const PENDING_LINE = 'An update was just installed; the previous copy is removed on the next page load.';
    private const INSTALLER_LINE = 'Kanboard\'s built-in plugin installer is off (PLUGIN_INSTALLER = false, the default). ModMenu is a separate installer for administrators: it keeps working while the plugins folder is writable and the PHP zip extension is loaded.';
    private const INSTALLER_WARNING = 'Kanboard\'s built-in plugin installer is also on (PLUGIN_INSTALLER = true). It doesn\'t share ModMenu\'s locks, so don\'t use both at the same time.';

    private string $root;

    public function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/modmenu-installed-' . uniqid();
        $this->container['modMenuPrivateStateDir'] = $this->root . '/state';
    }

    private function render(bool $pending, bool $installerEnabled): string
    {
        return $this->container['template']->render('ModMenu:settings/installed', [
            'tab' => 'installed', 'is_configured' => true, 'not_configured_reason' => '', 'self_name' => 'ModMenu',
            'self_update_pending' => $pending,
            'plugin_installer_enabled' => $installerEnabled,
            'plugins' => [[
                'name' => 'ModMenu', 'title' => 'ModMenu', 'version' => '1.3.0', 'author' => '', 'description' => '',
                'status' => 'active', 'unmet_deps' => [], 'active_conflicts' => [],
            ]],
        ]);
    }

    private function decoded(string $html): string
    {
        return html_entity_decode($html, ENT_QUOTES | ENT_HTML5);
    }

    public function testSelfCardPointsToBrowseForUpdates()
    {
        $html = $this->decoded($this->render(false, true));
        $this->assertStringContainsString(self::SELF_LINE, $html);
        $this->assertStringNotContainsString('This is ModMenu itself and cannot be disabled or removed here.', $html);
    }

    public function testPendingNoteShownOnlyWhileSelfUpdatePending()
    {
        $this->assertStringContainsString(self::PENDING_LINE, $this->decoded($this->render(true, true)));
        $this->assertStringNotContainsString(self::PENDING_LINE, $this->decoded($this->render(false, true)));
    }

    public function testInstallerNoteShownWhenPluginInstallerOff()
    {
        $html = $this->render(false, false);
        $this->assertStringContainsString(self::INSTALLER_LINE, $this->decoded($html));
        $this->assertStringContainsString('alert alert-info', $html);
        $this->assertStringNotContainsString(self::INSTALLER_WARNING, $this->decoded($html));
    }

    public function testInstallerWarningReplacesInfoWhenPluginInstallerOn()
    {
        $html = $this->decoded($this->render(false, true));
        $this->assertStringContainsString('<p class="alert alert-warning">' . self::INSTALLER_WARNING . '</p>', $html);
        $this->assertStringNotContainsString(self::INSTALLER_LINE, $html);
    }

    public static function migrationStates(): array
    {
        return [
            'old active, successor missing' => ['active', null, true],
            'old active, successor active' => ['active', 'active', true],
            'old disabled, successor missing' => ['disabled', null, true],
            'old disabled, successor disabled' => ['disabled', 'disabled', true],
            'migration completed' => ['disabled', 'active', false],
        ];
    }

    /** @dataProvider migrationStates */
    #[DataProvider('migrationStates')]
    public function testInstalledDeprecationUsesLocalMetadata(string $oldStatus, ?string $successorStatus, bool $showMigrate): void
    {
        $root = $this->root;
        $active = "$root/active";
        $disabled = "$root/disabled";
        $oldDir = $oldStatus === 'active' ? $active : $disabled;
        $fixtures = [
            "$oldDir/ShadcnTheme" => ['name' => 'Shadcn Theme', 'deprecated' => ['superseded_by' => 'Harbor']],
            "$active/Plain" => ['name' => 'Plain'],
        ];
        if ($successorStatus !== null) {
            $successorDir = $successorStatus === 'active' ? $active : $disabled;
            $fixtures["$successorDir/Harbor"] = ['name' => 'Harbor Theme'];
        }

        try {
            mkdir($active, 0777, true);
            mkdir($disabled);
            foreach ($fixtures as $path => $metadata) {
                mkdir($path);
                file_put_contents("$path/Plugin.php", "<?php\n");
                file_put_contents("$path/plugin.json", json_encode($metadata));
            }

            session_set('user', $this->container['userModel']->getById(1));
            // The migration task registers this route in the plugin.
            $this->container['route']->enable();
            $this->container['route']->addRoute('config/modmenu/plugin/migrate', 'ModMenuController', 'migrate', 'ModMenu');

            $requests = [];
            $this->container['modMenuDirectoryDownloader'] = new ArchiveDownloader(
                static fn () => ['140.82.112.3'],
                static function ($url) use (&$requests) {
                    $requests[] = $url;
                    return [500, null];
                }
            );

            $body = '';
            $response = $this->createMock(Response::class);
            $response->expects($this->once())->method('html')->willReturnCallback(function ($html) use (&$body) {
                $body = $html;
            });
            $this->container['response'] = $response;

            $manager = (new PluginManager($this->container))->setDirectories($active, $disabled);
            $controller = $this->getMockBuilder(ModMenuController::class)
                ->setConstructorArgs([$this->container])->onlyMethods(['manager', 'catalog'])->getMock();
            $controller->method('manager')->willReturn($manager);
            $controller->expects($this->never())->method('catalog');
            $controller->show();

            $this->assertSame([], $requests);
            $this->assertStringContainsString('<strong>Plain</strong>', $body);
            $this->assertSame(1, substr_count($body, 'Replaced by '));
            $this->assertStringContainsString('Replaced by Harbor.', $body);
            $this->assertSame($showMigrate ? 1 : 0, preg_match_all('~<a href="([^"]*)"[^>]*>Migrate</a>~', $body, $links));
            if ($showMigrate) {
                $this->assertStringEndsWith('config/modmenu/plugin/migrate?name=ShadcnTheme', $links[1][0]);
            }
        } finally {
            foreach (array_keys($fixtures) as $path) {
                unlink("$path/Plugin.php");
                unlink("$path/plugin.json");
                rmdir($path);
            }
            rmdir($active);
            rmdir($disabled);
            rmdir($root);
        }
    }

    // ── Toolbar, bulk update and flat rows ─────────────────────────────────

    private function listing(string $alphaVersion = '1.0.0'): string
    {
        return $this->container['template']->render('ModMenu:settings/installed', [
            'tab' => 'installed', 'is_configured' => true, 'not_configured_reason' => '', 'self_name' => 'ModMenu',
            'self_update_pending' => false, 'plugin_installer_enabled' => true,
            'plugins' => [
                ['name' => 'Beta', 'title' => 'Beta', 'version' => '1.0.0', 'author' => '', 'description' => '', 'status' => 'disabled', 'unmet_deps' => [], 'active_conflicts' => ['Alpha']],
                ['name' => 'ModMenu', 'title' => 'ModMenu', 'version' => '1.9.0', 'author' => '', 'description' => '', 'status' => 'active', 'unmet_deps' => [], 'active_conflicts' => []],
                ['name' => 'Alpha', 'title' => 'Alpha', 'version' => $alphaVersion, 'author' => 'Ann', 'description' => 'First', 'status' => 'active', 'unmet_deps' => [], 'active_conflicts' => []],
            ],
        ]);
    }

    public function testRowsCarryFilterAttributesAndTheCatalogUrl()
    {
        $html = $this->listing();
        $this->assertMatchesRegularExpression('#<div class="modmenu-cards" data-slot="record-list" data-catalog="[^"]*installedCatalog[^"]*"[^>]*>#', $html);
        $this->assertStringContainsString('<div class="modmenu-card" data-part="record" data-title="Alpha" data-name="Alpha" data-search="alpha alpha first ann" data-category="" data-author="Ann" data-added="" data-updated="" data-status="installed" data-state="enabled" data-conflict="0" data-source="">', $html);
        $this->assertStringContainsString('data-name="Beta" data-search="beta beta" data-category="" data-author="" data-added="" data-updated="" data-status="disabled" data-state="disabled" data-conflict="1" data-source=""', $html);
    }

    public function testInstalledListFingerprintUsesSortedPluginNamesVersionsAndStatuses(): void
    {
        foreach (['1.0.0', '1.1.0'] as $version) {
            $hash = hash('sha256', "Alpha@$version@active\nBeta@1.0.0@disabled\nModMenu@1.9.0@active");
            $this->assertMatchesRegularExpression(
                '#<div class="modmenu-cards" data-slot="record-list"[^>]* data-fingerprint="' . $hash . '"#',
                $this->listing($version)
            );
        }
    }

    public function testOnlyActivePluginsOtherThanModMenuGetAHiddenCheckboxAndBadge()
    {
        $html = $this->listing();
        preg_match_all('#<input type="checkbox" class="modmenu-select" name="names\[\]" value="([^"]+)" form="modmenu-bulk" aria-label="Select [^"]+" hidden>#', $html, $m);
        $this->assertSame(['Alpha'], $m[1]);
        $this->assertSame(1, substr_count($html, '<span class="modmenu-badge modmenu-badge--update" data-update-badge data-format="Update to {v}" hidden></span>'));
    }

    public function testToolbarOffersInstalledFiltersAndSorts()
    {
        $html = $this->listing();
        $this->assertMatchesRegularExpression('#<div class="modmenu-toolbar" hidden>#', $html);
        $this->assertStringNotContainsString('id="modmenu-category"', $html);
        preg_match('#<select id="modmenu-status"[^>]*>(.*?)</select>#s', $html, $st);
        preg_match_all('#<option value="([^"]*)"#', $st[1], $vals);
        $this->assertSame(['all', 'update', 'current'], $vals[1]);
        preg_match('#<select id="modmenu-sort"[^>]*>(.*?)</select>#s', $html, $so);
        preg_match_all('#<option value="([^"]*)" data-dir="([^"]*)"#', $so[1], $sorts, PREG_SET_ORDER);
        $this->assertSame([['name', 'asc'], ['updated', 'desc'], ['status', 'asc']], array_map(fn ($o) => [$o[1], $o[2]], $sorts));
        // The Source filter is filled by the script once two or more sources are known.
        $this->assertMatchesRegularExpression('#<div class="modmenu-toolbar__field modmenu-toolbar__field--source"[^>]*hidden>#', $html);
    }

    public function testUpdateAllAndTheBulkBarPostBackToInstalled()
    {
        $html = $this->listing();
        $this->assertMatchesRegularExpression('#<form class="modmenu-update-all" method="post" action="[^"]*updateAll[^"]*" hidden>#', $html);
        $this->assertSame(1, preg_match('#<form id="modmenu-bulk"[^>]*>(.*?)</form>#s', $html, $form));
        $this->assertStringContainsString('<input type="hidden" name="back" value="installed">', $form[1]);
        $this->assertMatchesRegularExpression('#>\s*Update selected\s*</button>#', $form[1]);
    }
}
