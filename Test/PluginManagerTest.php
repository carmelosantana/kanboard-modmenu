<?php

require_once 'tests/units/Base.php';
require_once __DIR__.'/fixtures/OperationJournalV3.php';
require_once __DIR__.'/OperationJournalTest.php';

use KanboardTests\units\Base;
use Kanboard\Plugin\ModMenu\Model\ArchiveDownloader;
use Kanboard\Plugin\ModMenu\Model\GithubUrl;
use Kanboard\Plugin\ModMenu\Model\OperationJournal;
use Kanboard\Plugin\ModMenu\Model\OperationJournalTest;
use Kanboard\Plugin\ModMenu\Model\PluginArchive;
use Kanboard\Plugin\ModMenu\Model\PluginManager;
use Kanboard\Plugin\ModMenu\Model\PluginSwap;
use Kanboard\Plugin\ModMenu\Model\PrivateState;
use Kanboard\Plugin\ModMenu\Model\SecureFile;
use Kanboard\Plugin\ModMenu\Model\SourceRepository;
use Kanboard\Plugin\ModMenu\Test\Fixtures\OperationJournal as OperationJournalV3;
use Kanboard\Plugin\ModMenu\Exception\ModMenuException;

class MigrationTestPluginManager extends PluginManager
{
    public ?Closure $beforeEnable = null;
    public ?Closure $beforeDisable = null;
    public ?Closure $onJournalRecorded = null;

    protected function journalRecorded(array $step): void
    {
        if ($this->onJournalRecorded !== null) {
            ($this->onJournalRecorded)($step);
        }
    }

    public function enable(string $name): void
    {
        if ($this->beforeEnable !== null) {
            ($this->beforeEnable)($name);
        }
        parent::enable($name);
    }

    public function disable(string $name, ?string $replacement = null): void
    {
        if ($this->beforeDisable !== null) {
            ($this->beforeDisable)($name, $replacement);
        }
        parent::disable($name, $replacement);
    }
}

class LockOrderSpyPluginManager extends PluginManager
{
    public array $acquired = [];

    protected function acquirePluginLock(string $name)
    {
        $this->acquired[] = $name;
        return parent::acquirePluginLock($name);
    }
}

class PluginManagerTest extends Base
{
    private $root;
    private $active;
    private $disabled;
    private $manager;

    public function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/modmenu-mgr-' . uniqid();
        $this->active = $this->root . '/plugins';
        $this->disabled = $this->root . '/disabled';
        mkdir($this->active, 0777, true);
        mkdir($this->disabled, 0777, true);
        $this->container['modMenuPrivateStateDir'] = $this->root . '/state';
        $this->assertStringStartsWith($this->root . '/', PrivateState::defaultDir($this->container));
        $this->manager = (new PluginManager($this->container))->setDirectories($this->active, $this->disabled);
    }

    public function tearDown(): void
    {
        $this->rrmdir($this->root);
        parent::tearDown();
    }

    private function rrmdir(string $d): void
    {
        if (! is_dir($d)) { return; }
        foreach (scandir($d) as $f) {
            if ($f === '.' || $f === '..') { continue; }
            $p = "$d/$f";
            is_dir($p) ? $this->rrmdir($p) : unlink($p);
        }
        rmdir($d);
    }

    private function seedPlugin(string $dir, string $name, string $version, array $metadata = []): void
    {
        mkdir("$dir/$name", 0777, true);
        file_put_contents("$dir/$name/Plugin.php", "<?php\n");
        file_put_contents("$dir/$name/plugin.json", json_encode([
            'name' => $name, 'version' => $version, 'description' => "$name desc",
            'author' => 'Tester', 'homepage' => 'https://example.com',
        ] + $metadata));
    }

    public function testListInstalledMergesActiveAndDisabled()
    {
        $this->seedPlugin($this->active, 'Alpha', '1.0.0');
        $this->seedPlugin($this->disabled, 'Beta', '2.1.0');

        $list = $this->manager->listInstalled();
        $byName = [];
        foreach ($list as $p) { $byName[$p['name']] = $p; }

        $this->assertSame('active', $byName['Alpha']['status']);
        $this->assertSame('1.0.0', $byName['Alpha']['version']);
        $this->assertSame('disabled', $byName['Beta']['status']);
        $this->assertSame('2.1.0', $byName['Beta']['version']);
    }

    public function testListInstalledSkipsDotDirsLikeKanboardsLoader()
    {
        $this->seedPlugin($this->active, 'Alpha', '1.0.0');
        $this->seedPlugin($this->active, '.modmenu-trash-x', '1.1.0');
        $this->seedPlugin($this->active, '.modmenu-previous-ModMenu', '1.1.0');
        $this->seedPlugin($this->disabled, '.hidden', '2.0.0');

        $names = array_column($this->manager->listInstalled(), 'name');
        $this->assertSame(['Alpha'], $names);
        $this->assertSame(['Alpha'], array_keys($this->manager->installedMap()));
    }

    public function testListInstalledReadsReplacementAndDeprecationMetadata()
    {
        $deprecated = ['superseded_by' => 'Harbor', 'since' => '1.3.0', 'reason' => 'Renamed'];
        $this->seedPlugin($this->active, 'Harbor', '2.0.0', ['replaces' => ['ShadcnTheme']]);
        $this->seedPlugin($this->active, 'Plain', '1.0.0');
        $this->seedPlugin($this->disabled, 'ShadcnTheme', '1.3.0', ['deprecated' => $deprecated]);

        $installed = array_column($this->manager->listInstalled(), null, 'name');
        $this->assertSame(['ShadcnTheme'], $installed['Harbor']['replaces']);
        $this->assertSame($deprecated, $installed['ShadcnTheme']['deprecated']);
        $this->assertSame([], $installed['Plain']['replaces']);
        $this->assertArrayHasKey('deprecated', $installed['Plain']);
        $this->assertNull($installed['Plain']['deprecated']);
    }

    public function testUninstallRefusesDotNameAndLeavesItUntouched()
    {
        $this->seedPlugin($this->active, '.modmenu-trash-x', '1.1.0');
        $this->assertInvalidName(fn() => $this->manager->uninstall('.modmenu-trash-x'));
        $this->assertDirectoryExists("{$this->active}/.modmenu-trash-x");
    }

    public function testDisableRefusesDotNameAndLeavesItUntouched()
    {
        $this->seedPlugin($this->active, '.modmenu-trash-x', '1.1.0');
        $this->assertInvalidName(fn() => $this->manager->disable('.modmenu-trash-x'));
        $this->assertDirectoryExists("{$this->active}/.modmenu-trash-x");
        $this->assertDirectoryDoesNotExist("{$this->disabled}/.modmenu-trash-x");
    }

    public function testEnableRefusesDotNameAndLeavesItUntouched()
    {
        $this->seedPlugin($this->disabled, '.hidden', '2.0.0');
        $this->assertInvalidName(fn() => $this->manager->enable('.hidden'));
        $this->assertDirectoryExists("{$this->disabled}/.hidden");
        $this->assertDirectoryDoesNotExist("{$this->active}/.hidden");
    }

    private function assertInvalidName(callable $fn): void
    {
        try {
            $fn();
        } catch (ModMenuException $e) {
            $this->assertSame('Invalid plugin name.', $e->getMessage());
            return;
        }
        $this->fail('Expected ModMenuException "Invalid plugin name."');
    }

    public function testDisableMovesFolderToDisabledDir()
    {
        $this->seedPlugin($this->active, 'Alpha', '1.0.0');
        $this->manager->disable('Alpha');
        $this->assertDirectoryDoesNotExist("{$this->active}/Alpha");
        $this->assertDirectoryExists("{$this->disabled}/Alpha");
    }

    public function testEnableMovesFolderBack()
    {
        $this->seedPlugin($this->disabled, 'Beta', '2.0.0');
        $this->manager->enable('Beta');
        $this->assertDirectoryExists("{$this->active}/Beta");
        $this->assertDirectoryDoesNotExist("{$this->disabled}/Beta");
    }

    public function testUninstallRemovesFolder()
    {
        $this->seedPlugin($this->active, 'Alpha', '1.0.0');
        $this->manager->uninstall('Alpha');
        $this->assertDirectoryDoesNotExist("{$this->active}/Alpha");
    }

    public function testUndeletableCopyIsQuarantined(): void
    {
        $manager = new class ($this->container) extends PluginManager {
            protected function removeTree(string $dir): bool
            {
                return false;
            }
        };
        $manager->setDirectories($this->active, $this->disabled);

        foreach ([$this->active, $this->disabled] as $parent) {
            $this->seedPlugin($parent, 'Alpha', '1.0.0');

            $manager->uninstall('Alpha');

            $this->assertDirectoryDoesNotExist("$parent/Alpha");
            $trash = glob("$parent/.modmenu-trash-*", GLOB_ONLYDIR);
            $this->assertCount(1, $trash);
            $this->assertMatchesRegularExpression('/^\.modmenu-trash-[0-9a-f]{16}$/D', basename($trash[0]));
            $this->assertFileExists($trash[0] . '/Plugin.php');
            $this->assertArrayNotHasKey('Alpha', $manager->installedMap());
        }
    }

    public function testDisableRefusesSelf()
    {
        $this->seedPlugin($this->active, 'ModMenu', '1.0.0');
        $this->expectException(ModMenuException::class);
        $this->manager->disable('ModMenu');
    }

    public function testUninstallRefusesSelf()
    {
        $this->seedPlugin($this->active, 'ModMenu', '1.0.0');
        $this->expectException(ModMenuException::class);
        $this->manager->uninstall('ModMenu');
    }

    public function testNameGuardRejectsTraversal()
    {
        $this->expectException(ModMenuException::class);
        $this->manager->disable('../evil');
    }

    public function testEnableRefusesTraversal()
    {
        $this->expectException(ModMenuException::class);
        $this->manager->enable('../evil');
    }

    public function testUninstallRemovesDisabledPlugin()
    {
        $this->seedPlugin($this->disabled, 'Gamma', '3.0.0');
        $this->manager->uninstall('Gamma');
        $this->assertDirectoryDoesNotExist("{$this->disabled}/Gamma");
    }

    public function testFolderNameIsIdentityNotJsonName()
    {
        // Folder: WidgetBox, plugin.json "name": "Widget Box Deluxe", "title": "Widget Box"
        $dir = "{$this->active}/WidgetBox";
        mkdir($dir, 0777, true);
        file_put_contents("$dir/Plugin.php", "<?php\n");
        file_put_contents("$dir/plugin.json", json_encode([
            'name'    => 'Widget Box Deluxe',
            'title'   => 'Widget Box',
            'version' => '1.2.3',
        ]));

        $list = $this->manager->listInstalled();
        $byName = [];
        foreach ($list as $p) { $byName[$p['name']] = $p; }

        $this->assertArrayHasKey('WidgetBox', $byName, 'name key must be the folder name');
        $this->assertSame('WidgetBox', $byName['WidgetBox']['name'], 'name must equal folder name');
        $this->assertSame('Widget Box', $byName['WidgetBox']['title'], 'title must come from plugin.json title field');
    }

    public function testDisableRefusesWhenNotInstalled()
    {
        $this->expectException(ModMenuException::class);
        $this->manager->disable('Ghost');
    }

    public function testHasUpdate()
    {
        $this->assertTrue(PluginManager::hasUpdate('1.0.0', '1.0.1'));
        $this->assertFalse(PluginManager::hasUpdate('2.0.0', '2.0.0'));
        $this->assertFalse(PluginManager::hasUpdate('2.0.1', '2.0.0'));
    }

    public function testInstallFromUrlRejectsPlainHttp()
    {
        // Security: plain http:// must be rejected before any network call is made.
        $this->expectException(ModMenuException::class);
        $this->manager->installFromUrl('http://example.com/plugin.zip');
    }

    public function testInstalledMapShape()
    {
        $this->seedPlugin($this->active, 'Alpha', '1.0.0');
        $this->seedPlugin($this->disabled, 'Beta', '2.0.0');
        $map = $this->manager->installedMap();
        $this->assertSame('1.0.0', $map['Alpha']['version']);
        $this->assertSame('active', $map['Alpha']['status']);
        $this->assertSame('disabled', $map['Beta']['status']);
    }

    /**
     * Regression: enable/disable move() falls back to a recursive copy when
     * rename() fails across filesystems (EXDEV — the norm in Docker, where
     * plugins/ and data/ are separate mounts). Exercise copyTree() directly;
     * it is the fallback that made cross-filesystem disable/enable work live.
     */
    public function testCopyTreeCopiesNestedTree()
    {
        $src = $this->root . '/ct-src';
        $dst = $this->root . '/ct-dst';
        mkdir($src . '/sub', 0777, true);
        file_put_contents($src . '/Plugin.php', "<?php // top\n");
        file_put_contents($src . '/sub/quote.php', 'hello harmozi');

        $method = new \ReflectionMethod(PluginManager::class, 'copyTree');
        $method->setAccessible(true);
        $ok = $method->invoke($this->manager, $src, $dst);

        $this->assertTrue($ok, 'copyTree should return true on success');
        $this->assertFileExists($dst . '/Plugin.php');
        $this->assertSame('hello harmozi', file_get_contents($dst . '/sub/quote.php'));
    }

    // Extended seeder: pass optional requires/recommends/conflicts arrays.
    private function seedPluginWithDeps(string $dir, string $name, string $version, array $requires = [], array $recommends = [], array $conflicts = []): void
    {
        mkdir("$dir/$name", 0777, true);
        file_put_contents("$dir/$name/Plugin.php", "<?php\n");
        $json = ['name' => $name, 'version' => $version];
        if ($requires !== [])   { $json['requires'] = $requires; }
        if ($recommends !== []) { $json['recommends'] = $recommends; }
        if ($conflicts !== [])  { $json['conflicts'] = $conflicts; }
        file_put_contents("$dir/$name/plugin.json", json_encode($json));
    }

    public function testReadMetaDefaultsDepsToEmpty()
    {
        $this->seedPlugin($this->active, 'Alpha', '1.0.0'); // existing seeder, no deps
        $byName = [];
        foreach ($this->manager->listInstalled() as $p) { $byName[$p['name']] = $p; }
        $this->assertSame([], $byName['Alpha']['requires']);
        $this->assertSame([], $byName['Alpha']['recommends']);
    }

    public function testReadMetaParsesDeps()
    {
        $this->seedPluginWithDeps($this->active, 'Dep', '1.0.0',
            [['plugin' => 'Cal', 'min_version' => '1.1.0']],
            [['plugin' => 'Cal', 'min_version' => '1.1.0', 'reason' => 'badges']]);
        $byName = [];
        foreach ($this->manager->listInstalled() as $p) { $byName[$p['name']] = $p; }
        $this->assertSame('Cal', $byName['Dep']['requires'][0]['plugin']);
        $this->assertSame('1.1.0', $byName['Dep']['requires'][0]['min_version']);
        $this->assertSame('badges', $byName['Dep']['recommends'][0]['reason']);
    }

    public function testReadMetaIgnoresMalformedDeps()
    {
        // requires is a string, and an element lacks 'plugin' → both dropped, not fatal.
        $this->seedPluginWithDeps($this->active, 'Bad', '1.0.0');
        $dir = "{$this->active}/Bad";
        file_put_contents("$dir/plugin.json", json_encode([
            'name' => 'Bad', 'version' => '1.0.0',
            'requires' => 'oops', 'recommends' => [['no_plugin' => 'x']],
        ]));
        $byName = [];
        foreach ($this->manager->listInstalled() as $p) { $byName[$p['name']] = $p; }
        $this->assertSame([], $byName['Bad']['requires']);
        $this->assertSame([], $byName['Bad']['recommends']);
    }

    public function testInstalledPluginsDepsShape()
    {
        $this->seedPluginWithDeps($this->active, 'Dep', '1.0.0', [['plugin' => 'Cal']]);
        $this->seedPlugin($this->disabled, 'Cal', '1.1.0');
        $deps = $this->manager->installedPluginsDeps();
        $this->assertSame('active', $deps['Dep']['status']);
        $this->assertSame('Cal', $deps['Dep']['requires'][0]['plugin']);
        $this->assertSame('disabled', $deps['Cal']['status']);
    }

    public function testUnmetDepsForReturnsOnlyUnsatisfied()
    {
        // Cal active & new enough → satisfied requires drop out; missing recommend stays.
        $this->seedPlugin($this->active, 'Cal', '1.1.0');
        $catalog = [];
        $unmet = $this->manager->unmetDepsFor(
            [['plugin' => 'Cal', 'min_version' => '1.1.0']],           // satisfied requires
            [['plugin' => 'Extra', 'reason' => 'nice to have']],       // missing recommend
            $catalog
        );
        $this->assertCount(1, $unmet);
        $this->assertSame('Extra', $unmet[0]['plugin']);
        $this->assertSame('recommends', $unmet[0]['kind']);
    }

    public function testRequirementStatesClassifiesEveryRequireIncludingSatisfied()
    {
        $this->seedPlugin($this->active, 'Met', '1.2.0');
        $this->seedPlugin($this->active, 'Old', '0.9.0');
        $this->seedPlugin($this->disabled, 'Off', '1.0.0');
        $this->seedPlugin($this->active, 'Any', '0.1.0');

        $states = $this->manager->requirementStates([
            ['plugin' => 'Met', 'min_version' => '1.0.0'],
            ['plugin' => 'Old', 'min_version' => '1.0.0'],
            ['plugin' => 'Gone', 'min_version' => '1.0.0'],
            ['plugin' => 'Off'],
            ['plugin' => 'Any'],
        ], []);

        $this->assertSame(['Met', 'Old', 'Gone', 'Off', 'Any'], array_column($states, 'plugin'));
        $this->assertSame(['satisfied', 'outdated', 'missing', 'disabled', 'satisfied'], array_column($states, 'status'));
        $this->assertSame('1.2.0', $states[0]['installed_version']);
        $this->assertSame('1.0.0', $states[0]['min_version']);
        $this->assertSame('0.9.0', $states[1]['installed_version']);
        $this->assertNull($states[2]['installed_version']);
        $this->assertNull($states[4]['min_version'], 'no min_version stays null');
        $this->assertSame(['requires'], array_values(array_unique(array_column($states, 'kind'))));
    }

    public function testInstalledSuccessorMeetsRequirementsAndRecommendations()
    {
        $this->seedPlugin($this->active, 'Harbor', '2.0.0', ['replaces' => ['ShadcnTheme']]);
        $this->seedPlugin($this->disabled, 'ShadcnTheme', '1.3.0');
        $deps = [['plugin' => 'ShadcnTheme', 'min_version' => '9.0.0']];
        $map = $this->manager->installedMap();
        $this->assertSame(['ShadcnTheme'], $map['Harbor']['replaces']);
        $this->assertSame([], $this->manager->unmetDepsFor($deps, $deps, [], $map));
    }

    public function testRequirementTemplateNamesTheSuccessor()
    {
        $html = $this->container['template']->render('ModMenu:settings/requirement', [
            'dep' => ['plugin' => 'ShadcnTheme', 'status' => 'satisfied', 'satisfied_by' => 'Harbor'],
            'actions' => false,
            'missing_label' => 'Missing requirement:',
        ]);
        $this->assertStringContainsString('Met by Harbor', $html);
    }

    public function testCannotDisableSuccessorWithAnActiveHardDependent()
    {
        $this->seedPlugin($this->active, 'Harbor', '2.0.0', ['replaces' => ['ShadcnTheme']]);
        $this->seedPluginWithDeps($this->active, 'Consumer', '1.0.0', [['plugin' => 'ShadcnTheme']]);
        $this->expectException(ModMenuException::class);
        $this->expectExceptionMessage('is required by: Consumer');
        $this->manager->disable('Harbor');
    }

    public function testRequirementStatesAndUnmetDepsUseAGivenInstalledMapInsteadOfScanning()
    {
        // Nothing on disk: the passed map is the only source of install state.
        $map = ['Ghost' => ['version' => '1.0.0', 'status' => 'active']];
        $states = $this->manager->requirementStates([['plugin' => 'Ghost', 'min_version' => '1.0.0']], [], $map);
        $this->assertSame('satisfied', $states[0]['status']);
        $this->assertSame([], $this->manager->unmetDepsFor([['plugin' => 'Ghost']], [['plugin' => 'Ghost']], [], $map));
    }

    public function testNormalizeDepsDropsNonScalarFields()
    {
        $this->assertSame(
            [['plugin' => 'Dep', 'min_version' => null, 'reason' => '']],
            PluginManager::normalizeDeps([
                ['plugin' => 'Dep', 'min_version' => ['1.0.0'], 'reason' => ['x']],
                ['plugin' => ['Arr']],
                'junk',
            ])
        );
    }

    public function testNormalizeReplacesKeepsOnlyNonEmptyStrings()
    {
        $this->assertSame(['ShadcnTheme'], PluginManager::normalizeReplaces([5, '', ['Old'], 'ShadcnTheme']));
        $this->assertSame([], PluginManager::normalizeReplaces('ShadcnTheme'));
    }

    public function testNormalizeDeprecatedRequiresANonEmptyStringSuccessor()
    {
        foreach ([false, [], ['superseded_by' => 5], ['superseded_by' => '']] as $invalid) {
            $this->assertNull(PluginManager::normalizeDeprecated($invalid));
        }

        $expected = ['superseded_by' => 'Harbor', 'since' => '', 'reason' => ''];
        $this->assertSame($expected, PluginManager::normalizeDeprecated(['superseded_by' => 'Harbor']));
        $this->assertSame($expected, PluginManager::normalizeDeprecated([
            'superseded_by' => 'Harbor',
            'since' => ['1.3.0'],
            'reason' => 5,
        ]));
    }

    public function testRequirementStatesIsEmptyWithoutRequires()
    {
        $this->assertSame([], $this->manager->requirementStates([], []));
    }

    public function testDisableBlockedByActiveDependent()
    {
        $this->seedPlugin($this->active, 'Cal', '1.1.0');
        $this->seedPluginWithDeps($this->active, 'Dep', '1.0.0', [['plugin' => 'Cal', 'min_version' => '1.1.0']]);
        $this->expectException(ModMenuException::class);
        $this->manager->disable('Cal');
    }

    public function testUninstallBlockedByActiveDependent()
    {
        $this->seedPlugin($this->active, 'Cal', '1.1.0');
        $this->seedPluginWithDeps($this->active, 'Dep', '1.0.0', [['plugin' => 'Cal']]);
        $this->expectException(ModMenuException::class);
        $this->manager->uninstall('Cal');
    }

    public function testDisableAllowedWhenDependentDisabled()
    {
        $this->seedPlugin($this->active, 'Cal', '1.1.0');
        $this->seedPluginWithDeps($this->disabled, 'Dep', '1.0.0', [['plugin' => 'Cal']]);
        $this->manager->disable('Cal'); // no throw
        $this->assertDirectoryExists("{$this->disabled}/Cal");
    }

    public function testForwardCheckSatisfied()
    {
        $this->seedPlugin($this->active, 'Cal', '1.1.0');
        $check = $this->manager->forwardCheck([['plugin' => 'Cal', 'min_version' => '1.1.0']], []);
        $this->assertTrue($check['satisfied']);
        $this->assertSame([], $check['plan']);
        $this->assertFalse($check['blocked']);
    }

    public function testForwardCheckNeedsConfirm()
    {
        $catalog = ['Cal' => ['version' => '1.1.0', 'download' => 'https://x/cal.zip']];
        $check = $this->manager->forwardCheck([['plugin' => 'Cal', 'min_version' => '1.1.0']], $catalog);
        $this->assertFalse($check['satisfied']);
        $this->assertFalse($check['blocked']);
        $this->assertSame('Cal', $check['plan'][0]['plugin']);
        $this->assertSame('install', $check['plan'][0]['action']);
    }

    public function testForwardCheckBlockedWhenUnresolvable()
    {
        $check = $this->manager->forwardCheck([['plugin' => 'Ghost']], []); // missing, no catalog
        $this->assertFalse($check['satisfied']);
        $this->assertTrue($check['blocked']);
    }

    public function testResolveAndActivateEnablesDepThenTarget()
    {
        // Cal is disabled; Dep is disabled and requires Cal. Enabling Dep must enable Cal first.
        $this->seedPlugin($this->disabled, 'Cal', '1.1.0');
        $this->seedPluginWithDeps($this->disabled, 'Dep', '1.0.0', [['plugin' => 'Cal', 'min_version' => '1.1.0']]);
        $plan = [['plugin' => 'Cal', 'action' => 'enable', 'download' => null, 'min_version' => '1.1.0']];
        $this->manager->resolveAndActivate('Dep', 'enable', '', $plan);
        $this->assertDirectoryExists("{$this->active}/Cal");
        $this->assertDirectoryExists("{$this->active}/Dep");
    }

    public function testResolveAndActivateThrowsOnUnresolvableStepBeforeActing()
    {
        $this->seedPlugin($this->disabled, 'Dep', '1.0.0');
        $plan = [['plugin' => 'Ghost', 'action' => 'unresolvable', 'download' => null, 'min_version' => null]];
        try {
            $this->manager->resolveAndActivate('Dep', 'enable', '', $plan);
            $this->fail('expected ModMenuException');
        } catch (ModMenuException $e) {
            // Target must NOT have been enabled.
            $this->assertDirectoryExists("{$this->disabled}/Dep");
            $this->assertDirectoryDoesNotExist("{$this->active}/Dep");
        }
    }

    public function testResolveAndActivateAbortsBeforeExecutingAnyResolvableStep()
    {
        // A resolvable 'enable' step precedes an 'unresolvable' one: validate-all-first
        // means NEITHER runs — proves no partial activation when abort is not step-0.
        $this->seedPlugin($this->disabled, 'A', '1.0.0');
        $this->seedPlugin($this->disabled, 'Dep', '1.0.0');
        $plan = [
            ['plugin' => 'A', 'action' => 'enable', 'download' => null, 'min_version' => null],
            ['plugin' => 'Ghost', 'action' => 'unresolvable', 'download' => null, 'min_version' => null],
        ];
        try {
            $this->manager->resolveAndActivate('Dep', 'enable', '', $plan);
            $this->fail('expected ModMenuException');
        } catch (ModMenuException $e) {
            $this->assertDirectoryExists("{$this->disabled}/A", 'resolvable dep A must NOT have been enabled');
            $this->assertDirectoryDoesNotExist("{$this->active}/A");
            $this->assertDirectoryExists("{$this->disabled}/Dep", 'target must NOT have been enabled');
            $this->assertDirectoryDoesNotExist("{$this->active}/Dep");
        }
    }

    // ── conflicts (the model never blocks; the controller asks) ──────────────────────────────────────

    private function installedByName(): array
    {
        $byName = [];
        foreach ($this->manager->listInstalled() as $p) { $byName[$p['name']] = $p; }
        return $byName;
    }

    public function testReadMetaParsesConflictsDefaultEmpty()
    {
        $this->seedPluginWithDeps($this->active, 'Alpha', '1.0.0', [], [], ['Beta']);
        $this->seedPlugin($this->active, 'Gamma', '1.0.0');
        $byName = $this->installedByName();
        $this->assertSame(['Beta'], $byName['Alpha']['conflicts']);
        $this->assertSame([], $byName['Gamma']['conflicts']);
    }

    public function testReadMetaIgnoresMalformedConflicts()
    {
        $this->seedPlugin($this->active, 'Bad', '1.0.0');
        file_put_contents("{$this->active}/Bad/plugin.json", json_encode([
            'name' => 'Bad', 'version' => '1.0.0', 'conflicts' => ['Beta', ['x'], 3, ''],
        ]));
        $this->assertSame(['Beta'], $this->installedByName()['Bad']['conflicts']);

        file_put_contents("{$this->active}/Bad/plugin.json", json_encode([
            'name' => 'Bad', 'version' => '1.0.0', 'conflicts' => 'Beta',
        ]));
        $this->assertSame([], $this->installedByName()['Bad']['conflicts']);
    }

    public function testActiveConflictsIsSymmetric()
    {
        $this->seedPluginWithDeps($this->active, 'Alpha', '1.0.0', [], [], ['Beta']);
        $this->seedPlugin($this->active, 'Beta', '1.0.0');
        $this->seedPlugin($this->active, 'Gamma', '1.0.0');
        $this->assertSame(['Beta'], $this->manager->activeConflicts('Alpha'));
        $this->assertSame(['Alpha'], $this->manager->activeConflicts('Beta'));
        $this->assertSame([], $this->manager->activeConflicts('Gamma'));
    }

    public function testActiveConflictsIgnoresDisabledPlugins()
    {
        $this->seedPluginWithDeps($this->active, 'Alpha', '1.0.0', [], [], ['Beta']);
        $this->seedPlugin($this->disabled, 'Beta', '1.0.0');
        $this->assertSame([], $this->manager->activeConflicts('Alpha'));
        // A disabled plugin still learns which active plugins it would clash with.
        $this->assertSame(['Alpha'], $this->manager->activeConflicts('Beta'));
    }

    public function testActiveConflictsTreatsReplacementsSymmetrically()
    {
        $this->seedPlugin($this->active, 'ShadcnTheme', '1.3.0');
        $this->seedPlugin($this->active, 'Harbor', '2.0.0', ['replaces' => ['ShadcnTheme']]);

        $this->assertSame(['ShadcnTheme'], $this->manager->activeConflicts('Harbor'));
        $this->assertSame(['Harbor'], $this->manager->activeConflicts('ShadcnTheme'));
    }

    public function testActiveConflictsForUninstalledName()
    {
        // Browse: an uninstalled directory entry an active plugin declares a conflict with.
        $this->seedPluginWithDeps($this->active, 'Alpha', '1.0.0', [], [], ['Beta']);
        $this->assertSame(['Alpha'], $this->manager->activeConflicts('Beta'));
    }

    public function testConflictWarning()
    {
        $this->seedPluginWithDeps($this->active, 'Alpha', '1.0.0', [], [], ['Beta', 'Delta']);
        $this->seedPlugin($this->active, 'Beta', '1.0.0');
        $this->seedPlugin($this->active, 'Delta', '1.0.0');
        $this->seedPlugin($this->active, 'Gamma', '1.0.0');
        $this->assertSame('Conflicts with Beta, Delta: disable one.', $this->manager->conflictWarning('Alpha'));
        $this->assertSame('', $this->manager->conflictWarning('Gamma'));
    }

    public function testConflictsNeverBlockEnable()
    {
        $this->seedPluginWithDeps($this->active, 'Alpha', '1.0.0', [], [], ['Beta']);
        $this->seedPlugin($this->disabled, 'Beta', '1.0.0');
        $this->manager->enable('Beta'); // must not throw
        $this->assertDirectoryExists("{$this->active}/Beta");
        $this->assertSame('Conflicts with Alpha: disable one.', $this->manager->conflictWarning('Beta'));
    }

    public function testConflictsNeverBlockForwardCheck()
    {
        $this->seedPluginWithDeps($this->disabled, 'Beta', '1.0.0', [], [], ['Alpha']);
        $this->seedPlugin($this->active, 'Alpha', '1.0.0');
        $check = $this->manager->forwardCheck($this->manager->installedPluginsDeps()['Beta']['requires'], []);
        $this->assertTrue($check['satisfied']);
        $this->assertFalse($check['blocked']);
    }
    // ── staged, verified installs (PluginSwap) ─────────────────────────────

    private function makeZip(string $name, ?string $version, ?string $pluginPhp = null, array $metadata = []): string
    {
        $zipPath = $this->root . '/' . $name . '-' . $version . '-' . uniqid() . '.zip';
        $zip = new ZipArchive();
        $zip->open($zipPath, ZipArchive::CREATE);
        $zip->addFromString("$name/Plugin.php", $pluginPhp ?? "<?php\nnamespace Kanboard\\Plugin\\$name;\n");
        $manifest = ['name' => $name] + ($version === null ? [] : ['version' => $version]) + $metadata;
        $zip->addFromString("$name/plugin.json", json_encode($manifest));
        $zip->close();
        return $zipPath;
    }

    private function seedNamespaced(string $name, string $version): void
    {
        mkdir("{$this->active}/$name", 0777, true);
        file_put_contents("{$this->active}/$name/Plugin.php", "<?php\nnamespace Kanboard\\Plugin\\$name;\n");
        file_put_contents("{$this->active}/$name/plugin.json", json_encode(['name' => $name, 'version' => $version]));
    }

    private function dotDirs(string $prefix): array
    {
        return array_values(array_filter($this->activeEntriesWithoutJournalState(), static fn ($f) => str_starts_with($f, $prefix)));
    }

    public function testNewerModMenuZipInstallsAndKeepsPreviousCopy()
    {
        $this->seedNamespaced('ModMenu', '1.2.1');
        $this->assertFalse($this->manager->isSelfUpdatePending());

        $this->assertSame('ModMenu', $this->manager->installFromFile($this->makeZip('ModMenu', '1.3.0')));

        $this->assertStringContainsString('1.3.0', file_get_contents("{$this->active}/ModMenu/plugin.json"));
        $this->assertDirectoryExists("{$this->active}/.modmenu-previous-ModMenu");
        $this->assertStringContainsString('1.2.1', file_get_contents("{$this->active}/.modmenu-previous-ModMenu/plugin.json"));
        $this->assertTrue($this->manager->isSelfUpdatePending());
        $this->assertSame([], $this->dotDirs('.modmenu-staging-'));
    }

    public function testSameVersionModMenuZipIsRefusedAndInstalledCopyUntouched()
    {
        $this->seedNamespaced('ModMenu', '1.2.1');
        $before = file_get_contents("{$this->active}/ModMenu/Plugin.php");
        try {
            $this->manager->installFromFile($this->makeZip('ModMenu', '1.2.1', "<?php\nnamespace Kanboard\\Plugin\\ModMenu;\n// new\n"));
            $this->fail('expected ModMenuException');
        } catch (ModMenuException $e) {
            $this->assertStringContainsString('not newer', $e->getMessage());
        }
        $this->assertSame($before, file_get_contents("{$this->active}/ModMenu/Plugin.php"));
        $this->assertDirectoryDoesNotExist("{$this->active}/.modmenu-previous-ModMenu");
        $this->assertFalse($this->manager->isSelfUpdatePending());
        $this->assertSame([], $this->dotDirs('.modmenu-staging-'));
    }

    public function testUpdatingNormalPluginLeavesNoPreviousOrStagingDir()
    {
        $this->seedNamespaced('Alpha', '1.0.0');
        $this->assertSame('Alpha', $this->manager->installFromFile($this->makeZip('Alpha', '1.1.0')));
        $this->assertStringContainsString('1.1.0', file_get_contents("{$this->active}/Alpha/plugin.json"));
        $this->assertSame([], $this->dotDirs('.modmenu-'));
    }

    public function testFreshInstallOfNormalPluginLeavesNoSwapDirectories()
    {
        $this->assertSame('Alpha', $this->manager->installFromFile($this->makeZip('Alpha', '1.0.0')));
        $this->assertFileExists("{$this->active}/Alpha/Plugin.php");
        $this->assertSame([], $this->dotDirs('.modmenu-'));
    }

    public function testNormalPluginZipWithSyntaxErrorIsRefusedAndOldVersionStaysIntact()
    {
        $this->seedNamespaced('Alpha', '1.0.0');
        $before = file_get_contents("{$this->active}/Alpha/Plugin.php");
        try {
            $this->manager->installFromFile($this->makeZip('Alpha', '1.1.0', "<?php\nnamespace Kanboard\\Plugin\\Alpha;\nfunction (\n"));
            $this->fail('expected ModMenuException');
        } catch (ModMenuException $e) {
            $this->assertStringContainsString('syntax error', $e->getMessage());
        }
        $this->assertSame($before, file_get_contents("{$this->active}/Alpha/Plugin.php"));
        $this->assertStringContainsString('1.0.0', file_get_contents("{$this->active}/Alpha/plugin.json"));
        $this->assertSame([], $this->dotDirs('.modmenu-'));
    }

    // ── update all ─────────────────────────────────────────────────────────

    /** Give each successful download its own disposable copy of the fixture. */
    private function stubDownloads(array $urlToZipPath): void
    {
        $downloader = $this->createMock(ArchiveDownloader::class);
        $downloader->method('download')->willReturnCallback(function (string $url) use ($urlToZipPath): string {
            if (empty($urlToZipPath[$url])) {
                throw new ModMenuException('Unable to download the plugin archive.');
            }
            $path = tempnam($this->root, 'download-');
            copy($urlToZipPath[$url], $path);
            return $path;
        });
        $this->manager->setArchiveDownloader($downloader);
    }

    public function testPlanDigestUsesOrderedActionsAndIgnoresCatalogPresentationMetadata(): void
    {
        $catalog = [
            'Harbor' => ['download' => 'https://x/harbor.zip'],
            'Foundation' => ['sha256' => str_repeat('a', 64)],
        ];
        $plan = [
            ['plugin' => 'Foundation', 'action' => 'install', 'download' => 'https://x/foundation.zip'],
            ['plugin' => 'ThemeTools', 'action' => 'enable'],
        ];
        $digest = $this->manager->planDigest($plan, 'Harbor', $catalog);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $digest);
        $catalog['Harbor']['description'] = 'New description';
        $this->assertSame($digest, $this->manager->planDigest($plan, 'Harbor', array_reverse($catalog, true)));
        $this->assertNotSame($digest, $this->manager->planDigest(array_reverse($plan), 'Harbor', $catalog));
        $this->assertNotSame($digest, $this->manager->planDigest($plan, 'ThemeTools', $catalog));
        $withConflicts = $this->manager->planDigest($plan, 'Harbor', $catalog, ['Zulu', 'Alpha']);
        $this->assertNotSame($digest, $withConflicts);
        $this->assertSame($withConflicts, $this->manager->planDigest($plan, 'Harbor', $catalog, ['Alpha', 'Zulu']));
        $this->assertNotSame($withConflicts, $this->manager->planDigest($plan, 'Harbor', $catalog, ['Alpha']));
    }

    public function testMigrationCheckBlocksInstallingOrUpdatingModMenu(): void
    {
        $this->seedPlugin($this->active, 'ShadcnTheme', '1.3.0', ['deprecated' => ['superseded_by' => 'Harbor']]);
        $this->seedPlugin($this->disabled, 'Harbor', '2.0.0', [
            'requires' => [['plugin' => 'ModMenu', 'min_version' => '9.0.0']],
        ]);
        $catalog = ['ModMenu' => ['download' => 'https://x/modmenu.zip', 'version' => '9.0.0']];
        $check = $this->manager->migrationCheck('ShadcnTheme', 'Harbor', $catalog);
        $this->assertSame('install', $check['plan'][0]['action']);
        $this->assertTrue($check['blocked']);

        $this->seedPlugin($this->active, 'ModMenu', '1.6.0');
        $check = $this->manager->migrationCheck('ShadcnTheme', 'Harbor', $catalog);
        $this->assertSame('update', $check['plan'][0]['action']);
        $this->assertTrue($check['blocked']);
    }

    public function testMigrateInstallsVersionlessDependency(): void
    {
        $this->seedPlugin($this->active, 'Legacy', '1.0.0', ['deprecated' => ['superseded_by' => 'Successor']]);
        $this->seedPlugin($this->disabled, 'Successor', '2.0.0', ['requires' => [['plugin' => 'Bridge']]]);
        $this->seedPlugin($this->active, 'Foundation', '1.0.0');
        $foundation = $this->makeZip('Foundation', null);
        $bridge = $this->makeZip('Bridge', '1.0.0', null, ['requires' => [['plugin' => 'Foundation']]]);
        $this->stubDownloads(['https://x/foundation.zip' => $foundation, 'https://x/bridge.zip' => $bridge]);
        // The catalog requests a transitive update while the installed Bridge needs only Foundation's presence.
        $catalog = [
            'Bridge' => [
                'download' => 'https://x/bridge.zip', 'version' => '1.0.0', 'sha256' => hash_file('sha256', $bridge),
                'requires' => [['plugin' => 'Foundation', 'min_version' => '2.0.0']],
            ],
            'Foundation' => ['download' => 'https://x/foundation.zip', 'version' => '2.0.0', 'sha256' => hash_file('sha256', $foundation)],
        ];

        $this->assertSame('Successor', $this->manager->migrate('Legacy', $catalog, true));
        $this->assertSame('unknown', $this->manager->installedMap()['Foundation']['version']);
        $this->assertDirectoryDoesNotExist($this->active . '/.modmenu-previous-Foundation');
        $this->assertSame([], OperationJournal::pending($this->recoveryJournalDir()));
    }

    public function testMigrateInstallsExpectedArchiveBeforeResolvingDependenciesAndSwitching()
    {
        $this->seedPlugin($this->active, 'ShadcnTheme', '1.3.0', ['deprecated' => ['superseded_by' => 'Harbor']]);
        $this->seedPlugin($this->disabled, 'Foundation', '1.0.0');
        $url = 'https://x/harbor.zip';
        $metadata = ['requires' => [['plugin' => 'Foundation']]];
        $zip = $this->makeZip('Harbor', '2.0.0', null, $metadata);
        $events = [];
        $downloader = $this->createMock(ArchiveDownloader::class);
        $downloader->expects($this->once())->method('download')->with($url)->willReturnCallback(function () use ($zip, &$events) {
            $events[] = 'download Harbor';
            $this->assertFileExists($this->active . '/ShadcnTheme/Plugin.php');
            return $zip;
        });
        $manager = $this->getMockBuilder(MigrationTestPluginManager::class)->setConstructorArgs([$this->container])
            ->onlyMethods(['assertMigrationConflicts', 'uninstall'])->getMock();
        $manager->setDirectories($this->active, $this->disabled)->setArchiveDownloader($downloader);
        $manager->expects($this->never())->method('uninstall');
        $manager->method('assertMigrationConflicts')->willReturnCallback(function ($old, $successor, $catalog) use (&$events) {
            $events[] = 'check conflicts';
            $this->manager->assertMigrationConflicts($old, $successor, $catalog);
        });
        $manager->beforeDisable = function ($name, $replacement) use (&$events) {
            $events[] = 'disable ' . $name;
            $this->assertSame('Harbor', $replacement);
            $this->assertFileExists($this->active . '/Foundation/Plugin.php');
        };
        $manager->beforeEnable = function ($name) use (&$events) {
            $events[] = 'enable ' . $name;
            $this->assertFileExists($this->disabled . '/Harbor/Plugin.php');
        };

        $catalog = ['Harbor' => ['download' => $url, 'sha256' => hash_file('sha256', $zip)] + $metadata];
        $this->assertSame('Harbor', $manager->migrate('ShadcnTheme', $catalog, true));
        $this->assertSame('check conflicts', $events[0]);
        $this->assertSame(['download Harbor', 'enable Foundation', 'disable ShadcnTheme', 'enable Harbor'],
            array_values(array_diff($events, ['check conflicts'])));
        $this->assertFileExists($this->active . '/Harbor/Plugin.php');
        $this->assertFileExists($this->disabled . '/ShadcnTheme/Plugin.php');
    }

    /** @dataProvider migrationJournalSteps */
    #[\PHPUnit\Framework\Attributes\DataProvider('migrationJournalSteps')]
    public function testRecordIsWrittenBeforeEachStep(string $requirementAction, array $expectedOps): void
    {
        $dir = $this->recoveryJournalDir();
        $this->seedPlugin($this->active, 'ShadcnTheme', '1.3.0', ['deprecated' => ['superseded_by' => 'Harbor']]);

        $requires = [];
        $archives = [];
        if ($requirementAction === 'enable') {
            $this->seedPlugin($this->disabled, 'Foundation', '1.0.0');
            $requires = [['plugin' => 'Foundation']];
        } elseif ($requirementAction === 'update') {
            $this->seedPlugin($this->active, 'Foundation', '1.0.0');
            $requires = [['plugin' => 'Foundation', 'min_version' => '2.0.0']];
            $archives['Foundation'] = $this->makeZip('Foundation', '2.0.0');
        } else {
            rmdir($this->disabled);
        }
        $archives['Harbor'] = $this->makeZip('Harbor', '2.0.0', null, ['requires' => $requires]);
        foreach ($archives as $name => $zip) {
            $catalog[$name] = ['download' => "https://x/$name.zip", 'version' => '2.0.0', 'sha256' => hash_file('sha256', $zip)];
        }
        $catalog['Harbor']['requires'] = $requires;
        $downloader = $this->createMock(ArchiveDownloader::class);
        $downloader->method('download')->willReturnCallback(fn ($url) => $archives[basename($url, '.zip')]);
        $manager = (new MigrationTestPluginManager($this->container))
            ->setDirectories($this->active, $this->disabled)->setArchiveDownloader($downloader);

        $locks = $requires === [] ? ['ShadcnTheme', 'Harbor'] : ['ShadcnTheme', 'Harbor', 'Foundation'];
        $paths = ['active' => $this->active, 'disabled' => $this->disabled];
        $recorded = [];
        $manager->onJournalRecorded = function (array $step) use ($dir, $locks, $paths, $manager, $requirementAction, &$recorded): void {
            $ids = OperationJournal::pending($dir);
            $this->assertCount(1, $ids);
            $journal = OperationJournal::load($dir, $ids[0], $this->journalKeyFile());
            $this->assertEqualsCanonicalizing($locks, $journal->locks);
            $recorded[] = $step;
            $this->assertSame($recorded, $journal->steps());

            switch ($step['op']) {
                case 'rmdir_if_empty':
                    $this->assertDirectoryDoesNotExist($paths[$step['role']]);
                    break;
                case 'remove_copy':
                    $this->assertSame('disabled', $step['role']);
                    $this->assertFalse($step['activated']);
                    $this->assertMatchesRegularExpression('/\A[0-9a-f]{16}\z/', $step['aside'] ?? '');
                    $this->assertDirectoryDoesNotExist($paths[$step['role']] . '/' . $step['name']);
                    break;
                case 'move':
                    $this->assertMatchesRegularExpression('/\A[0-9a-f]{16}\z/', $step['aside'] ?? '');
                    $this->assertDirectoryDoesNotExist($paths[$step['from']] . '/' . $step['name']);
                    $this->assertDirectoryExists($paths[$step['to']] . '/' . $step['name']);
                    break;
                case 'restore_previous':
                case 'finalize':
                    $this->assertDirectoryDoesNotExist($paths['active'] . '/.modmenu-previous-' . $step['name']);
                    $this->assertSame('1.0.0', $manager->installedMap()[$step['name']]['version']);
                    break;
                case 'commit':
                    $this->assertSame('active', $manager->installedMap()['Harbor']['status']);
                    $this->assertSame('disabled', $manager->installedMap()['ShadcnTheme']['status']);
                    if ($requirementAction === 'update') {
                        $this->assertSame('2.0.0', $manager->installedMap()['Foundation']['version']);
                        $this->assertDirectoryExists($paths['active'] . '/.modmenu-previous-Foundation');
                    }
                    break;
            }
        };

        $this->assertSame('Harbor', $manager->migrate('ShadcnTheme', $catalog, true));
        $this->assertSame($expectedOps, array_map(static fn (array $step) => [$step['op'], $step['name'] ?? null], $recorded));
    }

    public static function migrationJournalSteps(): iterable
    {
        $install = ['remove_copy', 'Harbor'];
        $switch = [['move', 'ShadcnTheme'], ['move', 'Harbor'], ['commit', null]];
        yield 'enable requirement' => ['enable', [$install, ['move', 'Foundation'], ...$switch]];
        yield 'update requirement' => ['update', [$install, ['restore_previous', 'Foundation'], ['finalize', 'Foundation'], ...$switch]];
        yield 'missing disabled directory' => ['none', [['rmdir_if_empty', null], $install, ...$switch]];
    }

    /** @dataProvider interruptedSteps */
    public function testRecoveryUndoesEachStepFromEitherState(string $op, bool $done, string $copyRole = 'disabled'): void
    {
        $dir = $this->recoveryJournalDir();
        $previous = '.modmenu-previous-Alpha';
        $step = ['op' => $op] + match ($op) {
            'rmdir_if_empty' => ['role' => 'disabled'],
            'remove_copy' => ['name' => 'Alpha', 'role' => 'disabled', 'activated' => false, 'aside' => '0123456789abcdef'],
            'restore_previous' => ['name' => 'Alpha', 'parked' => '0123456789abcdef'],
            'move' => ['name' => 'Alpha', 'from' => 'disabled', 'to' => 'active', 'aside' => '0123456789abcdef'],
            'finalize' => ['name' => 'Alpha', 'copy' => str_repeat('a', 64)],
        };

        // Include the gap after activation and before remove_copy is updated.
        if ($op === 'remove_copy' && $done) {
            $this->seedPlugin($copyRole === 'active' ? $this->active : $this->disabled, 'Alpha', '2.0.0');
        } elseif ($op === 'move' || $op === 'restore_previous' || $op === 'finalize') {
            $original = $op === 'move' && $done ? $this->disabled : $this->active;
            $this->seedPlugin($original, 'Alpha', $op === 'restore_previous' && $done ? '2.0.0' : '1.0.0');
            if ($done && ($op === 'restore_previous' || $op === 'finalize')) {
                $this->seedPlugin($this->active, $previous, '1.0.0');
            }
        } elseif ($op === 'rmdir_if_empty' && ! $done) {
            rmdir($this->disabled);
        }

        OperationJournal::begin($dir, ['Alpha'], $this->journalKeyFile())->record($step);

        $this->assertSame(['An interrupted ModMenu change was rolled back: Alpha.'], $this->manager->recoverInterrupted($recovery));
        $changesActive = match ($op) {
            'move', 'restore_previous' => $done,
            'remove_copy' => $done && $copyRole === 'active',
            default => false,
        };
        $this->assertSame($changesActive, $recovery['changed']);
        $this->assertSame([], OperationJournal::pending($dir));
        $this->assertDirectoryDoesNotExist($this->disabled . '/Alpha');
        if ($op === 'move' || $op === 'restore_previous' || $op === 'finalize') {
            $this->assertSame('1.0.0', $this->manager->installedMap()['Alpha']['version']);
            $this->assertSame('active', $this->manager->installedMap()['Alpha']['status']);
            $this->assertSame($op === 'finalize' && $done, is_dir($this->active . '/' . $previous));
        } else {
            $this->assertDirectoryDoesNotExist($this->active . '/Alpha');
        }
        $this->assertSame($op !== 'rmdir_if_empty', is_dir($this->disabled));
    }

    public static function interruptedSteps(): iterable
    {
        foreach (['rmdir_if_empty', 'remove_copy', 'restore_previous', 'move', 'finalize'] as $op) {
            yield "$op pending" => [$op, false];
            yield "$op applied" => [$op, true];
        }
        yield 'remove_copy activated before recording' => ['remove_copy', true, 'active'];
    }

    public function testRecoveryReportsFolderChangeWhenStepUsesDifferentCaseThanLock(): void
    {
        $dir = $this->recoveryJournalDir();
        $this->seedPlugin($this->disabled, 'Alpha', '1.0.0');
        OperationJournal::begin($dir, ['alpha'], $this->journalKeyFile())
            ->record(['op' => 'move', 'name' => 'Alpha', 'from' => 'disabled', 'to' => 'active', 'aside' => '0123456789abcdef']);

        $this->manager->recoverInterrupted($recovery);

        $this->assertDirectoryExists($this->active . '/Alpha');
        $this->assertTrue($recovery['changed']);
    }

    private function journalKeyFile(): string
    {
        return $this->active . '/' . OperationJournal::KEY_FILE;
    }

    private function activeEntriesWithoutJournalState(): array
    {
        return array_values(array_diff(scandir($this->active), [OperationJournal::KEY_FILE, OperationJournal::STATE_DIR]));
    }

    private function recoveryJournalDir(): string
    {
        return OperationJournal::journalDir($this->journalKeyFile());
    }

    private function journalInterruptedMove(): string
    {
        $dir = $this->recoveryJournalDir();
        $this->seedPlugin($this->disabled, 'Alpha', '1.0.0');
        OperationJournal::begin($dir, ['Alpha', 'Beta'], $this->journalKeyFile())
            ->record(['op' => 'move', 'name' => 'Alpha', 'from' => 'disabled', 'to' => 'active', 'aside' => '0123456789abcdef']);
        return $dir;
    }

    public function testPendingV3JournalIsImportedAndRecovered(): void
    {
        mkdir($this->recoveryJournalDir(), 0700, true);
        $this->assertLegacyMoveIsRecovered();
    }

    /** @dataProvider idleRecoveryDirectories */
    #[\PHPUnit\Framework\Attributes\DataProvider('idleRecoveryDirectories')]
    public function testIdleRecoveryLeavesPluginsDirectoryUntouched(string $directory): void
    {
        $this->seedPlugin($this->active, 'Alpha', '1.0.0');
        $journalDir = match ($directory) {
            'legacy' => $this->legacyJournalDir(),
            'current' => $this->recoveryJournalDir(),
            default => null,
        };
        if ($journalDir !== null) {
            mkdir($journalDir, 0700, true);
        }
        $entries = scandir($this->active);
        $stateDir = dirname($this->recoveryJournalDir());
        $stateEntries = is_dir($stateDir) ? scandir($stateDir) : null;

        $this->assertSame([], $this->manager->recoverInterrupted($recovery));
        $this->assertSame(['status' => 'complete', 'journals' => [], 'folders' => [], 'changed' => false, 'cleanup_failed' => []], $recovery);
        $this->assertSame($entries, scandir($this->active));
        $this->assertSame($stateEntries, is_dir($stateDir) ? scandir($stateDir) : null);
    }

    public static function idleRecoveryDirectories(): iterable
    {
        yield 'fresh install' => ['none'];
        yield 'empty legacy directory' => ['legacy'];
        yield 'empty current directory' => ['current'];
    }

    public function testImportRunsWithoutStateFolder(): void
    {
        $this->assertDirectoryDoesNotExist(dirname($this->recoveryJournalDir()));
        $this->assertLegacyMoveIsRecovered();
    }

    private function assertLegacyMoveIsRecovered(): void
    {
        $legacyDir = $this->legacyJournalDir();
        $this->seedPlugin($this->disabled, 'Alpha', '1.0.0');
        OperationJournalV3::begin($legacyDir, ['Alpha'], $this->journalKeyFile())
            ->record(['op' => 'move', 'name' => 'Alpha', 'from' => 'disabled', 'to' => 'active', 'aside' => '0123456789abcdef']);
        [$id] = OperationJournalV3::pending($legacyDir);

        $this->assertSame(['An interrupted ModMenu change was rolled back: Alpha.'], $this->manager->recoverInterrupted());
        $this->assertDirectoryExists($this->active . '/Alpha');
        $this->assertDirectoryDoesNotExist($this->disabled . '/Alpha');
        $this->assertLegacyJournalRetired($legacyDir, $id);
    }

    public function testImportIsIdempotentAfterCrash(): void
    {
        $legacyDir = $this->legacyJournalDir();
        $this->seedPlugin($this->disabled, 'Alpha', '1.0.0');
        $this->seedPlugin($this->disabled, 'Beta', '1.0.0');
        $original = ['op' => 'move', 'name' => 'Alpha', 'from' => 'disabled', 'to' => 'active', 'aside' => '0123456789abcdef'];
        $legacy = OperationJournalV3::begin($legacyDir, ['Alpha', 'Beta'], $this->journalKeyFile());
        $legacy->record(['name' => 'Beta'] + $original);
        [$id] = OperationJournalV3::pending($legacyDir);
        $path = $legacyDir . '/' . $id . '.json';
        $older = file_get_contents($path);
        $legacy->update(0, $original);
        OperationJournal::adopt($this->recoveryJournalDir(), $id, ['Alpha', 'Beta'], [$original], $this->journalKeyFile());
        file_put_contents($path, $older);

        $manager = new class ($this->container) extends PluginManager {
            public array $moves = [];

            protected function renameDir(string $from, string $to): bool
            {
                $this->moves[] = [$from, $to];
                return parent::renameDir($from, $to);
            }
        };
        $manager->setDirectories($this->active, $this->disabled);
        $this->assertSame(['An interrupted ModMenu change was rolled back: Alpha, Beta.'], $manager->recoverInterrupted());
        $this->assertSame([], $manager->recoverInterrupted());
        $this->assertSame([[$this->disabled . '/Alpha', $this->active . '/Alpha']], $manager->moves);
        $this->assertDirectoryExists($this->disabled . '/Beta');
        $this->assertLegacyJournalRetired($legacyDir, $id);
    }

    public function testImportResumesAfterMarkerWasTombstoned(): void
    {
        $legacyDir = $this->legacyJournalDir();
        $this->seedPlugin($this->disabled, 'Alpha', '1.0.0');
        $step = ['op' => 'move', 'name' => 'Alpha', 'from' => 'disabled', 'to' => 'active', 'aside' => '0123456789abcdef'];
        OperationJournalV3::begin($legacyDir, ['Alpha'], $this->journalKeyFile())->record($step);
        [$id] = OperationJournalV3::pending($legacyDir);
        OperationJournal::adopt($this->recoveryJournalDir(), $id, ['Alpha'], [$step], $this->journalKeyFile());
        file_put_contents($this->active . '/.modmenu-journal-open-' . $id . '.php', "<?php exit; ?>\n" . str_repeat('x', 32));

        $this->assertSame(['An interrupted ModMenu change was rolled back: Alpha.'], $this->manager->recoverInterrupted());
        $this->assertDirectoryExists($this->active . '/Alpha');
        $this->assertLegacyJournalRetired($legacyDir, $id);
    }

    public function testDamagedV4AtImportedIdIsStuckNotSilent(): void
    {
        $dir = $this->journalInterruptedMove();
        $legacyDir = $this->legacyJournalDir();
        OperationJournalV3::begin($legacyDir, ['Beta'], $this->journalKeyFile());
        [$id] = OperationJournalV3::pending($legacyDir);
        $path = $dir . '/' . $id . '.php';
        file_put_contents($path, "<?php exit; ?>\n{");
        chmod($path, 0600);

        $messages = $this->manager->recoverInterrupted($recovery);

        $message = "ModMenu couldn't set aside the damaged journal $id. Move .modmenu-state/journal/$id.php out of the plugins folder, then reload.";
        $this->assertSame('damaged_stuck', $recovery['journals'][$id]['outcome'] ?? null);
        $this->assertSame('blocked', $recovery['status']);
        $this->assertContains(htmlspecialchars($message), $messages);
        $this->assertContains('An interrupted ModMenu change was rolled back: Alpha, Beta.', $messages);
        $this->assertSame([$id], OperationJournal::pending($dir));
        $this->assertFileExists($legacyDir . '/' . $id . '.json');
        $this->assertFileExists($this->active . '/.modmenu-journal-open-' . $id . '.php');
    }

    public function testMarkerlessV3JsonIsQuarantinedThroughRecovery(): void
    {
        $legacyDir = $this->legacyJournalDir();
        $this->seedPlugin($this->disabled, 'Alpha', '1.0.0');
        OperationJournalV3::begin($legacyDir, ['Alpha'], $this->journalKeyFile())
            ->record(['op' => 'move', 'name' => 'Alpha', 'from' => 'disabled', 'to' => 'active', 'aside' => '0123456789abcdef']);
        [$id] = OperationJournalV3::pending($legacyDir);
        unlink($this->active . '/.modmenu-journal-open-' . $id . '.php');
        $this->assertDirectoryDoesNotExist(dirname($this->recoveryJournalDir()));

        $this->assertSame(['A damaged ModMenu journal was set aside: ' . $id], $this->manager->recoverInterrupted($recovery));
        $this->assertSame('damaged', $recovery['journals'][$id]['outcome'] ?? null);
        $this->assertSame('complete', $recovery['status']);
        $this->assertFileDoesNotExist($legacyDir . '/' . $id . '.json');
        $this->assertFileExists($legacyDir . '/' . $id . '.invalid');
        $this->assertDirectoryExists($this->disabled . '/Alpha');
        $this->assertDirectoryDoesNotExist($this->active . '/Alpha');
    }

    /** @dataProvider unsafeJournalFolders */
    #[\PHPUnit\Framework\Attributes\DataProvider('unsafeJournalFolders')]
    public function testUnsafeJournalFolderNamesItsPath(string $role, bool $symlink): void
    {
        [$path, $relative] = match ($role) {
            'legacy' => [$this->legacyJournalDir(), 'state/journal'],
            'state' => [dirname($this->recoveryJournalDir()), '.modmenu-state'],
            'journal' => [$this->recoveryJournalDir(), '.modmenu-state/journal'],
        };
        if ($role === 'journal') {
            mkdir(dirname($path), 0700);
        }
        mkdir($path, $symlink ? 0700 : 0755);
        if ($symlink) {
            rename($path, $path . '-original');
            symlink($path . '-original', $path);
        }
        try {
            $messages = $this->manager->recoverInterrupted($recovery);
            $base = $role === 'legacy' ? 'data' : 'plugins';
            $expected = htmlspecialchars("ModMenu couldn't use $relative in the $base folder. Check that it is owned by the web server user and has private permissions, then reload.");
            $this->assertSame('blocked', $recovery['status']);
            $this->assertSame([$expected], $messages);
            $this->assertSame([], $recovery['journals']);
            $this->assertSame([$relative => $expected], $recovery['folders']);
        } finally {
            if ($symlink) {
                unlink($path);
            }
        }
    }

    public function testJournalFolderBecomesUnsafeDuringRecovery(): void
    {
        $dir = $this->journalInterruptedMove();
        [$id] = OperationJournal::pending($dir);
        $manager = new class ($this->container) extends PluginManager {
            protected function pendingRecoveryLocks(string $dir, string $keyFile, string $id): ?array
            {
                chmod($dir, 0755);
                try {
                    return parent::pendingRecoveryLocks($dir, $keyFile, $id);
                } finally {
                    chmod($dir, 0700);
                }
            }
        };
        $manager->setDirectories($this->active, $this->disabled);

        $messages = $manager->recoverInterrupted($recovery);

        $path = '.modmenu-state/journal';
        $expected = htmlspecialchars("ModMenu couldn't use $path in the plugins folder. Check that it is owned by the web server user and has private permissions, then reload.");
        $this->assertSame([$expected], $messages);
        $this->assertSame('blocked', $recovery['status']);
        $this->assertSame([$path => $expected], $recovery['folders']);
        $this->assertSame([], $recovery['journals']);
        $this->assertSame([$id], OperationJournal::pending($dir));
        $this->assertDirectoryExists($this->disabled . '/Alpha');
        $this->assertDirectoryDoesNotExist($this->active . '/Alpha');
    }

    public static function unsafeJournalFolders(): iterable
    {
        foreach (['legacy', 'state', 'journal'] as $role) {
            yield "$role with open permissions" => [$role, false];
            yield "$role as symlink" => [$role, true];
        }
    }

    public function testV3MarkerPathDirectoryIsReportedStuck(): void
    {
        $legacyDir = $this->legacyJournalDir();
        OperationJournalV3::begin($legacyDir, ['Alpha'], $this->journalKeyFile());
        [$id] = OperationJournalV3::pending($legacyDir);
        $marker = $this->active . '/.modmenu-journal-open-' . $id . '.php';
        unlink($marker);
        mkdir($marker, 0700);

        $messages = $this->manager->recoverInterrupted($recovery);

        $this->assertSame('blocked', $recovery['status']);
        $this->assertSame('damaged_stuck', $recovery['journals'][$id]['outcome']);
        $this->assertSame([htmlspecialchars("ModMenu couldn't set aside the damaged journal $id. Move " . basename($marker) . ' out of the plugins folder, then reload.')], $messages);
        $this->assertDirectoryExists($marker);
        $this->assertFileExists($legacyDir . '/' . $id . '.json');
        $this->assertSame([], OperationJournal::pending($this->recoveryJournalDir()));
    }

    public function testImportedLegacyRemoveCopyRollsBack(): void
    {
        $legacyDir = $this->legacyJournalDir();
        $this->seedPlugin($this->active, 'Alpha', '2.0.0');
        $legacy = OperationJournalV3::begin($legacyDir, ['Alpha'], $this->journalKeyFile());
        $legacy->record(['op' => 'remove_copy', 'name' => 'Alpha', 'role' => 'disabled', 'activated' => true]);
        [$id] = OperationJournalV3::pending($legacyDir);

        $manager = $this->getMockBuilder(PluginManager::class)->setConstructorArgs([$this->container])
            ->onlyMethods(['renameDir'])->getMock();
        $manager->setDirectories($this->active, $this->disabled);
        $source = $this->active . '/Alpha';
        $destination = $this->disabled . '/Alpha';
        $manager->expects($this->exactly(2))->method('renameDir')->willReturnCallback(
            function (string $from, string $to) use ($source, $destination): bool {
                $this->assertSame($source, $from);
                if ($to === $destination) {
                    return false;
                }
                $this->assertSame($this->active, dirname($to));
                $this->assertMatchesRegularExpression('/\A\.modmenu-move-[0-9a-f]{16}\z/', basename($to));
                return rename($from, $to);
            }
        );

        $manager->recoverInterrupted($recovery);
        $this->assertSame('rolled_back', $recovery['journals'][$id]['outcome']);
        $this->assertDirectoryDoesNotExist($source);
        $this->assertDirectoryDoesNotExist($destination);
        $this->assertSame([], glob($this->active . '/.modmenu-move-*'));
        $this->assertLegacyJournalRetired($legacyDir, $id);
    }

    /** @dataProvider legacyFinalizeVersions */
    public function testImportedLegacyFinalizeUsesVersion(string $version, string $outcome): void
    {
        $legacyDir = $this->legacyJournalDir();
        $this->seedPlugin($this->active, 'Alpha', $version);
        $this->seedPlugin($this->active, '.modmenu-previous-Alpha', '1.0.0');
        $legacy = OperationJournalV3::begin($legacyDir, ['Alpha'], $this->journalKeyFile());
        $legacy->record(['op' => 'finalize', 'name' => 'Alpha', 'version' => '2.0.0']);
        $legacy->record(['op' => 'commit']);
        [$id] = OperationJournalV3::pending($legacyDir);

        $this->manager->recoverInterrupted($recovery);
        $this->assertSame($outcome, $recovery['journals'][$id]['outcome']);
        $this->assertSame($outcome === 'cleanup_pending', is_dir($this->active . '/.modmenu-previous-Alpha'));
        $this->assertSame($version, $this->manager->installedMap()['Alpha']['version']);
        $this->assertLegacyJournalRetired($legacyDir, $id, $outcome === 'cleanup_pending' ? [$id] : []);
    }

    public static function legacyFinalizeVersions(): iterable
    {
        yield 'same version' => ['2.0.0', 'finished'];
        yield 'different version' => ['3.0.0', 'cleanup_pending'];
    }

    private function legacyJournalDir(): string
    {
        mkdir(PrivateState::defaultDir($this->container), 0700);
        return OperationJournalV3::defaultDir($this->container);
    }

    private function assertLegacyJournalRetired(string $legacyDir, string $id, array $pending = []): void
    {
        $this->assertFileDoesNotExist($this->active . '/.modmenu-journal-open-' . $id . '.php');
        $this->assertFileDoesNotExist($legacyDir . '/' . $id . '.json');
        $this->assertSame([], glob($legacyDir . '/*'));
        $this->assertSame($pending, OperationJournal::pending($this->recoveryJournalDir()));
    }

    public function testRemoveCopyUndoParksUnderRecordedAside(): void
    {
        $dir = $this->recoveryJournalDir();
        $aside = '0123456789abcdef';
        $source = $this->active . '/Alpha';
        $destination = $this->disabled . '/Alpha';
        $parked = $this->active . '/.modmenu-move-' . $aside;
        $this->seedPlugin($this->active, 'Alpha', '2.0.0');
        OperationJournal::begin($dir, ['Alpha'], $this->journalKeyFile())->record(
            ['op' => 'remove_copy', 'name' => 'Alpha', 'role' => 'disabled', 'activated' => true, 'aside' => $aside]
        );
        [$id] = OperationJournal::pending($dir);

        $manager = $this->getMockBuilder(PluginManager::class)->setConstructorArgs([$this->container])
            ->onlyMethods(['renameDir'])->getMock();
        $manager->setDirectories($this->active, $this->disabled);
        $manager->expects($this->exactly(2))->method('renameDir')->willReturnCallback(
            function (string $from, string $to) use ($source, $destination, $parked): bool {
                $this->assertSame($source, $from);
                if ($to === $destination) {
                    return false;
                }
                $this->assertSame($parked, $to);
                return rename($from, $to);
            }
        );

        $manager->recoverInterrupted($recovery);
        $this->assertSame('rolled_back', $recovery['journals'][$id]['outcome']);
        $this->assertDirectoryDoesNotExist($source);
        $this->assertDirectoryDoesNotExist($destination);
        $this->assertDirectoryDoesNotExist($parked);
    }

    /** @dataProvider removeCopyPublishStates */
    #[\PHPUnit\Framework\Attributes\DataProvider('removeCopyPublishStates')]
    public function testRecordedAsideIsRemovedOnlyAfterPublish(bool $published): void
    {
        $dir = $this->recoveryJournalDir();
        $aside = '0123456789abcdef';
        $parked = $this->active . '/.modmenu-move-' . $aside;
        $unrecorded = $this->active . '/.modmenu-move-fedcba9876543210';
        $destination = $this->disabled . '/Alpha';
        $this->seedPlugin($this->active, basename($unrecorded), '1.0.0');
        if ($published) {
            mkdir($parked); // Cleanup can already have removed part of the parked tree.
            $this->seedPlugin($this->disabled, 'Alpha', '2.0.0');
        } else {
            $this->seedPlugin($this->active, basename($parked), '2.0.0');
            file_put_contents($parked . '/parked-only', 'original');
        }
        OperationJournal::begin($dir, ['Alpha'], $this->journalKeyFile())->record(
            ['op' => 'remove_copy', 'name' => 'Alpha', 'role' => 'disabled', 'activated' => true, 'aside' => $aside]
        );
        [$id] = OperationJournal::pending($dir);

        if (! $published) {
            // An obstructed publish must leave the only intact copy parked for a retry.
            file_put_contents($destination, 'obstruction');
            $this->manager->recoverInterrupted($recovery);
            $this->assertSame('rollback_blocked', $recovery['journals'][$id]['outcome']);
            $this->assertSame('original', file_get_contents($parked . '/parked-only'));
            $this->assertSame('obstruction', file_get_contents($destination));
            unlink($destination);
        }

        $manager = $this->getMockBuilder(PluginManager::class)->setConstructorArgs([$this->container])
            ->onlyMethods(['removeTree'])->getMock();
        $manager->setDirectories($this->active, $this->disabled);
        $manager->method('removeTree')->willReturnCallback(
            function (string $path) use ($published, $parked, $destination): bool {
                if ($path === $parked || $path === $destination) {
                    $this->assertFileExists($destination . '/plugin.json');
                    if (! $published) {
                        $this->assertSame('original', file_get_contents($destination . '/parked-only'));
                    }
                }
                $this->rrmdir($path);
                return true;
            }
        );

        $manager->recoverInterrupted($recovery);
        $this->assertSame('rolled_back', $recovery['journals'][$id]['outcome']);
        $this->assertSame([], OperationJournal::pending($dir));
        $this->assertDirectoryDoesNotExist($destination);
        $this->assertDirectoryDoesNotExist($parked);
        $this->assertFileExists($unrecorded . '/plugin.json');
    }

    public static function removeCopyPublishStates(): iterable
    {
        yield 'before publishing' => [false];
        yield 'after publishing' => [true];
    }

    /** @dataProvider migrationMoveDirections */
    #[\PHPUnit\Framework\Attributes\DataProvider('migrationMoveDirections')]
    public function testMigrationRecoversSourceParkedUnderJournalledId(string $name, string $fromRole, string $toRole): void
    {
        $dir = $this->recoveryJournalDir();
        $this->seedPlugin($this->active, 'ShadcnTheme', '1.3.0', ['deprecated' => ['superseded_by' => 'Harbor']]);
        $this->seedPlugin($this->disabled, 'Harbor', '2.0.0', ['requires' => [['plugin' => 'Foundation']]]);
        $this->seedPlugin($this->disabled, 'Foundation', '1.0.0');
        $paths = ['active' => $this->active, 'disabled' => $this->disabled];
        $from = $paths[$fromRole] . '/' . $name;
        $to = $paths[$toRole] . '/' . $name;
        $parkingPrefix = $paths[$fromRole] . '/.modmenu-move-';
        $parked = null;
        $manager = $this->getMockBuilder(PluginManager::class)->setConstructorArgs([$this->container])
            ->onlyMethods(['renameDir'])->getMock();
        $manager->setDirectories($this->active, $this->disabled);
        $manager->method('renameDir')->willReturnCallback(
            function (string $src, string $dst) use ($from, $to, $parkingPrefix, &$parked): bool {
                if ($src === $from && $dst === $to) {
                    return false; // Force the cross-filesystem copy path.
                }
                if ($src === $from && str_starts_with($dst, $parkingPrefix)) {
                    $this->assertTrue(rename($src, $dst));
                    $parked = $dst;
                    throw new RuntimeException('Interrupted after parking the source');
                }
                // Leave the interrupted step on disk for a fresh manager to recover.
                return $src !== $parked && rename($src, $dst);
            }
        );

        try {
            $manager->migrate('ShadcnTheme', [], true);
            $this->fail('Migration continued after parking the source.');
        } catch (ModMenuException $e) {
            $this->assertStringContainsString('Interrupted after parking the source', $e->getMessage());
        }

        $ids = OperationJournal::pending($dir);
        $this->assertCount(1, $ids);
        $journal = OperationJournal::load($dir, $ids[0], $this->journalKeyFile());
        $steps = $journal->steps();
        $step = $steps[array_key_last($steps)];
        $this->assertSame(['move', $name, $toRole, $fromRole], [$step['op'], $step['name'], $step['from'], $step['to']]);
        $this->assertSame($parkingPrefix . $step['aside'], $parked);
        $this->assertDirectoryExists($parked);
        $this->assertDirectoryDoesNotExist($from);
        $this->assertDirectoryDoesNotExist($to);

        $this->assertSame(
            ['An interrupted ModMenu change was rolled back: ShadcnTheme, Harbor, Foundation.'],
            $this->manager->recoverInterrupted()
        );
        $this->assertDirectoryExists($from);
        $this->assertDirectoryDoesNotExist($to);
        $this->assertDirectoryDoesNotExist($parked);
        $this->assertSame([], OperationJournal::pending($dir));
    }

    public static function migrationMoveDirections(): iterable
    {
        yield 'disable the old plugin' => ['ShadcnTheme', 'active', 'disabled'];
        yield 'enable a requirement' => ['Foundation', 'disabled', 'active'];
    }

    /** @dataProvider interruptedCrossFilesystemMoves */
    #[\PHPUnit\Framework\Attributes\DataProvider('interruptedCrossFilesystemMoves')]
    public function testRecoveryRestoresInterruptedCrossFilesystemMove(string $asideRole, ?string $publishedRole): void
    {
        $dir = $this->recoveryJournalDir();
        $paths = ['active' => $this->active, 'disabled' => $this->disabled];
        $aside = '0123456789abcdef';
        $asideName = '.modmenu-move-' . $aside;
        $this->seedPlugin($paths[$asideRole], $asideName, $publishedRole === null ? '1.0.0' : '0.0.0');
        if ($publishedRole !== null) {
            $this->seedPlugin($paths[$publishedRole], 'Alpha', '1.0.0');
        }
        OperationJournal::begin($dir, ['Alpha'], $this->journalKeyFile())
            ->record(['op' => 'move', 'name' => 'Alpha', 'from' => 'disabled', 'to' => 'active', 'aside' => $aside]);

        $this->assertSame(['An interrupted ModMenu change was rolled back: Alpha.'], $this->manager->recoverInterrupted());
        $this->assertSame('1.0.0', $this->manager->installedMap()['Alpha']['version']);
        $this->assertDirectoryExists($this->active . '/Alpha');
        $this->assertDirectoryDoesNotExist($this->disabled . '/Alpha');
        $this->assertDirectoryDoesNotExist($paths[$asideRole] . '/' . $asideName);
        $this->assertSame([], OperationJournal::pending($dir));
    }

    public static function interruptedCrossFilesystemMoves(): iterable
    {
        yield 'parked during forward move' => ['active', null];
        yield 'parked during undo' => ['disabled', null];
        yield 'published during forward move' => ['active', 'disabled'];
        yield 'published during undo' => ['disabled', 'active'];
    }

    /** @dataProvider missingMoveCopies */
    #[\PHPUnit\Framework\Attributes\DataProvider('missingMoveCopies')]
    public function testInterruptedMoveWithoutAnyCopyBlocksRollback(bool $earlierInstall): void
    {
        $dir = $this->recoveryJournalDir();
        $journal = OperationJournal::begin($dir, ['Alpha'], $this->journalKeyFile());
        $earlierAside = 'fedcba9876543210';
        if ($earlierInstall) {
            $this->seedPlugin($this->active, '.modmenu-move-' . $earlierAside, '1.0.0');
            $journal->record(['op' => 'remove_copy', 'name' => 'Alpha', 'role' => 'disabled', 'activated' => false, 'aside' => $earlierAside]);
        }
        $journal->record(['op' => 'move', 'name' => 'Alpha', 'from' => 'active', 'to' => 'disabled', 'aside' => '0123456789abcdef']);

        $detail = 'Could not restore "Alpha": no copy was found in the plugins folder, the disabled folder or a move folder. Put the copy back, or move the journal file out of the plugins folder (keep a copy), then retry.';
        $this->assertRollbackBlocked($journal, $dir, $detail, $recovery);
        $this->assertFalse($recovery['changed']);
        if ($earlierInstall) {
            $this->assertFileExists($this->active . '/.modmenu-move-' . $earlierAside . '/Plugin.php');
        }
    }

    public static function missingMoveCopies(): iterable
    {
        yield 'no earlier install' => [false];
        yield 'earlier install without explicit new_copy' => [true];
    }

    /** @dataProvider restoreObstructions */
    #[\PHPUnit\Framework\Attributes\DataProvider('restoreObstructions')]
    public function testObstructedRestoreKeepsSourceAndNamesPath(?string $linkTarget, string $toRole, string $relativePath, bool $parked = false): void
    {
        $paths = ['active' => $this->active, 'disabled' => $this->disabled];
        $fromRole = $toRole === 'active' ? 'disabled' : 'active';
        $aside = '0123456789abcdef';
        $sourceName = $parked ? '.modmenu-move-' . $aside : 'Alpha';
        $this->seedPlugin($paths[$fromRole], $sourceName, '1.0.0');
        $source = $paths[$fromRole] . '/' . $sourceName;
        $sourceContents = file_get_contents($source . '/plugin.json');
        $destination = $paths[$toRole] . '/Alpha';
        $target = $linkTarget === null ? $destination : $this->root . '/' . $linkTarget;
        if ($linkTarget === 'directory') {
            mkdir($target);
        }
        $marker = $linkTarget === 'directory' ? $target . '/marker' : $target;
        file_put_contents($marker, 'obstruction');
        if ($linkTarget !== null) {
            $this->assertTrue(symlink($target, $destination));
        }

        try {
            $sourceInode = lstat($source)['ino'];
            $obstructionInode = lstat($destination)['ino'];
            $dir = $this->recoveryJournalDir();
            $journal = OperationJournal::begin($dir, ['Alpha'], $this->journalKeyFile());
            $journal->record(['op' => 'move', 'name' => 'Alpha', 'from' => $fromRole, 'to' => $toRole, 'aside' => $aside]);
            $detail = 'Could not restore "Alpha": ' . $relativePath . ' is in the way. Move it out of the way, then retry.';

            for ($attempt = 0; $attempt < 2; $attempt++) {
                $this->assertRollbackBlocked($journal, $dir, $detail, $recovery);
                $this->assertFalse($recovery['changed']);
                clearstatcache(true);
                $this->assertSame($sourceInode, lstat($source)['ino']);
                $this->assertSame($sourceContents, file_get_contents($source . '/plugin.json'));
                $this->assertSame($obstructionInode, lstat($destination)['ino']);
                $this->assertSame('obstruction', file_get_contents($marker));
                if ($linkTarget !== null) {
                    $this->assertSame($target, readlink($destination));
                }
            }
        } finally {
            if (is_link($destination)) {
                unlink($destination);
            }
        }
    }

    public static function restoreObstructions(): iterable
    {
        yield 'regular file' => [null, 'active', 'plugins/Alpha'];
        yield 'symlink to a file' => ['file', 'disabled', 'modmenu_disabled/Alpha'];
        yield 'symlink to a directory' => ['directory', 'active', 'plugins/Alpha'];
        foreach (['active' => 'plugins/Alpha', 'disabled' => 'modmenu_disabled/Alpha'] as $role => $path) {
            yield "parked source and file restoring to $role" => [null, $role, $path, true];
            yield "parked source and directory symlink restoring to $role" => ['directory', $role, $path, true];
        }
    }

    /** @dataProvider unsafeMoveAsides */
    #[\PHPUnit\Framework\Attributes\DataProvider('unsafeMoveAsides')]
    public function testUnsafeMoveAsideBlocksRollback(array $step, string $parkedRoot, string $relativeRoot, bool $symlink): void
    {
        $aside = '0123456789abcdef';
        $asideName = '.modmenu-move-' . $aside;
        $parked = $this->{$parkedRoot} . '/' . $asideName;
        $target = $this->root . '/target';
        if ($symlink) {
            mkdir($target);
            $this->assertTrue(symlink($target, $parked));
        } else {
            file_put_contents($parked, 'obstruction');
        }

        try {
            $dir = $this->recoveryJournalDir();
            $journal = OperationJournal::begin($dir, ['Alpha'], $this->journalKeyFile());
            $journal->record($step + ['name' => 'Alpha', 'aside' => $aside]);
            $detail = 'Could not restore "Alpha": ' . $relativeRoot . '/' . $asideName . ' is not a plugin folder. Move it out of the way, then retry.';
            $this->assertRollbackBlocked($journal, $dir, $detail, $recovery);
            if ($symlink) {
                $this->assertSame($target, readlink($parked));
            } else {
                $this->assertSame('obstruction', file_get_contents($parked));
            }
        } finally {
            if (is_link($parked)) {
                unlink($parked);
            }
        }
    }

    public static function unsafeMoveAsides(): iterable
    {
        $move = ['op' => 'move', 'from' => 'disabled', 'to' => 'active'];
        $removeCopy = ['op' => 'remove_copy', 'role' => 'disabled', 'activated' => true];
        foreach (['file' => false, 'directory symlink' => true] as $type => $symlink) {
            yield "undo move with a $type in disabled" => [$move, 'disabled', 'modmenu_disabled', $symlink];
            yield "undo move with a $type in active" => [$move, 'active', 'plugins', $symlink];
            yield "undo remove_copy with a $type in active" => [$removeCopy, 'active', 'plugins', $symlink];
        }
    }

    public function testJournalStepOutsideItsLocksIsQuarantined(): void
    {
        $dir = $this->recoveryJournalDir();
        $this->seedPlugin($this->disabled, 'Beta', '1.0.0');
        $journal = OperationJournal::begin($dir, ['Alpha'], $this->journalKeyFile());
        $journal->record(['op' => 'remove_copy', 'name' => 'Beta', 'role' => 'disabled', 'activated' => false, 'aside' => '0123456789abcdef']);

        $this->manager->recoverInterrupted($recovery);
        $this->assertSame('damaged', $recovery['journals'][$journal->id]['outcome']);
        $this->assertFileExists($dir . '/' . $journal->id . '.invalid.php');
        $this->assertSame([], OperationJournal::pending($dir));
        $this->assertFileExists($this->disabled . '/Beta/Plugin.php');
    }

    private function assertRollbackBlocked(OperationJournal $journal, string $dir, string $detail, ?array &$recovery): void
    {
        $this->manager->recoverInterrupted($recovery);
        $this->assertSame(
            ['outcome' => 'rollback_blocked', 'plugins' => ['Alpha'], 'detail' => htmlspecialchars($detail)],
            $recovery['journals'][$journal->id]
        );
        $this->assertSame('blocked', $recovery['status']);
        $this->assertSame([$journal->id], OperationJournal::pending($dir));
        $this->assertFileDoesNotExist($dir . '/' . $journal->id . '.invalid.php');
    }

    /** @dataProvider recoveryOutcomes */
    #[\PHPUnit\Framework\Attributes\DataProvider('recoveryOutcomes')]
    public function testRecoveryOutcomesAreDistinct(string $outcome, string $status, array $plugins, string $template): void
    {
        $dir = $this->recoveryJournalDir();
        $key = $this->journalKeyFile();
        $manager = $this->manager;
        $lock = $outcome === 'busy' ? (new ReflectionMethod(PluginManager::class, 'acquirePluginLock'))->invoke($manager, 'Alpha') : null;
        $journal = OperationJournal::begin($dir, ['Alpha', 'Beta'], $key);
        $id = $journal->id;
        if ($outcome === 'rollback_blocked') {
            $this->seedPlugin($this->disabled, 'Alpha', '1.0.0');
            touch($this->active . '/Alpha');
            $journal->record(['op' => 'move', 'name' => 'Alpha', 'from' => 'disabled', 'to' => 'active', 'aside' => '0123456789abcdef']);
        } elseif ($outcome === 'cleanup_pending') {
            $this->seedPlugin($this->active, 'Alpha', '2.0.0');
            $this->seedPlugin($this->active, '.modmenu-previous-Alpha', '1.0.0');
            $journal->record(['op' => 'finalize', 'name' => 'Alpha', 'copy' => str_repeat('a', 64)]);
            $journal->record(['op' => 'commit']);
        } elseif (str_starts_with($outcome, 'damaged')) {
            file_put_contents($dir . '/' . $id . '.php', "<?php exit; ?>\n{");
            if ($outcome === 'damaged_stuck') {
                mkdir($dir . '/' . $id . '.invalid.php', 0700);
            }
        } elseif ($outcome === 'finished') {
            $journal->record(['op' => 'commit']);
        }

        try {
            $messages = $manager->recoverInterrupted($recovery);
        } finally {
            if ($lock !== null) {
                fclose($lock);
            }
        }

        $expected = htmlspecialchars(str_replace('{id}', $id, $template));
        $this->assertSame($outcome, $recovery['journals'][$id]['outcome'] ?? null);
        $this->assertSame($plugins, $recovery['journals'][$id]['plugins']);
        $this->assertSame($status, $recovery['status']);
        $this->assertSame([$expected], $messages);
        $this->assertSame($outcome === 'busy' ? 1 : 0, substr_count($messages[0], 'Try again in a moment.'));
        $this->assertSame(in_array($outcome, ['damaged', 'finished', 'rolled_back'], true) ? [] : [$id], OperationJournal::pending($dir));
    }

    public static function recoveryOutcomes(): iterable
    {
        yield 'busy' => ['busy', 'busy', ['Alpha', 'Beta'], 'ModMenu is still repairing an interrupted change (Alpha, Beta). Try again in a moment.'];
        yield 'rollback blocked' => ['rollback_blocked', 'blocked', ['Alpha', 'Beta'],
            "ModMenu couldn't finish rolling back an interrupted change to Alpha, Beta (journal {id}): Could not restore \"Alpha\": plugins/Alpha is in the way. Move it out of the way, then retry. Fix that, then open ModMenu's Installed page to retry."];
        yield 'cleanup pending' => ['cleanup_pending', 'complete', ['Alpha', 'Beta'],
            "An interrupted ModMenu change to Alpha, Beta finished, but ModMenu couldn't remove an old copy (journal {id}): Could not discard .modmenu-previous-Alpha. If the active copy is correct, delete the previous copy and reload. Other plugins can still be changed. ModMenu retries the cleanup on each visit."];
        yield 'damaged' => ['damaged', 'complete', [], 'A damaged ModMenu journal was set aside: {id}'];
        yield 'damaged stuck' => ['damaged_stuck', 'blocked', [],
            "ModMenu couldn't set aside the damaged journal {id}. Move .modmenu-state/journal/{id}.php out of the plugins folder, then reload."];
        yield 'finished' => ['finished', 'complete', ['Alpha', 'Beta'], 'An interrupted ModMenu change was finished: Alpha, Beta.'];
        yield 'rolled back' => ['rolled_back', 'complete', ['Alpha', 'Beta'], 'An interrupted ModMenu change was rolled back: Alpha, Beta.'];
    }

    public function testUnexpectedRecoveryFailureNamesThePlugins(): void
    {
        $dir = $this->journalInterruptedMove();
        [$id] = OperationJournal::pending($dir);
        $manager = new class ($this->container) extends PluginManager {
            protected function acquirePluginLock(string $name)
            {
                throw new RuntimeException('Unexpected filesystem error.');
            }
        };
        $manager->setDirectories($this->active, $this->disabled);

        $messages = $manager->recoverInterrupted($recovery);

        $this->assertSame('blocked', $recovery['status']);
        $this->assertSame('A filesystem operation failed for Alpha, Beta.', $recovery['journals'][$id]['detail']);
        $message = "ModMenu couldn't finish rolling back an interrupted change to Alpha, Beta (journal $id): A filesystem operation failed for Alpha, Beta. Fix that, then open ModMenu's Installed page to retry.";
        $this->assertSame([htmlspecialchars($message)], $messages);
        $this->assertSame([$id], OperationJournal::pending($dir));
    }

    public function testRecoveryTwiceIsIdempotent(): void
    {
        $dir = $this->journalInterruptedMove();
        [$id] = OperationJournal::pending($dir);
        $journal = OperationJournal::load($dir, $id, $this->journalKeyFile());
        // A previous recovery already moved Alpha back and removed the freshly installed Beta.
        rename($this->disabled . '/Alpha', $this->active . '/Alpha');
        $journal->record(['op' => 'remove_copy', 'name' => 'Beta', 'role' => 'disabled', 'activated' => false, 'aside' => '0123456789abcdef']);
        $journal->record(['op' => 'move', 'name' => 'Beta', 'from' => 'active', 'to' => 'disabled', 'aside' => 'fedcba9876543210', 'new_copy' => true]);

        $this->assertSame(['An interrupted ModMenu change was rolled back: Alpha, Beta.'], $this->manager->recoverInterrupted());
        $this->assertSame([], $this->manager->recoverInterrupted());
        $this->assertSame([], OperationJournal::pending($dir));
        $this->assertSame(['Alpha'], array_keys($this->manager->installedMap()));
        $this->assertDirectoryExists($this->active . '/Alpha');
    }

    public function testLiveOperationIsSkipped(): void
    {
        $holder = (new PluginManager($this->container))->setDirectories($this->active, $this->disabled);
        $holder->withPluginLocks(['Beta'], function (): void {
            $dir = $this->journalInterruptedMove();
            $before = OperationJournal::pending($dir);
            $this->assertSame(['ModMenu is still repairing an interrupted change (Alpha, Beta). Try again in a moment.'], $this->manager->recoverInterrupted($recovery));
            $this->assertSame('busy', $recovery['status']);
            $this->assertSame(['outcome' => 'busy', 'plugins' => ['Alpha', 'Beta'], 'detail' => ''], $recovery['journals'][$before[0]]);
            $this->assertFalse($recovery['changed']);
            $this->assertSame($before, OperationJournal::pending($dir));
            $this->assertDirectoryExists($this->disabled . '/Alpha');
        });
        $this->assertSame(['An interrupted ModMenu change was rolled back: Alpha, Beta.'], $this->manager->recoverInterrupted($recovery));
        $this->assertSame('complete', $recovery['status']);
        $this->assertTrue($recovery['changed']);
    }

    public function testConcurrentRecoveryRunsOnce(): void
    {
        $dir = $this->journalInterruptedMove();
        $before = OperationJournal::pending($dir);
        $path = dirname($dir) . '/recover.lock';
        $lock = fopen($path, 'x');
        chmod($path, 0600);
        try {
            $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB));
            $this->assertSame(['ModMenu is still repairing an interrupted change (Alpha, Beta). Try again in a moment.'], $this->manager->recoverInterrupted($recovery));
            $this->assertSame('busy', $recovery['status']);
            $this->assertSame(['outcome' => 'busy', 'plugins' => ['Alpha', 'Beta'], 'detail' => ''], $recovery['journals'][$before[0]]);
            $this->assertFalse($recovery['changed']);
            $this->assertSame($before, OperationJournal::pending($dir));
            $this->assertDirectoryExists($this->disabled . '/Alpha');
        } finally {
            fclose($lock);
        }
        $this->assertSame(['An interrupted ModMenu change was rolled back: Alpha, Beta.'], $this->manager->recoverInterrupted());
    }

    public function testIdleRecoveryDoesNotTakeExistingRecoveryLock(): void
    {
        mkdir($this->recoveryJournalDir(), 0700, true);
        $path = $this->active . '/.modmenu-state/recover.lock';
        $lock = fopen($path, 'x');
        chmod($path, 0600);
        try {
            $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB));
            $this->assertSame([], $this->manager->recoverInterrupted($recovery));
            $this->assertSame(['status' => 'complete', 'journals' => [], 'folders' => [], 'changed' => false, 'cleanup_failed' => []], $recovery);
        } finally {
            fclose($lock);
        }
    }

    /** @dataProvider tombstonePayloads */
    #[\PHPUnit\Framework\Attributes\DataProvider('tombstonePayloads')]
    public function testReappearingTombstoneIsRemovedOnlyUnderRecoveryLock(string $suffix): void
    {
        // Mutations: list tombstones as pending, quarantine them, or reap them without recover.lock.
        $dir = $this->journalInterruptedMove();
        [$id] = OperationJournal::pending($dir);
        $path = $dir . '/' . $id . '.php';
        file_put_contents($path, "<?php exit; ?>\nclosed" . $suffix);

        $this->assertSame([], OperationJournal::pending($dir));
        $this->assertSame([], OperationJournal::pendingLocks($dir, $this->journalKeyFile(), []));
        $this->assertFileExists($path);
        $this->manager->enable('Alpha');
        $this->assertDirectoryExists($this->active . '/Alpha');

        $lock = fopen(dirname($dir) . '/recover.lock', 'x');
        chmod(dirname($dir) . '/recover.lock', 0600);
        try {
            $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB));
            $this->assertSame([], $this->manager->recoverInterrupted());
            $this->assertFileExists($path);
        } finally {
            fclose($lock);
        }
        $this->assertSame([], $this->manager->recoverInterrupted($recovery));
        $this->assertSame([], $recovery['journals']);
        $this->assertFalse($recovery['changed']);
        $this->assertFileDoesNotExist($path);
        $this->assertFileDoesNotExist($dir . '/' . $id . '.invalid.php');
    }

    public static function tombstonePayloads(): iterable
    {
        yield 'truncated' => [''];
        yield 'leftover JSON' => ['"id":"0123456789abcdef","steps":[]}'];
    }

    public function testGuardedGarbageIsDamaged(): void
    {
        $dir = $this->journalInterruptedMove();
        [$id] = OperationJournal::pending($dir);
        $path = $dir . '/' . $id . '.php';
        file_put_contents($path, "<?php exit; ?>\nopen garbage");

        $this->assertNull(OperationJournal::pendingLocks($dir, $this->journalKeyFile(), []));
        $this->manager->recoverInterrupted($recovery);
        $this->assertSame('damaged', $recovery['journals'][$id]['outcome']);
        $this->assertFileExists($dir . '/' . $id . '.invalid.php');
    }

    /** @dataProvider failedUndoCases */
    #[\PHPUnit\Framework\Attributes\DataProvider('failedUndoCases')]
    public function testFailedUndoKeepsTheJournal(bool $moveFirst): void
    {
        $dir = $this->journalInterruptedMove();
        [$id] = OperationJournal::pending($dir);
        $journal = OperationJournal::load($dir, $id, $this->journalKeyFile());
        $remove = ['op' => 'remove_copy', 'name' => 'Beta', 'role' => 'disabled', 'activated' => false, 'aside' => '0123456789abcdef'];
        if ($moveFirst) {
            $move = $journal->steps()[0];
            $journal->update(0, $remove);
            $journal->record($move);
        } else {
            $journal->record($remove);
        }
        $this->seedPlugin($this->disabled, 'Beta', '1.0.0');
        $manager = $this->getMockBuilder(PluginManager::class)->setConstructorArgs([$this->container])
            ->onlyMethods(['removeTree', 'quarantinePluginCopy'])->getMock();
        $manager->setDirectories($this->active, $this->disabled);
        $manager->expects($this->once())->method('removeTree')->with($this->disabled . '/Beta')->willReturn(false);
        $manager->expects($this->once())->method('quarantinePluginCopy')->with($this->disabled . '/Beta')->willReturn(false);

        $detail = 'Could not remove "Beta". Its folder may be a bind mount or read-only.';
        $message = "ModMenu couldn't finish rolling back an interrupted change to Alpha, Beta (journal $id): $detail Fix that, then open ModMenu's Installed page to retry.";
        $cleanup = t("ModMenu couldn't fully remove a leftover copy of %s. It is hidden and safe to delete: %s", 'Beta', $this->disabled . '/Beta');
        $this->assertSame([htmlspecialchars($message), $cleanup], $manager->recoverInterrupted($recovery));
        $this->assertSame('blocked', $recovery['status']);
        $this->assertSame(['outcome' => 'rollback_blocked', 'plugins' => ['Alpha', 'Beta'], 'detail' => htmlspecialchars($detail)], $recovery['journals'][$id]);
        $this->assertSame($moveFirst, $recovery['changed']);
        $this->assertSame($moveFirst ? 'active' : 'disabled', $manager->installedMap()['Alpha']['status']);
        $this->assertSame([$id], OperationJournal::pending($dir));
        $this->assertDirectoryExists($this->disabled . '/Beta');
        $this->assertSame(['An interrupted ModMenu change was rolled back: Alpha, Beta.'], $this->manager->recoverInterrupted());
        $this->assertDirectoryExists($this->active . '/Alpha');
        $this->assertDirectoryDoesNotExist($this->disabled . '/Beta');
        $this->assertSame([], OperationJournal::pending($dir));
    }

    /** @dataProvider activeFolderChangeCases */
    #[\PHPUnit\Framework\Attributes\DataProvider('activeFolderChangeCases')]
    public function testChangedTracksActiveFoldersOnly(?string $from, ?string $to): void
    {
        $dir = $this->recoveryJournalDir();
        $journal = OperationJournal::begin($dir, ['Alpha'], $this->journalKeyFile());
        if ($from === null) {
            $this->seedPlugin($this->disabled, 'Alpha', '1.0.0');
            $journal->record(['op' => 'remove_copy', 'name' => 'Alpha', 'role' => 'disabled', 'activated' => false, 'aside' => '0123456789abcdef']);
        } else {
            $this->seedPlugin($this->$from, 'Alpha', '1.0.0');
            $journal->record(['op' => 'move', 'name' => 'Alpha', 'from' => $from, 'to' => $to, 'aside' => '0123456789abcdef']);
        }

        $this->manager->recoverInterrupted($recovery);

        $this->assertSame([], OperationJournal::pending($dir));
        $this->assertSame($to !== null, $recovery['changed']);
        $this->assertSame($to === 'active', is_dir($this->active . '/Alpha'));
        $this->assertSame($to === 'disabled', is_dir($this->disabled . '/Alpha'));
    }

    public static function activeFolderChangeCases(): iterable
    {
        yield 'disabled copy removed' => [null, null];
        yield 'moved into active' => ['disabled', 'active'];
        yield 'moved out of active' => ['active', 'disabled'];
    }

    public function testPartialRemoveCopyReportsCleanupFailed(): void
    {
        $dir = $this->recoveryJournalDir();
        $journal = OperationJournal::begin($dir, ['Alpha'], $this->journalKeyFile());
        $journal->record(['op' => 'remove_copy', 'name' => 'Alpha', 'role' => 'disabled', 'activated' => false, 'aside' => '0123456789abcdef']);
        $this->seedPlugin($this->disabled, 'Alpha', '1.0.0');
        $path = $this->disabled . '/Alpha';
        $manager = $this->getMockBuilder(PluginManager::class)->setConstructorArgs([$this->container])
            ->onlyMethods(['removeTree', 'quarantinePluginCopy'])->getMock();
        $manager->setDirectories($this->active, $this->disabled);
        $manager->expects($this->once())->method('removeTree')->with($path)->willReturnCallback(static function (string $path): bool {
            unlink($path . '/Plugin.php');
            return false;
        });
        $manager->expects($this->once())->method('quarantinePluginCopy')->with($path)->willReturn(false);

        $messages = $manager->recoverInterrupted($recovery);

        $notice = t("ModMenu couldn't fully remove a leftover copy of %s. It is hidden and safe to delete: %s", 'Alpha', $path);
        $this->assertSame([$notice], $recovery['cleanup_failed']);
        $this->assertContains($notice, $messages);
        $this->assertFalse($recovery['changed']);
        $this->assertFileDoesNotExist($path . '/Plugin.php');
        $this->assertFileExists($path . '/plugin.json');
    }

    public static function failedUndoCases(): iterable
    {
        yield 'fails before changing a plugin' => [false];
        yield 'moves a plugin before failing' => [true];
    }

    public function testInvalidJournalIsReportedNotRun(): void
    {
        $dir = $this->journalInterruptedMove();
        [$id] = OperationJournal::pending($dir);
        $path = $dir . '/' . $id . '.php';
        $data = json_decode(substr(file_get_contents($path), strlen("<?php exit; ?>\n")), true, flags: JSON_THROW_ON_ERROR);
        $data['steps'][] = ['op' => 'remove_copy', 'name' => '../Alpha', 'role' => 'disabled', 'activated' => false, 'aside' => '0123456789abcdef'];
        file_put_contents($path, "<?php exit; ?>\n" . json_encode($data, JSON_THROW_ON_ERROR));

        $this->assertSame(['A damaged ModMenu journal was set aside: ' . $id], $this->manager->recoverInterrupted());
        $this->assertSame([], OperationJournal::pending($dir));
        $this->assertFileExists($dir . '/' . $id . '.invalid.php');
        $this->assertDirectoryExists($this->disabled . '/Alpha');
        $this->assertDirectoryDoesNotExist($this->active . '/Alpha');
    }

    /** @dataProvider unauthenticatedJournals */
    #[\PHPUnit\Framework\Attributes\DataProvider('unauthenticatedJournals')]
    public function testUnauthenticatedJournalsAreQuarantinedBeforePluginLocks(string $case): void
    {
        $dir = $this->recoveryJournalDir();
        $key = $this->journalKeyFile();
        $this->seedPlugin($this->disabled, 'Evil', '1.0.0');
        if ($case === 'foreign key') {
            OperationJournal::begin($dir, ['Evil'], $key)->close();
            $key = $this->active . '/other-key.php';
        }

        // Mutation: take a plugin lock before verifying the key and mac.
        OperationJournal::begin($dir, ['Evil'], $key)
            ->record(['op' => 'move', 'name' => 'Evil', 'from' => 'disabled', 'to' => 'active', 'aside' => '0123456789abcdef']);
        [$id] = OperationJournal::pending($dir);
        $path = $dir . '/' . $id . '.php';
        if ($case === 'missing key') {
            if (is_file($key)) {
                unlink($key);
            }
        } elseif ($case !== 'foreign key') {
            $document = json_decode(substr(file_get_contents($path), strlen("<?php exit; ?>\n")), true, flags: JSON_THROW_ON_ERROR);
            if ($case === 'missing mac') {
                unset($document['mac']);
            } else {
                $document['mac'] = str_repeat('0', 64);
            }
            file_put_contents($path, "<?php exit; ?>\n" . json_encode($document, JSON_THROW_ON_ERROR));
        }

        $manager = (new LockOrderSpyPluginManager($this->container))->setDirectories($this->active, $this->disabled);
        $this->assertSame(['A damaged ModMenu journal was set aside: ' . $id], $manager->recoverInterrupted());
        $this->assertSame([], $manager->acquired);
        $this->assertDirectoryExists($this->disabled . '/Evil');
        $this->assertDirectoryDoesNotExist($this->active . '/Evil');
        $this->assertSame([], OperationJournal::pending($dir));
        $this->assertFileExists($dir . '/' . $id . '.invalid.php');
        if ($case === 'missing key') {
            $this->assertFileDoesNotExist($key);
        }
    }

    public static function unauthenticatedJournals(): iterable
    {
        foreach (['missing mac', 'wrong mac', 'foreign key', 'missing key'] as $case) {
            yield $case => [$case];
        }
    }

    public function testJournalThatClosesDuringLockAcquisitionIsIgnored(): void
    {
        // Mutation: report damage from the scan even though the owner completed close.
        $dir = $this->journalInterruptedMove();
        [$id] = OperationJournal::pending($dir);
        $journal = OperationJournal::load($dir, $id, $this->journalKeyFile());

        $manager = (new class ($this->container, $journal) extends PluginManager {
            public function __construct($container, private ?OperationJournal $closingJournal)
            {
                parent::__construct($container);
            }

            protected function acquirePluginLock(string $name)
            {
                $this->closingJournal?->close();
                $this->closingJournal = null;
                return parent::acquirePluginLock($name);
            }
        })->setDirectories($this->active, $this->disabled);

        $this->assertSame([], $manager->recoverInterrupted($recovery));
        $this->assertSame(['status' => 'complete', 'journals' => [], 'folders' => [], 'changed' => false, 'cleanup_failed' => []], $recovery);
        $this->assertSame([], OperationJournal::pending($dir));
        $this->assertFileDoesNotExist($dir . '/' . $id . '.invalid.php');
        $this->assertSame('disabled', $manager->installedMap()['Alpha']['status']);
    }

    /** @dataProvider unusableJournalKeyPaths */
    #[\PHPUnit\Framework\Attributes\DataProvider('unusableJournalKeyPaths')]
    public function testActivationStopsWhenJournalKeyCannotBeCreated(string $path, string $message): void
    {
        $dir = $this->recoveryJournalDir();
        $this->container['modMenuJournalKeyFile'] = $keyFile = $this->root . '/' . $path;
        $this->seedPlugin($this->disabled, 'Alpha', '1.0.0');
        try {
            $this->manager->resolveAndActivate('Alpha', 'enable', '', []);
            $this->fail('Expected an unusable key path to stop activation.');
        } catch (ModMenuException $e) {
            $this->assertSame($message, $e->getMessage());
        }
        $this->assertSame('disabled', $this->manager->installedMap()['Alpha']['status']);
        $this->assertSame([], OperationJournal::pending($dir));
        $this->assertFileDoesNotExist($keyFile);
        $this->assertFileDoesNotExist($this->journalKeyFile());
    }

    public static function unusableJournalKeyPaths(): iterable
    {
        yield 'missing directory' => ['absent/key.php', 'ModMenu couldn&#039;t use .modmenu-state in the plugins folder. Check that it is owned by the web server user and has private permissions, then reload.'];
        yield 'non-PHP override' => ['custom.key', 'ModMenu could not create its journal key in the plugins folder.'];
    }

    public function testJournalNeverTouchesDataDir(): void
    {
        $dataDir = PrivateState::defaultDir($this->container);
        mkdir($dataDir, 0700);
        $dir = $this->recoveryJournalDir();
        $key = $this->journalKeyFile();
        $this->seedPlugin($this->disabled, 'Alpha', '1.0.0');
        $manager = (new MigrationTestPluginManager($this->container))->setDirectories($this->active, $this->disabled);
        $manager->beforeEnable = function () use ($dir, $key, $dataDir): void {
            $this->assertDirectoryDoesNotExist($dataDir . '/journal');
            $ids = OperationJournal::pending($dir);
            $this->assertCount(1, $ids);
            $this->assertSame(['move'], array_column(OperationJournal::load($dir, $ids[0], $key)->steps(), 'op'));
        };

        $manager->resolveAndActivate('Alpha', 'enable', '', []);

        $this->assertSame('active', $manager->installedMap()['Alpha']['status']);
        $this->assertSame([], OperationJournal::pending($dir));
        $this->assertDirectoryDoesNotExist($dataDir . '/journal');
    }

    public function testJournalKeyLivesInActiveDirectoryAndSurvivesUninstall(): void
    {
        $dir = $this->recoveryJournalDir();
        $this->seedPlugin($this->disabled, 'Alpha', '1.0.0');
        $this->manager->resolveAndActivate('Alpha', 'enable', '', []);

        $this->assertFileExists($this->journalKeyFile());
        $this->assertDirectoryExists($dir);
        $this->assertSame(['Alpha'], array_keys($this->manager->installedMap()));
        $this->assertSame(['Alpha'], array_column($this->manager->listInstalled(), 'name'));

        $this->manager->uninstall('Alpha');
        $this->assertSame([], $this->manager->listInstalled());
        $this->assertFileExists($this->journalKeyFile());
    }

    public function testJournalStateIsIgnoredByListingsAndUninstall(): void
    {
        $dir = $this->recoveryJournalDir();
        $this->seedPlugin($this->active, 'Alpha', '1.0.0');
        $journal = OperationJournal::begin($dir, ['Beta'], $this->journalKeyFile());
        [$id] = OperationJournal::pending($dir);
        $path = $dir . '/' . $id . '.php';
        $this->assertFileExists($path);
        $this->assertSame(['Alpha'], array_keys($this->manager->installedMap()));
        $this->assertSame(['Alpha'], array_column($this->manager->listInstalled(), 'name'));

        $this->manager->uninstall('Alpha');
        $this->assertSame([], $this->manager->listInstalled());
        $this->assertFileExists($path);
        $journal->close();
        $this->assertFileDoesNotExist($path);
    }

    public function testJournalWriteAndRecoveryUseTheConfiguredKeyFile(): void
    {
        $key = $this->root . '/custom-key.php';
        $dir = OperationJournal::journalDir($key);
        $this->container['modMenuJournalKeyFile'] = $key;
        $this->seedPlugin($this->disabled, 'Alpha', '1.0.0');
        $this->manager->resolveAndActivate('Alpha', 'enable', '', []);
        $this->assertFileExists($key);
        $this->assertDirectoryExists($dir);
        $this->assertDirectoryDoesNotExist($this->recoveryJournalDir());
        $this->assertFileDoesNotExist($this->journalKeyFile());

        OperationJournal::begin($dir, ['Alpha'], $key);
        $this->assertSame(['An interrupted ModMenu change was rolled back: Alpha.'], $this->manager->recoverInterrupted());
        $this->assertSame([], OperationJournal::pending($dir));
    }

    /** @dataProvider unsafeRecoveryDirectories */
    #[\PHPUnit\Framework\Attributes\DataProvider('unsafeRecoveryDirectories')]
    public function testUnsafeRecoveryDirectoryLeavesTheJournalAndPluginsUntouched(string $role, string $type): void
    {
        $this->assertUnsafeRecoveryDirectoryIsRefused($role, $type);
    }

    public function testOwnershipForeignDisabledFolderIsRefused(): void
    {
        $this->assertUnsafeRecoveryDirectoryIsRefused('disabled', 'foreign owner');
    }

    public function testOwnershipForeignStateFolderIsRefused(): void
    {
        $this->assertUnsafeRecoveryDirectoryIsRefused('state', 'foreign owner');
    }

    public function testOwnershipForeignJournalFolderIsRefused(): void
    {
        $this->assertUnsafeRecoveryDirectoryIsRefused('journal', 'foreign owner');
    }

    private function changeToForeignOwner(string $path): void
    {
        if (! function_exists('posix_geteuid') || posix_geteuid() !== 0 || ! @chown($path, 65534)) {
            $this->markTestSkipped('Changing ownership requires root with chown permission.');
        }
    }

    private function assertUnsafeRecoveryDirectoryIsRefused(string $role, string $type): void
    {
        $dir = $this->journalInterruptedMove();
        $path = match ($role) {
            'state' => dirname($dir),
            'journal' => $dir,
            'disabled' => $this->disabled,
        };
        $original = $path;
        if ($type === 'foreign owner') {
            $this->changeToForeignOwner($path);
        } else {
            $original = $path . '-original';
            rename($path, $original);
            $type === 'symlink' ? symlink($original, $path) : touch($path);
        }
        $journalDir = match ($role) {
            'state' => $original . '/journal',
            'journal' => $original,
            'disabled' => $dir,
        };
        $before = scandir($journalDir);
        $relative = $role === 'journal' ? '.modmenu-state/journal' : basename($path);
        $base = $role === 'disabled' ? 'data' : 'plugins';
        $message = "ModMenu couldn't use $relative in the $base folder. Check that it is owned by the web server user and has private permissions, then reload.";
        if ($role === 'disabled') {
            [$id] = OperationJournal::pending($dir);
            $message = "ModMenu couldn't finish rolling back an interrupted change to Alpha, Beta (journal $id): $message Fix that, then open ModMenu's Installed page to retry.";
        }

        try {
            $messages = $this->manager->recoverInterrupted($recovery);

            $this->assertSame('blocked', $recovery['status']);
            $this->assertSame([htmlspecialchars($message)], $messages);
            $this->assertSame($before, scandir($journalDir));
            $this->assertDirectoryExists(($role === 'disabled' ? $original : $this->disabled) . '/Alpha');
            $this->assertDirectoryDoesNotExist($this->active . '/Alpha');
        } finally {
            if ($type === 'foreign owner') {
                chown($path, posix_geteuid());
            } else {
                unlink($path);
            }
        }
    }

    public static function unsafeRecoveryDirectories(): iterable
    {
        foreach (['disabled', 'state', 'journal'] as $role) {
            foreach (['symlink', 'file'] as $type) {
                yield "$role $type" => [$role, $type];
            }
        }
    }

    public function testInterruptedMoveWithOnlyAnObstructionBlocksRollback(): void
    {
        $dir = $this->recoveryJournalDir();
        $obstruction = $this->active . '/Alpha';
        file_put_contents($obstruction, 'keep');
        $journal = OperationJournal::begin($dir, ['Alpha'], $this->journalKeyFile());
        $journal->record(['op' => 'move', 'name' => 'Alpha', 'from' => 'disabled', 'to' => 'active', 'aside' => '0123456789abcdef']);

        $detail = 'Could not restore "Alpha": plugins/Alpha is in the way. Move it out of the way, then retry.';
        $this->assertRollbackBlocked($journal, $dir, $detail, $recovery);
        $this->assertSame('keep', file_get_contents($obstruction));
        $this->assertDirectoryDoesNotExist($this->disabled . '/Alpha');
        $this->assertRollbackBlocked($journal, $dir, $detail, $recovery);
    }

    public function testCommittedJournalIsFinishedNotUndone(): void
    {
        $dir = $this->recoveryJournalDir();
        $this->seedPlugin($this->active, 'Alpha', '2.0.0');
        $this->seedPlugin($this->active, '.modmenu-previous-Alpha', '1.0.0');
        $this->seedPlugin($this->active, 'Beta', '3.0.0');
        $journal = OperationJournal::begin($dir, ['Alpha', 'Beta'], $this->journalKeyFile());
        $journal->record(['op' => 'restore_previous', 'name' => 'Alpha', 'parked' => '0123456789abcdef']);
        foreach (['Alpha', 'Beta'] as $name) {
            $journal->record(['op' => 'finalize', 'name' => $name, 'copy' => PluginSwap::fingerprint($this->active . '/' . $name)]);
        }
        $journal->record(['op' => 'commit']);

        OperationJournalTest::$failSync = static fn (string $path): bool => $path === $dir;
        try {
            $this->manager->recoverInterrupted($recovery);
            $this->assertSame('cleanup_pending', $recovery['journals'][$journal->id]['outcome']);
            $this->assertDirectoryExists($this->active . '/.modmenu-previous-Alpha');
        } finally {
            OperationJournalTest::$failSync = null;
        }

        $this->assertSame(['An interrupted ModMenu change was finished: Alpha, Beta.'], $this->manager->recoverInterrupted($recovery));
        $this->assertSame('complete', $recovery['status']);
        $this->assertFalse($recovery['changed']);
        $this->assertDirectoryDoesNotExist($this->active . '/.modmenu-previous-Alpha');
        $this->assertSame(['Alpha' => '2.0.0', 'Beta' => '3.0.0'], array_map(
            static fn (array $plugin): string => $plugin['version'],
            $this->manager->installedMap()
        ));
        $this->assertSame([], OperationJournal::pending($dir));
    }

    public function testFinalizeStepRecordsCopyIdentity(): void
    {
        $this->seedPlugin($this->active, 'Legacy', '1.0.0', ['deprecated' => ['superseded_by' => 'Successor']]);
        $this->seedPlugin($this->disabled, 'Successor', '2.0.0', ['requires' => [['plugin' => 'Foundation', 'min_version' => '2.0.0']]]);
        $this->seedPlugin($this->active, 'Foundation', '1.0.0');
        $zip = $this->makeZip('Foundation', '2.0.0');
        $manager = new MigrationTestPluginManager($this->container);
        $this->manager = $manager->setDirectories($this->active, $this->disabled);
        $this->stubDownloads(['https://x/foundation.zip' => $zip]);
        $dir = $this->recoveryJournalDir();
        $finalize = [];
        $publishedCopy = null;
        $manager->onJournalRecorded = function (array $step) use ($dir, &$finalize, &$publishedCopy): void {
            if ($step['op'] === 'commit') {
                $journal = OperationJournal::load($dir, OperationJournal::pending($dir)[0], $this->journalKeyFile());
                $finalize = array_values(array_filter($journal->steps(), static fn (array $step): bool => $step['op'] === 'finalize'));
                $publishedCopy = PluginSwap::fingerprint($this->active . '/Foundation');
            }
        };

        $this->assertSame('Successor', $manager->migrate('Legacy', [
            'Foundation' => ['download' => 'https://x/foundation.zip', 'version' => '2.0.0', 'sha256' => hash_file('sha256', $zip)],
        ], true));
        $this->assertSame([['op' => 'finalize', 'name' => 'Foundation', 'copy' => $publishedCopy]], $finalize);
    }

    public function testFinalizeKeepsPreviousWhenIdentityDiffers(): void
    {
        $dir = $this->recoveryJournalDir();
        $this->seedPlugin($this->active, 'ShadcnTheme', '1.3.0', ['deprecated' => ['superseded_by' => 'Harbor']]);
        $this->seedPlugin($this->disabled, 'Harbor', '2.0.0', ['requires' => [['plugin' => 'Foundation', 'min_version' => '2.0.0']]]);
        $this->seedPlugin($this->active, 'Foundation', '1.0.0');
        $url = 'https://x/foundation.zip';
        $zip = $this->makeZip('Foundation', '2.0.0');
        $catalog = ['Foundation' => ['download' => $url, 'version' => '2.0.0', 'sha256' => hash_file('sha256', $zip)]];
        $plugin = $this->active . '/Foundation/Plugin.php';
        $manager = (new MigrationTestPluginManager($this->container))->setDirectories($this->active, $this->disabled);
        $manager->setArchiveDownloader($this->createConfiguredMock(ArchiveDownloader::class, ['download' => $zip]));
        $manager->onJournalRecorded = static function (array $step) use ($plugin): void {
            if ($step['op'] === 'commit') {
                file_put_contents($plugin, "\n// Edited after publication.\n", FILE_APPEND);
            }
        };

        $this->assertSame('Harbor', $manager->migrate('ShadcnTheme', $catalog, true));
        $this->assertDirectoryExists($this->active . '/Harbor');
        $this->assertDirectoryExists($this->disabled . '/ShadcnTheme');
        [$id] = OperationJournal::pending($dir);
        $warning = "The migration finished, but ModMenu couldn't remove an old copy (journal $id). Other plugins can still be changed. ModMenu retries the cleanup on each visit.";
        $this->assertSame(htmlspecialchars($warning), $manager->migrationCleanupWarning());
        $this->assertTrue(OperationJournal::load($dir, $id, $this->journalKeyFile())->isCommitted());
        $previous = $this->active . '/.modmenu-previous-Foundation';
        $this->assertDirectoryExists($previous);

        $manager->recoverInterrupted($recovery);
        $this->assertSame('cleanup_pending', $recovery['journals'][$id]['outcome']);
        $this->assertStringContainsString(basename($previous), $recovery['journals'][$id]['detail']);
        $this->assertDirectoryExists($previous);
        $this->assertSame([$id], OperationJournal::pending($dir));

        $this->rrmdir($previous);
        $manager->recoverInterrupted($recovery);
        $this->assertSame('finished', $recovery['journals'][$id]['outcome']);
        $this->assertSame('2.0.0', $manager->installedMap()['Foundation']['version']);
        $this->assertSame([], OperationJournal::pending($dir));
    }

    public function testStrayTmpIsRemoved(): void
    {
        // Mutation: keep matching the old .php.tmp suffix.
        $dir = $this->recoveryJournalDir();
        mkdir($dir, 0700, true);
        $old = $dir . '/0123456789abcdef.tmp.php';
        $oldImport = $dir . '/0123456789abcdef.fedcba9876543210.tmp.php';
        $recent = $dir . '/fedcba9876543210.tmp.php';
        touch($old, time() - 3601);
        touch($oldImport, time() - 3601);
        touch($recent);
        chmod($old, 0600);
        chmod($oldImport, 0600);
        chmod($recent, 0600);

        $this->assertSame([], $this->manager->recoverInterrupted());
        $this->assertFileDoesNotExist($old);
        $this->assertFileDoesNotExist($oldImport);
        $this->assertFileExists($recent);
    }

    /** @dataProvider journalPublicationFailures */
    #[\PHPUnit\Framework\Attributes\DataProvider('journalPublicationFailures')]
    public function testMigrationDoesNotMovePluginsAfterJournalSyncFailure(int $failAt): void
    {
        // Mutations: ignore the directory fsync failure, or move the old plugin before recording its undo.
        $dir = $this->recoveryJournalDir();
        $this->seedPlugin($this->active, 'ShadcnTheme', '1.3.0', ['deprecated' => ['superseded_by' => 'Harbor']]);
        $this->seedPlugin($this->disabled, 'Harbor', '2.0.0');
        $manager = (new MigrationTestPluginManager($this->container))->setDirectories($this->active, $this->disabled);
        $manager->beforeDisable = fn () => $this->fail('The plugin move must not run.');
        $syncs = 0;
        OperationJournalTest::$failSync = static function (string $path) use ($dir, $failAt, &$syncs): bool {
            return $path === $dir && ++$syncs === $failAt;
        };
        try {
            $manager->migrate('ShadcnTheme', []);
            $this->fail('Expected migration to fail.');
        } catch (ModMenuException $error) {
            $this->assertStringContainsString('ModMenu could not write its operation journal.', $error->getMessage());
        } finally {
            OperationJournalTest::$failSync = null;
        }
        $this->assertDirectoryExists($this->active . '/ShadcnTheme');
        $this->assertDirectoryExists($this->disabled . '/Harbor');
        $this->assertSame([], glob($dir . '/*tmp*'));
    }

    public static function journalPublicationFailures(): iterable
    {
        yield 'begin' => [1];
        yield 'record' => [2];
    }

    /** @dataProvider commitSyncFailures */
    #[\PHPUnit\Framework\Attributes\DataProvider('commitSyncFailures')]
    public function testCommitPublicationSyncFailureDoesNotUndo(bool $migration, bool $closeFails): void
    {
        $dir = $this->recoveryJournalDir();
        if ($migration) {
            $this->seedPlugin($this->active, 'ShadcnTheme', '1.3.0', ['deprecated' => ['superseded_by' => 'Harbor']]);
            $this->seedPlugin($this->disabled, 'Harbor', '2.0.0');
            $action = fn () => $this->manager->migrate('ShadcnTheme', []);
            $expected = ['Harbor' => 'active', 'ShadcnTheme' => 'disabled'];
        } else {
            $this->seedPlugin($this->disabled, 'Alpha', '1.0.0');
            $this->seedPluginWithDeps($this->disabled, 'Target', '1.0.0', [['plugin' => 'Alpha']]);
            $plan = [['plugin' => 'Alpha', 'action' => 'enable']];
            $action = fn () => $this->manager->resolveAndActivate('Target', 'enable', '', $plan);
            $expected = ['Alpha' => 'active', 'Target' => 'active'];
        }

        $commitId = null;
        OperationJournalTest::$failSync = function (string $path) use ($dir, $closeFails, &$commitId): bool {
            if ($path !== $dir) {
                return false;
            }
            if ($commitId !== null) {
                return $closeFails;
            }
            foreach (OperationJournal::pending($dir) as $id) {
                if (OperationJournal::load($dir, $id, $this->journalKeyFile())->isCommitted()) {
                    $commitId = $id;
                    return true;
                }
            }
            return false;
        };
        try {
            $action();
        } finally {
            OperationJournalTest::$failSync = null;
        }
        $this->assertNotNull($commitId, 'The sync after publishing the on-disk commit must fail.');
        $this->assertSame($closeFails ? [$commitId] : [], OperationJournal::pending($dir));
        $this->assertSame($expected, array_column($this->manager->listInstalled(), 'status', 'name'));
        if ($closeFails) {
            $this->assertTrue(OperationJournal::load($dir, $commitId, $this->journalKeyFile())->isCommitted());
            $this->manager->recoverInterrupted($recovery);
            $this->assertSame('finished', $recovery['journals'][$commitId]['outcome']);
            $this->assertSame([], OperationJournal::pending($dir));
            $this->assertSame($expected, array_column($this->manager->listInstalled(), 'status', 'name'));
        }
    }

    public static function commitSyncFailures(): iterable
    {
        yield 'migration, close succeeds' => [true, false];
        yield 'migration, close fails' => [true, true];
        yield 'activation, close succeeds' => [false, false];
        yield 'activation, close fails' => [false, true];
    }

    public function testMigrationCloseFailureAfterSuccessfulUndoReportsCompleteRollback(): void
    {
        $dir = $this->recoveryJournalDir();
        $this->seedPlugin($this->active, 'ShadcnTheme', '1.3.0', ['deprecated' => ['superseded_by' => 'Harbor']]);
        $this->seedPlugin($this->disabled, 'Harbor', '2.0.0');
        $manager = (new MigrationTestPluginManager($this->container))->setDirectories($this->active, $this->disabled);
        $manager->beforeEnable = static function () use ($dir): void {
            [$id] = OperationJournal::pending($dir);
            unlink($dir . '/' . $id . '.php');
            throw new ModMenuException('enable Harbor');
        };
        try {
            $manager->migrate('ShadcnTheme', []);
            $this->fail('Expected migration to fail.');
        } catch (ModMenuException $e) {
            $this->assertSame(
                "Couldn't migrate ShadcnTheme to Harbor, so nothing changed. enable Harbor ModMenu could not close its operation journal.",
                $e->getMessage()
            );
        }
        $this->assertDirectoryExists($this->active . '/ShadcnTheme');
        $this->assertDirectoryExists($this->disabled . '/Harbor');
    }

    /** @dataProvider migrationOutcomes */
    public function testMigrationLeavesNoJournalBehind(bool $fail): void
    {
        $dir = $this->recoveryJournalDir();
        $this->seedPlugin($this->active, 'ShadcnTheme', '1.3.0', ['deprecated' => ['superseded_by' => 'Harbor']]);
        $this->seedPlugin($this->disabled, 'Harbor', '2.0.0');
        $manager = (new MigrationTestPluginManager($this->container))->setDirectories($this->active, $this->disabled);
        $manager->beforeEnable = function () use ($dir, $fail): void {
            $this->assertCount(1, OperationJournal::pending($dir));
            if ($fail) {
                throw new ModMenuException('enable Harbor');
            }
        };

        try {
            $this->assertSame('Harbor', $manager->migrate('ShadcnTheme', []));
            $this->assertFalse($fail);
        } catch (ModMenuException $e) {
            $this->assertTrue($fail, $e->getMessage());
            $this->assertSame("Couldn't migrate ShadcnTheme to Harbor, so nothing changed. enable Harbor", $e->getMessage());
            $this->assertDirectoryExists($this->active . '/ShadcnTheme');
            $this->assertDirectoryExists($this->disabled . '/Harbor');
        }
        $this->assertSame([], OperationJournal::pending($dir));
    }

    public function testMigrateRejectsUncoveredArchiveMetadataBeforeResolvingDependencies()
    {
        $this->seedPlugin($this->active, 'ShadcnTheme', '1.3.0', ['deprecated' => ['superseded_by' => 'Harbor']]);
        $this->seedPlugin($this->active, 'OtherTheme', '1.0.0');
        $this->seedPlugin($this->disabled, 'Foundation', '1.0.0');
        $this->seedPlugin($this->disabled, 'Extra', '1.0.0');
        $url = 'https://x/harbor.zip';
        $requires = [['plugin' => 'Foundation']];
        $catalog = ['Harbor' => ['download' => $url, 'requires' => $requires]];
        foreach ([
            ['requires' => array_merge($requires, [['plugin' => 'Extra']])],
            ['requires' => [['plugin' => 'Foundation', 'min_version' => '2.0.0']]],
            ['requires' => $requires, 'conflicts' => ['OtherTheme']],
        ] as $metadata) {
            $zip = $this->makeZip('Harbor', '2.0.0', null, $metadata);
            $this->stubDownloads([$url => $zip]);
            $catalog['Harbor']['sha256'] = hash_file('sha256', $zip);
            try {
                $this->manager->migrate('ShadcnTheme', $catalog, true);
                $this->fail('Expected archive metadata to stop migration.');
            } catch (ModMenuException $e) {
                $this->assertStringStartsWith("Couldn't migrate ShadcnTheme to Harbor, so nothing changed.", $e->getMessage());
                $this->assertSame(['.', '..', 'OtherTheme', 'ShadcnTheme'], $this->activeEntriesWithoutJournalState());
                $this->assertSame(['.', '..', 'Extra', 'Foundation'], scandir($this->disabled));
            }
        }
    }

    /** @dataProvider failedMigrationSteps */
    public function testMigrateRestoresBothPluginDirectoriesAfterEachFailedStep(string $failure): void
    {
        $this->seedPlugin($this->active, 'ShadcnTheme', '1.3.0', ['deprecated' => ['superseded_by' => 'Harbor']]);
        $this->seedPlugin($this->active, 'Outdated', '1.0.0');
        $this->seedPlugin($this->disabled, 'Parked', '1.0.0');
        $requires = [
            ['plugin' => 'First'], ['plugin' => 'Second'],
            ['plugin' => 'Outdated', 'min_version' => '2.0.0'], ['plugin' => 'Parked'],
        ];
        $archives = [
            'Harbor' => $this->makeZip('Harbor', '2.0.0', null, ['requires' => $requires]),
            'First' => $this->makeZip('First', '2.0.0'),
            'Second' => $this->makeZip('Second', '2.0.0'),
            'Outdated' => $this->makeZip('Outdated', '2.0.0'),
        ];
        foreach ($archives as $name => $zip) {
            $catalog[$name] = ['download' => "https://x/$name.zip", 'version' => '2.0.0', 'sha256' => hash_file('sha256', $zip)];
        }
        $catalog['Harbor']['requires'] = $requires;

        $downloader = $this->createMock(ArchiveDownloader::class);
        $downloader->method('download')->willReturnCallback(function ($url) use ($failure, $archives) {
            $name = basename($url, '.zip');
            if ($failure === "download $name") {
                throw new ModMenuException($failure);
            }
            return $archives[$name];
        });
        $manager = $this->getMockBuilder(MigrationTestPluginManager::class)->setConstructorArgs([$this->container])
            ->onlyMethods(['uninstall'])->getMock();
        $manager->setDirectories($this->active, $this->disabled)->setArchiveDownloader($downloader);
        $manager->expects($this->never())->method('uninstall');
        $manager->beforeDisable = static function ($name) use ($failure) {
            if ($failure === "disable $name") {
                throw new ModMenuException($failure);
            }
        };
        $manager->beforeEnable = static function ($name) use ($failure) {
            if ($failure === "enable $name") {
                throw new ModMenuException($failure);
            }
        };

        $before = [$manager->installedMap(), $this->activeEntriesWithoutJournalState(), scandir($this->disabled)];
        try {
            $manager->migrate('ShadcnTheme', $catalog, true);
            $this->fail('Expected failure at ' . $failure);
        } catch (ModMenuException $e) {
            $detail = $failure === 'download Harbor' ? "Couldn't install Harbor, so ShadcnTheme stays active. " : '';
            $this->assertSame("Couldn't migrate ShadcnTheme to Harbor, so nothing changed. " . $detail . $failure, $e->getMessage());
            $this->assertSame($before, [$manager->installedMap(), $this->activeEntriesWithoutJournalState(), scandir($this->disabled)]);
        }
    }

    public static function failedMigrationSteps(): array
    {
        return [
            ['download Harbor'], ['download Second'], ['download Outdated'],
            ['disable ShadcnTheme'], ['enable Harbor'],
        ];
    }

    /** @dataProvider migrationOutcomes */
    public function testMigrationHoldsFreshInstallLocksThroughCommitOrRollback(bool $fail): void
    {
        $this->seedPlugin($this->active, 'ShadcnTheme', '1.3.0', ['deprecated' => ['superseded_by' => 'Harbor']]);
        $requires = [['plugin' => 'Foundation']];
        $archives = [
            'Harbor' => $this->makeZip('Harbor', '2.0.0', null, ['requires' => $requires]),
            'Foundation' => $this->makeZip('Foundation', '1.0.0'),
        ];
        $catalog = [
            'Harbor' => ['download' => 'https://x/Harbor.zip', 'requires' => $requires, 'sha256' => hash_file('sha256', $archives['Harbor'])],
            'Foundation' => ['download' => 'https://x/Foundation.zip', 'version' => '1.0.0', 'sha256' => hash_file('sha256', $archives['Foundation'])],
        ];
        $downloader = $this->createMock(ArchiveDownloader::class);
        $downloader->method('download')->willReturnCallback(fn ($url) => $archives[basename($url, '.zip')]);
        $manager = (new MigrationTestPluginManager($this->container))
            ->setDirectories($this->active, $this->disabled)->setArchiveDownloader($downloader);
        $checked = false;
        $manager->beforeEnable = function ($name) use ($fail, &$checked) {
            if ($name !== 'Harbor') {
                return;
            }
            foreach (['Harbor', 'Foundation'] as $plugin) {
                $lock = $this->openInstallLock($plugin);
                try {
                    $this->assertFalse(flock($lock, LOCK_EX | LOCK_NB, $wouldBlock), $plugin);
                    $this->assertSame(1, $wouldBlock);
                } finally {
                    fclose($lock);
                }
            }
            try {
                $this->manager->enable('Harbor');
                $this->fail('A concurrent request enabled the pending successor.');
            } catch (ModMenuException $e) {
                $this->assertSame('Harbor is busy with another ModMenu action. Try again in a moment.', $e->getMessage());
            }
            $checked = true;
            if ($fail) {
                throw new ModMenuException('enable Harbor');
            }
        };

        try {
            $this->assertSame('Harbor', $manager->migrate('ShadcnTheme', $catalog, true));
            $this->assertFalse($fail);
        } catch (ModMenuException $e) {
            $this->assertTrue($fail);
            $this->assertSame("Couldn't migrate ShadcnTheme to Harbor, so nothing changed. enable Harbor", $e->getMessage());
        }
        $this->assertTrue($checked);
        foreach (['Harbor', 'Foundation'] as $plugin) {
            $lock = $this->openInstallLock($plugin);
            try {
                $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB), $plugin);
            } finally {
                fclose($lock);
            }
        }
    }

    public static function migrationOutcomes(): array
    {
        return ['commit' => [false], 'rollback' => [true]];
    }

    public function testFailedMigrationRestoresAbsenceOfDisabledDirectory(): void
    {
        rmdir($this->disabled);
        $this->seedPlugin($this->active, 'ShadcnTheme', '1.3.0', ['deprecated' => ['superseded_by' => 'Harbor']]);
        $url = 'https://x/harbor.zip';
        $downloader = $this->createMock(ArchiveDownloader::class);
        $zip = $this->makeZip('Harbor', '2.0.0', null, [
            'requires' => [['plugin' => 'Unavailable']],
        ]);
        $downloader->method('download')->willReturn($zip);
        $this->manager->setArchiveDownloader($downloader);

        try {
            $this->manager->migrate('ShadcnTheme', ['Harbor' => ['download' => $url, 'sha256' => hash_file('sha256', $zip)]]);
            $this->fail('Expected installed requirements to stop migration.');
        } catch (ModMenuException $e) {
            $this->assertStringStartsWith("Couldn't migrate ShadcnTheme to Harbor, so nothing changed.", $e->getMessage());
            $this->assertDirectoryDoesNotExist($this->disabled);
        }
    }

    public function testMigrateRestoresTheExistingVersionOfAnUpdatedDependency()
    {
        $this->seedPlugin($this->active, 'ShadcnTheme', '1.3.0', ['deprecated' => ['superseded_by' => 'Harbor']]);
        $this->seedPlugin($this->disabled, 'Harbor', '2.0.0', [
            'requires' => [['plugin' => 'Foundation', 'min_version' => '2.0.0']],
        ]);
        $this->seedPlugin($this->active, 'Foundation', '1.0.0');
        $zip = $this->makeZip('Foundation', '2.0.0');
        $this->stubDownloads(['https://x/foundation.zip' => $zip]);
        file_put_contents($this->disabled . '/ShadcnTheme', 'keep');
        $this->seedPlugin($this->active, '.modmenu-failed-Foundation', '0.9.0');
        file_put_contents($this->active . '/Foundation/original', 'preserve this file');
        $before = [$this->manager->installedMap(), $this->activeEntriesWithoutJournalState(), scandir($this->disabled)];

        try {
            $this->manager->migrate('ShadcnTheme', [
                'Foundation' => ['download' => 'https://x/foundation.zip', 'version' => '2.0.0', 'sha256' => hash_file('sha256', $zip)],
            ], true);
            $this->fail('Expected disable to fail.');
        } catch (ModMenuException $e) {
            $this->assertStringContainsString(t('A copy of "%s" already exists at the destination.', 'ShadcnTheme'), $e->getMessage());
            $this->assertSame($before, [$this->manager->installedMap(), $this->activeEntriesWithoutJournalState(), scandir($this->disabled)]);
            $this->assertSame('preserve this file', file_get_contents($this->active . '/Foundation/original'));
            $this->assertStringContainsString('0.9.0', file_get_contents($this->active . '/.modmenu-failed-Foundation/plugin.json'));
        }
    }

    public function testMigratePreservesTheOriginalWhenTheSourceCannotBeMoved()
    {
        $this->seedPlugin($this->active, 'ShadcnTheme', '1.3.0', ['deprecated' => ['superseded_by' => 'Harbor']]);
        $this->seedPlugin($this->disabled, 'Harbor', '2.0.0');
        $before = $this->manager->installedMap();
        $manager = $this->getMockBuilder(PluginManager::class)->setConstructorArgs([$this->container])
            ->onlyMethods(['renameDir'])->getMock();
        $manager->setDirectories($this->active, $this->disabled);
        $source = $this->active . '/ShadcnTheme';
        $manager->method('renameDir')->willReturnCallback(
            static fn (string $from, string $to): bool => $from !== $source && rename($from, $to)
        );

        try {
            $manager->migrate('ShadcnTheme', []);
            $this->fail('Expected disable to fail.');
        } catch (ModMenuException $e) {
            $this->assertStringStartsWith("Couldn't migrate ShadcnTheme to Harbor, so nothing changed.", $e->getMessage());
            $this->assertSame($before, $manager->installedMap());
            $this->assertSame(['.', '..', 'Harbor'], scandir($this->disabled));
        }
    }

    public function testMigrateKeepsActiveDependentsWorkingThroughTheSuccessorAlias()
    {
        $this->seedPlugin($this->active, 'ShadcnTheme', '1.3.0', ['deprecated' => ['superseded_by' => 'Harbor']]);
        $this->seedPlugin($this->disabled, 'Harbor', '2.0.0');
        $this->seedPlugin($this->active, 'ThemeConsumer', '1.0.0', [
            'requires' => [['plugin' => 'ShadcnTheme', 'min_version' => '1.3.0']],
        ]);

        $this->assertSame('Harbor', $this->manager->migrate('ShadcnTheme', []));
        $installed = $this->manager->installedMap();
        $this->assertSame('active', $installed['ThemeConsumer']['status']);
        $this->assertSame('active', $installed['Harbor']['status']);
        $this->assertSame('disabled', $installed['ShadcnTheme']['status']);
    }

    public function testMigrateRejectsAnArchiveWhoseFolderIsNotTheSuccessor()
    {
        $this->seedPlugin($this->active, 'ShadcnTheme', '1.3.0', ['deprecated' => ['superseded_by' => 'Harbor']]);
        $url = 'https://x/harbor.zip';
        $zip = $this->makeZip('Other', '2.0.0');
        $this->stubDownloads([$url => $zip]);

        try {
            $this->manager->migrate('ShadcnTheme', ['Harbor' => ['download' => $url, 'sha256' => hash_file('sha256', $zip)]]);
            $this->fail('Expected install to fail.');
        } catch (ModMenuException $e) {
            $this->assertSame("Couldn't migrate ShadcnTheme to Harbor, so nothing changed. Couldn't install Harbor, so ShadcnTheme stays active. " .
                t('The archive for "%s" contains "%s". Nothing was installed.', 'Harbor', 'Other'), $e->getMessage());
            $this->assertSame(['ShadcnTheme'], array_keys($this->manager->installedMap()));
            $this->assertFileExists($this->active . '/ShadcnTheme/Plugin.php');
        }
    }

    public function testUpdatesAvailableListsActiveOutdatedPluginsWithModMenuLast()
    {
        $this->seedPlugin($this->active, 'ModMenu', '1.0.0');
        $this->seedPlugin($this->active, 'Zeta', '1.0.0');
        $this->seedPlugin($this->active, 'Alpha', '1.0.0');
        $this->seedPlugin($this->active, 'Current', '2.0.0');
        $this->seedPlugin($this->disabled, 'Parked', '1.0.0');
        $catalog = [
            'ModMenu' => ['version' => '1.1.0', 'download' => 'https://x/mm.zip'],
            'Zeta'    => ['version' => '1.2.0', 'download' => 'https://x/zeta.zip'],
            'Alpha'   => ['version' => '1.0.1', 'download' => 'https://x/alpha.zip'],
            'Current' => ['version' => '2.0.0', 'download' => 'https://x/cur.zip'],
            'Parked'  => ['version' => '9.0.0', 'download' => 'https://x/parked.zip'],
            'Missing' => ['version' => '1.0.0', 'download' => 'https://x/missing.zip'],
        ];

        $updates = $this->manager->updatesAvailable($catalog);

        $this->assertSame(['Alpha', 'Zeta', 'ModMenu'], array_column($updates, 'plugin'), 'active + outdated only; ModMenu last so it swaps itself after the rest');
        $this->assertSame(['plugin' => 'Alpha', 'from' => '1.0.0', 'to' => '1.0.1', 'download' => 'https://x/alpha.zip'], $updates[0]);
    }

    public function testUpdateFromACatalogEntryUnderAnotherSpellingIsRefused()
    {
        $this->seedPlugin($this->active, 'Alpha', '1.0.0');
        $this->stubDownloads(['https://x/alpha.zip' => $this->makeZip('Alpha', '1.1.0')]);
        $catalog = ['ALPHA' => ['version' => '1.1.0', 'download' => 'https://x/alpha.zip']];
        $refusal = 'The directory lists this plugin as &quot;ALPHA&quot;, not &quot;Alpha&quot;. Nothing was installed.';

        $this->assertSame([], $this->manager->updatesAvailable($catalog));
        $this->assertSame(['updated' => [], 'failed' => ['Alpha' => $refusal]], $this->manager->updateAll($catalog));
        try {
            $this->manager->setCatalog($catalog)->installFromUrl('https://x/alpha.zip', 'Alpha');
            $this->fail('a case variant of the catalog name must not install');
        } catch (ModMenuException $e) {
            $this->assertSame($refusal, $e->getMessage());
        }
        $this->assertSame(['Alpha' => '1.0.0'], array_column($this->manager->listInstalled(), 'version', 'name'));
    }

    public function testMigrationFindsTheSuccessorUnderAnotherSpelling()
    {
        $this->seedPlugin($this->active, 'ShadcnTheme', '1.3.0', ['deprecated' => ['superseded_by' => 'harbor']]);
        $zip = $this->makeZip('Harbor', '2.0.0');
        $this->stubDownloads(['https://x/harbor.zip' => $zip]);
        $catalog = ['Harbor' => ['version' => '2.0.0', 'download' => 'https://x/harbor.zip', 'sha256' => hash_file('sha256', $zip)]];

        $this->assertSame('Harbor', $this->manager->migrationSuccessor('ShadcnTheme', $catalog));
        $this->assertSame('Harbor', $this->manager->prepareMigration('ShadcnTheme', $catalog));
        $check = $this->manager->migrationCheck('ShadcnTheme', 'Harbor', $catalog);
        $this->assertFalse($check['blocked']);
        $this->assertSame('Harbor', $this->manager->migrate('ShadcnTheme', $catalog, true, $check['plan_digest']));

        $this->assertSame(['Harbor' => 'active', 'ShadcnTheme' => 'disabled'], array_column($this->manager->listInstalled(), 'status', 'name'));
    }

    public function testMigrationToAnInstalledSuccessorUsesItsFolderSpelling()
    {
        $this->seedPlugin($this->active, 'ShadcnTheme', '1.3.0', ['deprecated' => ['superseded_by' => 'HARBOR']]);
        $this->seedPlugin($this->disabled, 'Harbor', '2.0.0');

        $this->assertSame('Harbor', $this->manager->migrationSuccessor('ShadcnTheme', []));
        $this->assertSame('Harbor', $this->manager->migrate('ShadcnTheme', [], true));
        $this->assertSame(['Harbor' => 'active', 'ShadcnTheme' => 'disabled'], array_column($this->manager->listInstalled(), 'status', 'name'));
    }

    public function testMigrationKeepsDependentsTheSuccessorSatisfiesUnderAnotherSpelling()
    {
        $this->seedPlugin($this->active, 'ShadcnTheme', '1.3.0', ['deprecated' => ['superseded_by' => 'HARBOR']]);
        $this->seedPlugin($this->disabled, 'Harbor', '2.0.0');
        $this->seedPlugin($this->active, 'App', '1.0.0', ['requires' => [['plugin' => 'ShadcnTheme']]]);

        $this->assertSame('Harbor', $this->manager->migrate('ShadcnTheme', [], true));

        $this->assertSame(['App' => 'active', 'Harbor' => 'active', 'ShadcnTheme' => 'disabled'], array_column($this->manager->listInstalled(), 'status', 'name'));
    }

    public function testResolveAndActivateRefusesAMisspelledTargetBeforeItsDependencies()
    {
        $downloader = $this->createMock(ArchiveDownloader::class);
        $downloader->expects($this->never())->method('download');
        $this->manager->setArchiveDownloader($downloader);
        $catalog = [
            'SECRET' => ['name' => 'SECRET', 'download' => 'https://x/s.zip', 'requires' => [['plugin' => 'Helper']]],
            'Helper' => ['name' => 'Helper', 'download' => 'https://x/h.zip'],
        ];
        $plan = [['plugin' => 'Helper', 'action' => 'install', 'download' => 'https://x/h.zip', 'min_version' => null]];

        try {
            $this->manager->setCatalog($catalog)->resolveAndActivate('Secret', 'install', 'https://x/s.zip', $plan);
            $this->fail('a misspelled target must be refused');
        } catch (ModMenuException $e) {
            $this->assertSame('The directory lists this plugin as &quot;SECRET&quot;, not &quot;Secret&quot;. Nothing was installed.', $e->getMessage());
        }

        $this->assertSame([], $this->manager->listInstalled());
    }

    public function testUpdateAllInstallsEachUpdateAndKeepsGoingPastAFailure()
    {
        $this->seedPlugin($this->active, 'Alpha', '1.0.0');
        $this->seedPlugin($this->active, 'Beta', '1.0.0');
        $this->seedPlugin($this->active, 'Gamma', '1.0.0');
        $zips = [
            'https://x/alpha.zip' => $this->makeZip('Alpha', '1.1.0'),
            'https://x/gamma.zip' => $this->makeZip('Gamma', '1.1.0'),
        ];
        $this->stubDownloads($zips);
        $catalog = [
            'Alpha' => ['version' => '1.1.0', 'download' => 'https://x/alpha.zip', 'sha256' => hash_file('sha256', $zips['https://x/alpha.zip'])],
            'Beta'  => ['version' => '1.1.0', 'download' => 'https://x/beta.zip', 'sha256' => str_repeat('0', 64)],
            'Gamma' => ['version' => '1.1.0', 'download' => 'https://x/gamma.zip', 'sha256' => hash_file('sha256', $zips['https://x/gamma.zip'])],
        ];

        $result = $this->manager->updateAll($catalog);

        $this->assertSame(['Alpha', 'Gamma'], $result['updated']);
        $this->assertSame(['Beta' => 'Unable to download the plugin archive.'], $result['failed']);
        $versions = array_column($this->manager->listInstalled(), 'version', 'name');
        $this->assertSame(['Alpha' => '1.1.0', 'Beta' => '1.0.0', 'Gamma' => '1.1.0'], $versions);
    }

    /** @dataProvider bulkModMenuDependencyPaths */
    public function testBulkChangesRefusePluginsThatNeedAModMenuUpdate(string $action, bool $installed): void
    {
        $this->seedNamespaced('ModMenu', '1.0.0');
        if ($installed) {
            $this->seedNamespaced('Alpha', '1.0.0');
        }
        $modMenu = $this->makeZip('ModMenu', '2.0.0');
        $downloader = $this->createMock(ArchiveDownloader::class);
        if ($action === 'updateAll') {
            $downloader->expects($this->once())->method('download')->with('https://x/mm.zip')->willReturn($modMenu);
        } else {
            $downloader->expects($this->never())->method('download');
        }
        $this->manager->setArchiveDownloader($downloader);
        $catalog = [
            'Alpha' => [
                'version' => '2.0.0', 'download' => 'https://x/alpha.zip', 'sha256' => str_repeat('0', 64),
                'requires' => [['plugin' => 'ModMenu', 'min_version' => '2.0.0']],
            ],
            'ModMenu' => ['version' => '2.0.0', 'download' => 'https://x/mm.zip', 'sha256' => hash_file('sha256', $modMenu)],
        ];

        $result = $action === 'updateAll'
            ? $this->manager->updateAll($catalog)
            : $this->manager->applySelected(['Alpha'], $catalog);

        $this->assertSame(['Alpha' => 'Update ModMenu first, then retry this change.'], $result['failed']);
        $this->assertSame($action === 'updateAll' ? ['ModMenu'] : [], $result['updated']);
        $versions = array_column($this->manager->listInstalled(), 'version', 'name');
        $this->assertSame($installed ? '1.0.0' : null, $versions['Alpha'] ?? null);
        $this->assertSame($action === 'updateAll' ? '2.0.0' : '1.0.0', $versions['ModMenu']);
    }

    public static function bulkModMenuDependencyPaths(): array
    {
        return [
            'update all, including the direct ModMenu update' => ['updateAll', true],
            'selected update' => ['applySelected', true],
            'selected install' => ['applySelected', false],
        ];
    }

    // ── applySelected: bulk install and update of the plugins the admin ticked ──

    public function testApplySelectedUpdatesOnlyTheTickedPlugins()
    {
        $this->seedPlugin($this->active, 'Alpha', '1.0.0');
        $this->seedPlugin($this->active, 'Beta', '1.0.0');
        $this->seedPlugin($this->active, 'Gamma', '1.0.0');
        $zips = [
            'https://x/alpha.zip' => $this->makeZip('Alpha', '1.1.0'),
            'https://x/beta.zip'  => $this->makeZip('Beta', '1.1.0'),
            'https://x/gamma.zip' => $this->makeZip('Gamma', '1.1.0'),
        ];
        $this->stubDownloads($zips);
        $catalog = [
            'Alpha' => ['version' => '1.1.0', 'download' => 'https://x/alpha.zip', 'sha256' => hash_file('sha256', $zips['https://x/alpha.zip'])],
            'Beta'  => ['version' => '1.1.0', 'download' => 'https://x/beta.zip', 'sha256' => hash_file('sha256', $zips['https://x/beta.zip'])],
            'Gamma' => ['version' => '1.1.0', 'download' => 'https://x/gamma.zip', 'sha256' => hash_file('sha256', $zips['https://x/gamma.zip'])],
        ];

        $result = $this->manager->applySelected(['Gamma', 'Alpha'], $catalog);

        $this->assertSame(['Alpha', 'Gamma'], $result['updated']);
        $this->assertSame([], $result['installed']);
        $this->assertSame([], $result['skipped']);
        $this->assertSame([], $result['failed']);
        $versions = array_column($this->manager->listInstalled(), 'version', 'name');
        $this->assertSame(['Alpha' => '1.1.0', 'Beta' => '1.0.0', 'Gamma' => '1.1.0'], $versions);
    }

    public function testApplySelectedInstallsAndUpdatesInOneRun()
    {
        $this->seedPlugin($this->active, 'Alpha', '1.0.0');
        $zips = [
            'https://x/alpha.zip' => $this->makeZip('Alpha', '1.1.0'),
            'https://x/beta.zip'  => $this->makeZip('Beta', '2.0.0'),
        ];
        $this->stubDownloads($zips);
        $catalog = [
            'Alpha' => ['version' => '1.1.0', 'download' => 'https://x/alpha.zip', 'sha256' => hash_file('sha256', $zips['https://x/alpha.zip'])],
            'Beta'  => ['version' => '2.0.0', 'download' => 'https://x/beta.zip', 'sha256' => hash_file('sha256', $zips['https://x/beta.zip'])],
        ];

        $result = $this->manager->applySelected(['Beta', 'Alpha'], $catalog);

        $this->assertSame(['Alpha'], $result['updated']);
        $this->assertSame(['Beta'], $result['installed']);
        $this->assertDirectoryExists("{$this->active}/Beta");
    }

    public function testApplySelectedInstallsATickedDependencyBeforeItsDependent()
    {
        $zips = [
            'https://x/base.zip'  => $this->makeZip('Base', '1.0.0'),
            'https://x/child.zip' => $this->makeZip('Child', '1.0.0', null, ['requires' => [['plugin' => 'Base']]]),
        ];
        $this->stubDownloads($zips);
        $catalog = [
            'Child' => ['version' => '1.0.0', 'download' => 'https://x/child.zip', 'sha256' => hash_file('sha256', $zips['https://x/child.zip']), 'requires' => [['plugin' => 'Base']]],
            'Base'  => ['version' => '1.0.0', 'download' => 'https://x/base.zip', 'sha256' => hash_file('sha256', $zips['https://x/base.zip'])],
        ];

        $result = $this->manager->applySelected(['Child', 'Base'], $catalog);

        $this->assertSame(['Base', 'Child'], $result['installed']);
        $this->assertSame([], $result['skipped']);
    }

    public function testApplySelectedSkipsAnInstallWhoseRequirementIsNotTicked()
    {
        $this->stubDownloads([
            'https://x/base.zip'  => $this->makeZip('Base', '1.0.0'),
            'https://x/child.zip' => $this->makeZip('Child', '1.0.0'),
        ]);
        $catalog = [
            'Child' => ['version' => '1.0.0', 'download' => 'https://x/child.zip', 'requires' => [['plugin' => 'Base']]],
            'Base'  => ['version' => '1.0.0', 'download' => 'https://x/base.zip'],
        ];

        $result = $this->manager->applySelected(['Child'], $catalog);

        $this->assertSame([], $result['installed']);
        $this->assertSame(['Child'], array_keys($result['skipped']));
        $this->assertStringContainsString('Base', $result['skipped']['Child']);
        $this->assertDirectoryDoesNotExist("{$this->active}/Child");
        $this->assertDirectoryDoesNotExist("{$this->active}/Base");
    }

    public function testApplySelectedSkipsAnInstallThatConflictsWithAnActivePlugin()
    {
        $this->seedPlugin($this->active, 'OldTheme', '1.0.0');
        $this->stubDownloads(['https://x/theme.zip' => $this->makeZip('Theme', '1.0.0')]);
        $catalog = ['Theme' => ['version' => '1.0.0', 'download' => 'https://x/theme.zip', 'conflicts' => ['OldTheme']]];

        $result = $this->manager->applySelected(['Theme'], $catalog);

        $this->assertSame([], $result['installed']);
        $this->assertStringContainsString('OldTheme', $result['skipped']['Theme']);
        $this->assertDirectoryDoesNotExist("{$this->active}/Theme");
        $this->assertDirectoryExists("{$this->active}/OldTheme");
    }

    public function testApplySelectedSkipsUnlistedMisspelledAndUpToDateNames()
    {
        $this->seedPlugin($this->active, 'Alpha', '1.1.0');
        $zip = $this->makeZip('Beta', '1.0.0');
        $this->stubDownloads(['https://x/beta.zip' => $zip]);
        $catalog = [
            'Alpha' => ['version' => '1.1.0', 'download' => 'https://x/alpha.zip'],
            'Beta'  => ['version' => '1.0.0', 'download' => 'https://x/beta.zip', 'sha256' => hash_file('sha256', $zip)],
        ];

        $result = $this->manager->applySelected(['Alpha', 'beta', 'Nope', '../etc', 'Beta', 'Beta'], $catalog);

        $this->assertSame(['Beta'], $result['installed']);
        $this->assertSame([], $result['updated']);
        $this->assertSame(['Alpha', 'beta', 'Nope', '../etc'], array_keys($result['skipped']));
        $this->assertDirectoryExists("{$this->active}/Beta");
    }

    public function testApplySelectedSkipsACaseVariantOfAPluginWithAnUpdate()
    {
        $this->seedPlugin($this->active, 'Alpha', '1.0.0');
        $this->stubDownloads(['https://x/alpha.zip' => $this->makeZip('Alpha', '1.1.0')]);
        $catalog = ['Alpha' => ['version' => '1.1.0', 'download' => 'https://x/alpha.zip']];

        $result = $this->manager->applySelected(['ALPHA'], $catalog);

        $this->assertSame([], $result['updated']);
        $this->assertStringContainsString('lists this plugin as &quot;Alpha&quot;', $result['skipped']['ALPHA']);
    }

    public function testApplySelectedRefusesEverythingWhenNothingIsTicked()
    {
        $this->expectException(\Kanboard\Plugin\ModMenu\Exception\ModMenuException::class);
        $this->manager->applySelected([], ['Alpha' => ['version' => '1.0.0', 'download' => 'https://x/a.zip']]);
    }

    public function testApplySelectedUpdatesModMenuLast()
    {
        $this->seedPlugin($this->active, 'ModMenu', '1.0.0');
        $this->seedPlugin($this->active, 'Alpha', '1.0.0');
        $order = [];
        $downloader = $this->createMock(ArchiveDownloader::class);
        $zips = ['https://x/mm.zip' => $this->makeZip('ModMenu', '1.1.0'), 'https://x/alpha.zip' => $this->makeZip('Alpha', '1.1.0')];
        $downloader->method('download')->willReturnCallback(function (string $url) use ($zips, &$order): string {
            $order[] = $url;
            $path = tempnam($this->root, 'download-');
            copy($zips[$url], $path);
            return $path;
        });
        $this->manager->setArchiveDownloader($downloader);
        $catalog = [
            'ModMenu' => ['version' => '1.1.0', 'download' => 'https://x/mm.zip', 'sha256' => hash_file('sha256', $zips['https://x/mm.zip'])],
            'Alpha'   => ['version' => '1.1.0', 'download' => 'https://x/alpha.zip', 'sha256' => hash_file('sha256', $zips['https://x/alpha.zip'])],
        ];

        $result = $this->manager->applySelected(['ModMenu', 'Alpha'], $catalog);

        $this->assertSame(['https://x/alpha.zip', 'https://x/mm.zip'], $order);
        $this->assertSame(['Alpha', 'ModMenu'], $result['updated']);
    }

    // ── conflict gate helpers ──────────────────────────────────────────────

    public function testActiveConflictsAlsoHonoursCatalogDeclaredConflicts()
    {
        // Installing "New" from Browse: the conflict is declared only in the catalog entry.
        $this->seedPlugin($this->active, 'Alpha', '1.0.0');
        $this->seedPlugin($this->disabled, 'Beta', '1.0.0');
        $this->assertSame(['Alpha'], $this->manager->activeConflicts('New', ['Alpha', 'Beta']));
        $this->assertSame([], $this->manager->activeConflicts('New'));
    }

    public function testActiveConflictsIncludesCatalogReplacementsForUninstalledPlugin()
    {
        $this->seedPlugin($this->active, 'BattleLobby', '1.0.0');
        $this->seedPlugin($this->active, 'ShadcnTheme', '1.3.0');
        $this->seedPlugin($this->disabled, 'OldTheme', '1.0.0');

        $this->assertSame(
            ['BattleLobby', 'ShadcnTheme'],
            $this->manager->activeConflicts('Harbor', ['BattleLobby'], ['ShadcnTheme', 'OldTheme'])
        );
    }

    public function testDisableConflictsParksEveryActiveConflict()
    {
        $this->seedPluginWithDeps($this->disabled, 'Theme', '1.0.0', [], [], ['OtherTheme', 'ThirdTheme']);
        $this->seedPlugin($this->active, 'OtherTheme', '1.0.0');
        $this->seedPlugin($this->active, 'ThirdTheme', '1.0.0');
        $this->seedPlugin($this->active, 'Bystander', '1.0.0');

        $this->assertSame(['OtherTheme', 'ThirdTheme'], $this->manager->disableConflicts('Theme'));

        $this->assertSame([], $this->manager->activeConflicts('Theme'));
        $this->assertDirectoryExists("{$this->disabled}/OtherTheme");
        $this->assertDirectoryExists("{$this->disabled}/ThirdTheme");
        $this->assertDirectoryExists("{$this->active}/Bystander");
    }

    public function testConflictInstallFailureReEnablesEveryDisabledConflict()
    {
        $this->seedPlugin($this->active, 'Rival', '1.0.0');
        $url = 'https://x/harbor.zip';
        $this->stubDownloads([$url => '']);
        $this->manager->setCatalog([
            'Harbor' => ['name' => 'Harbor', 'download' => $url, 'sha256' => str_repeat('0', 64), 'conflicts' => ['Rival']],
        ]);

        try {
            $this->manager->resolveConflictsAndActivate('Harbor', 'install', $url, [], ['Rival']);
            $this->fail('Expected the failed download to abort conflict resolution.');
        } catch (ModMenuException $e) {
            $this->assertSame(
                "Couldn't install Harbor. The requirements it added were turned off again. Unable to download the plugin archive.",
                $e->getMessage()
            );
        }

        $this->assertSame('active', array_column($this->manager->listInstalled(), 'status', 'name')['Rival']);
        $this->assertDirectoryDoesNotExist("{$this->active}/Harbor");
    }

    private function installWithRequirements(bool $targetAvailable = false): array
    {
        $alphaUrl = 'https://x/alpha.zip';
        $targetUrl = 'https://x/target.zip';
        $alpha = $this->makeZip('Alpha', '2.0.0');
        $this->seedPlugin($this->disabled, 'Beta', '1.0.0');
        $target = $targetAvailable ? $this->makeZip('Target', '1.0.0') : null;
        $this->stubDownloads([$alphaUrl => $alpha, $targetUrl => $target]);
        $this->manager->setCatalog([
            'Alpha' => ['name' => 'Alpha', 'download' => $alphaUrl, 'sha256' => hash_file('sha256', $alpha)],
            'Target' => ['name' => 'Target', 'download' => $targetUrl, 'sha256' => $target === null ? str_repeat('0', 64) : hash_file('sha256', $target)],
        ]);

        return [$targetUrl, [
            ['plugin' => 'Alpha', 'action' => 'install', 'download' => $alphaUrl],
            ['plugin' => 'Beta', 'action' => 'enable'],
        ], $alpha];
    }

    public function testSuccessfulInstallLeavesNoJournal(): void
    {
        $dir = $this->recoveryJournalDir();
        [$url, $plan] = $this->installWithRequirements(targetAvailable: true);

        $this->manager->resolveAndActivate('Target', 'install', $url, $plan);

        $this->assertSame(
            ['Alpha' => 'active', 'Beta' => 'active', 'Target' => 'active'],
            array_column($this->manager->listInstalled(), 'status', 'name')
        );
        $this->assertSame([], OperationJournal::pending($dir));
    }

    public function testCommittedInstallJournalIsFinishedNotUndone(): void
    {
        $dir = $this->recoveryJournalDir();
        $manager = new MigrationTestPluginManager($this->container);
        $this->manager = $manager->setDirectories($this->active, $this->disabled);
        [$url, $plan] = $this->installWithRequirements(targetAvailable: true);
        $interrupted = new RuntimeException('Worker stopped after the commit.');
        $manager->onJournalRecorded = static function (array $step) use ($interrupted): void {
            if ($step['op'] === 'commit') {
                throw $interrupted;
            }
        };

        $caught = null;
        try {
            $manager->resolveAndActivate('Target', 'install', $url, $plan);
        } catch (RuntimeException $e) {
            $caught = $e;
        }
        $this->assertSame($interrupted, $caught, 'Expected the worker to stop before closing the committed journal.');

        $this->assertSame(['An interrupted ModMenu change was finished: Target, Alpha, Beta.'], $manager->recoverInterrupted());
        $this->assertSame(
            ['Alpha' => 'active', 'Beta' => 'active', 'Target' => 'active'],
            array_column($manager->listInstalled(), 'status', 'name')
        );
        $this->assertSame([], OperationJournal::pending($dir));
    }

    /** @dataProvider activationCleanupPaths */
    public function testCommittedActivationRetiresPreviousCopy(bool $interrupt): void
    {
        $previous = $this->active . '/.modmenu-previous-Alpha';
        $swap = new class($this->active) extends PluginSwap {
            public int $discardAttempts = 0;

            protected function discard(string $dir): bool
            {
                return ++$this->discardAttempts > 1 && parent::discard($dir);
            }
        };
        $manager = new class($this->container) extends MigrationTestPluginManager {
            public PluginSwap $activeSwap;

            protected function activeSwap(): PluginSwap
            {
                return $this->activeSwap;
            }
        };
        $manager->activeSwap = $swap;
        $this->manager = $manager->setDirectories($this->active, $this->disabled);
        $this->seedNamespaced('Alpha', '1.0.0');
        $this->seedPlugin($this->disabled, 'Target', '1.0.0', ['requires' => [['plugin' => 'Alpha', 'min_version' => '2.0.0']]]);
        $update = $this->makeZip('Alpha', '2.0.0');
        $url = 'https://x/alpha.zip';
        $this->stubDownloads([$url => $update]);
        $manager->setCatalog(['Alpha' => ['download' => $url, 'version' => '2.0.0', 'sha256' => hash_file('sha256', $update)]]);
        $plan = [['plugin' => 'Alpha', 'action' => 'update', 'download' => $url]];
        $interruption = new RuntimeException('Worker stopped after the commit.');
        if ($interrupt) {
            $manager->onJournalRecorded = static function (array $step) use ($interruption): void {
                if ($step['op'] === 'commit') {
                    throw $interruption;
                }
            };
            try {
                $manager->resolveAndActivate('Target', 'enable', '', $plan);
                $this->fail('Expected the activation to stop after committing.');
            } catch (RuntimeException $e) {
                $this->assertSame($interruption, $e);
            }
            $this->assertDirectoryExists($previous);
            $manager->onJournalRecorded = null;
            $this->assertSame(['An interrupted ModMenu change was finished: Target, Alpha.'], $manager->recoverInterrupted());
        } else {
            $manager->resolveAndActivate('Target', 'enable', '', $plan);
        }

        $this->assertSame(2, $swap->discardAttempts);
        $this->assertDirectoryDoesNotExist($previous);
        $this->assertSame([], OperationJournal::pending($this->recoveryJournalDir()));

        $this->seedPlugin($this->active, 'Legacy', '1.0.0', ['deprecated' => ['superseded_by' => 'Successor']]);
        $this->seedPlugin($this->disabled, 'Successor', '2.0.0', ['requires' => [['plugin' => 'Alpha', 'min_version' => '3.0.0']]]);
        $nextUpdate = $this->makeZip('Alpha', '3.0.0');
        $this->stubDownloads([$url => $nextUpdate]);
        $this->assertSame('Successor', $manager->migrate('Legacy', [
            'Alpha' => ['download' => $url, 'version' => '3.0.0', 'sha256' => hash_file('sha256', $nextUpdate)],
        ], true));
        $this->assertSame('3.0.0', $manager->installedMap()['Alpha']['version']);
    }

    public static function activationCleanupPaths(): iterable
    {
        yield 'during activation' => [false];
        yield 'during committed recovery' => [true];
    }

    public function testFailedInstallDisablesTheRequirementsItInstalled(): void
    {
        $dir = $this->recoveryJournalDir();
        [$url, $plan] = $this->installWithRequirements();

        try {
            $this->manager->resolveAndActivate('Target', 'install', $url, $plan);
            $this->fail('Expected the target download to fail.');
        } catch (ModMenuException $e) {
            $this->assertStringContainsString('Unable to download the plugin archive.', $e->getMessage());
        }

        $this->assertDirectoryDoesNotExist($this->active . '/Alpha');
        $this->assertDirectoryDoesNotExist($this->active . '/Beta');
        $this->assertFileExists($this->disabled . '/Alpha/Plugin.php');
        $this->assertFileExists($this->disabled . '/Beta/Plugin.php');
        $this->assertSame([], OperationJournal::pending($dir));
    }

    public function testFailedInstallKeepsUpdatedRequirements(): void
    {
        $dir = $this->recoveryJournalDir();
        [$url, $plan] = $this->installWithRequirements();
        $this->seedNamespaced('Alpha', '1.0.0');
        $plan[0]['action'] = 'update';

        try {
            $this->manager->resolveAndActivate('Target', 'install', $url, $plan);
            $this->fail('Expected the target download to fail.');
        } catch (ModMenuException $e) {
            $this->assertStringContainsString('Unable to download the plugin archive.', $e->getMessage());
        }

        $installed = $this->manager->installedMap();
        $this->assertSame('2.0.0', $installed['Alpha']['version']);
        $this->assertSame('active', $installed['Alpha']['status']);
        $this->assertSame('disabled', $installed['Beta']['status']);
        $this->assertSame([], OperationJournal::pending($dir));
    }

    /** @dataProvider modMenuDependencyActivationPaths */
    public function testActivationRefusesAModMenuDependencySwapBeforeAnyChange(bool $withConflict, bool $modMenuInstalled): void
    {
        $this->seedPlugin($this->disabled, 'Beta', '1.0.0');
        $this->seedPlugin($this->active, 'Rival', '1.0.0');
        if ($modMenuInstalled) {
            $this->seedNamespaced('ModMenu', '1.0.0');
        }
        $catalog = [
            'ModMenu' => ['version' => '2.0.0', 'download' => 'https://x/mm.zip', 'sha256' => str_repeat('0', 64)],
            'Target' => ['version' => '1.0.0', 'download' => 'https://x/target.zip', 'sha256' => str_repeat('0', 64)],
        ];
        $requires = [['plugin' => 'Beta'], ['plugin' => 'modmenu', 'min_version' => '2.0.0']];
        $plan = $this->manager->forwardCheck($requires, $catalog)['plan'];
        $this->assertSame(['enable', $modMenuInstalled ? 'update' : 'install'], array_column($plan, 'action'));
        $downloader = $this->createMock(ArchiveDownloader::class);
        $downloader->expects($this->never())->method('download');
        $this->manager->setArchiveDownloader($downloader)->setCatalog($catalog);
        $before = $this->manager->installedMap();

        try {
            if ($withConflict) {
                $this->manager->resolveConflictsAndActivate('Target', 'install', $catalog['Target']['download'], $plan, ['Rival']);
            } else {
                $this->manager->resolveAndActivate('Target', 'install', $catalog['Target']['download'], $plan);
            }
            $this->fail('A dependency plan that installs or updates ModMenu must be refused.');
        } catch (ModMenuException $e) {
            $this->assertSame('Update ModMenu first, then retry this change.', $e->getMessage());
        }

        $this->assertSame($before, $this->manager->installedMap());
    }

    public static function modMenuDependencyActivationPaths(): array
    {
        return [
            'dependency confirmation updates ModMenu' => [false, true],
            'conflict confirmation updates ModMenu' => [true, true],
            'dependency confirmation installs ModMenu' => [false, false],
        ];
    }

    /** @dataProvider activationPaths */
    public function testInstallRecordsDependencySwapBeforeRenaming(bool $withConflict): void
    {
        $dir = $this->recoveryJournalDir();
        $manager = new MigrationTestPluginManager($this->container);
        $this->manager = $manager->setDirectories($this->active, $this->disabled);
        [$url, $plan] = $this->installWithRequirements();
        $this->seedNamespaced('Alpha', '1.0.0');
        $plan[0]['action'] = 'update';
        $recorded = [];
        $manager->onJournalRecorded = function (array $step) use ($dir, &$recorded): void {
            if ($step['op'] === 'repair_swap') {
                $journal = OperationJournal::load($dir, OperationJournal::pending($dir)[0], $this->journalKeyFile());
                $recorded[] = [$journal->steps()[array_key_last($journal->steps())], $this->manager->installedMap()['Alpha']['version']];
            }
        };

        try {
            if ($withConflict) {
                $this->seedNamespaced('Rival', '1.0.0');
                $manager->resolveConflictsAndActivate('Target', 'install', $url, $plan, ['Rival']);
            } else {
                $manager->resolveAndActivate('Target', 'install', $url, $plan);
            }
            $this->fail('Expected the target download to fail.');
        } catch (ModMenuException $e) {
            $this->assertStringContainsString('Unable to download the plugin archive.', $e->getMessage());
        }

        $this->assertSame([[['op' => 'repair_swap', 'name' => 'Alpha'], '1.0.0']], $recorded);
        $this->assertSame('2.0.0', $manager->installedMap()['Alpha']['version']);
        $this->assertSame([], OperationJournal::pending($dir));
    }

    public static function activationPaths(): iterable
    {
        yield 'dependency resolution' => [false];
        yield 'conflict resolution' => [true];
    }

    /** @dataProvider interruptedDependencySwaps */
    public function testInterruptedDependencyUpdateRecovery(?string $published, string $expected, bool $keepPrevious): void
    {
        $dir = $this->recoveryJournalDir();
        $previous = $this->active . '/.modmenu-previous-Alpha';
        $this->seedNamespaced('Alpha', '1.0.0');
        rename($this->active . '/Alpha', $previous);
        if ($published !== null) {
            $this->seedNamespaced('Alpha', $published);
        }

        for ($attempt = 0; $attempt < 2; $attempt++) {
            // Run the same undo against the initial and already-repaired folders.
            OperationJournal::begin($dir, ['Target', 'Alpha'], $this->journalKeyFile())
                ->record(['op' => 'repair_swap', 'name' => 'Alpha']);
            $this->assertSame(['An interrupted ModMenu change was rolled back: Target, Alpha.'], $this->manager->recoverInterrupted());
            $this->assertSame($expected, $this->manager->installedMap()['Alpha']['version']);
            $this->assertSame($keepPrevious, is_dir($previous));
            $this->assertSame([], OperationJournal::pending($dir));
        }
    }

    public static function interruptedDependencySwaps(): iterable
    {
        yield 'between renames' => [null, '1.0.0', false];
        yield 'after publishing a newer copy' => ['2.0.0', '2.0.0', false];
        yield 'after publishing the same version' => ['1.0.0', '1.0.0', true];
        yield 'after publishing an older version' => ['0.9.0', '0.9.0', true];
    }

    /** @dataProvider failedActivationActions */
    #[\PHPUnit\Framework\Attributes\DataProvider('failedActivationActions')]
    public function testFailedActivationContinuesRollbackWhenAnUndoFails(string $action, string $message): void
    {
        $dir = $this->recoveryJournalDir();
        $manager = new MigrationTestPluginManager($this->container);
        $this->manager = $manager->setDirectories($this->active, $this->disabled);
        [$url, $plan, $alpha] = $this->installWithRequirements();
        $blocked = $this->disabled . '/Beta';
        $cause = new ModMenuException('Target activation failed.');
        $fail = static function () use ($blocked, $cause): never {
            touch($blocked);
            throw $cause;
        };
        $downloader = $this->createMock(ArchiveDownloader::class);
        $downloader->method('download')->willReturnCallback(static function (string $download) use ($url, $alpha, $fail): string {
            if ($download === $url) {
                $fail();
            }
            return $alpha;
        });
        $manager->setArchiveDownloader($downloader);
        if ($action === 'enable') {
            $this->seedPlugin($this->disabled, 'Target', '1.0.0');
            $manager->beforeEnable = static function (string $name) use ($fail): void {
                if ($name === 'Target') {
                    $fail();
                }
            };
        }

        try {
            $manager->resolveAndActivate('Target', $action, $url, $plan);
            $this->fail('Expected activation to fail.');
        } catch (ModMenuException $e) {
            $pending = OperationJournal::pending($dir);
            $this->assertCount(1, $pending);
            [$id] = $pending;
            $this->assertSame(
                $message . ' Target activation failed. Could not restore &quot;Beta&quot;: modmenu_disabled/Beta is in the way. Move it out of the way, then retry.'
                . " Open ModMenu's Installed page to retry the repair (journal $id).",
                $e->getMessage()
            );
            $this->assertSame($cause, $e->getPrevious());
        }

        $this->assertFileExists($this->disabled . '/Alpha/Plugin.php');
        $this->assertDirectoryExists($this->active . '/Beta');

        unlink($blocked);
        $this->assertSame(['An interrupted ModMenu change was rolled back: Target, Alpha, Beta.'], $manager->recoverInterrupted());
        $this->assertFileExists($this->disabled . '/Beta/Plugin.php');
        $this->assertSame([], OperationJournal::pending($dir));
    }

    public static function failedActivationActions(): iterable
    {
        yield 'install' => ['install', "Couldn't install Target, and turning its requirements off again failed."];
        yield 'enable' => ['enable', "Couldn't enable Target, and rolling back the change failed."];
    }

    public function testFailedConflictInstallReenablesConflictsAndDisablesRequirements(): void
    {
        $dir = $this->recoveryJournalDir();
        [$url, $plan] = $this->installWithRequirements();
        $this->seedPlugin($this->active, 'Rival', '1.0.0');
        $this->seedPlugin($this->active, 'OtherRival', '1.0.0');

        try {
            $this->manager->resolveConflictsAndActivate('Target', 'install', $url, $plan, ['Rival', 'OtherRival']);
            $this->fail('Expected the target download to fail.');
        } catch (ModMenuException $e) {
            $this->assertStringContainsString('Unable to download the plugin archive.', $e->getMessage());
        }

        $this->assertSame(
            ['Alpha' => 'disabled', 'Beta' => 'disabled', 'OtherRival' => 'active', 'Rival' => 'active'],
            array_column($this->manager->listInstalled(), 'status', 'name')
        );
        $this->assertSame([], OperationJournal::pending($dir));
    }

    public function testInterruptedInstallIsRecovered(): void
    {
        $dir = $this->recoveryJournalDir();
        [$url, $plan, $alpha] = $this->installWithRequirements();
        $downloader = $this->createMock(ArchiveDownloader::class);
        $savedDir = $dir . '-interrupted';
        $downloader->method('download')->willReturnCallback(function (string $download) use ($url, $alpha, $dir, $savedDir): string {
            if ($download !== $url) {
                return $alpha;
            }

            if (OperationJournal::pending($dir) !== []) {
                // Interrupt close before it can unlink the journal.
                rename($dir, $savedDir);
            }
            throw new ModMenuException('Target download interrupted.');
        });
        $this->manager->setArchiveDownloader($downloader);

        try {
            $this->manager->resolveAndActivate('Target', 'install', $url, $plan);
            $this->fail('Expected the target download to fail.');
        } catch (ModMenuException $e) {
            $this->assertStringContainsString('Target download interrupted.', $e->getMessage());
        }

        $this->assertCount(1, OperationJournal::pending($savedDir), 'The install must publish an undo journal before downloading the target.');
        // Restore the open journal and the folders as they were when the worker stopped.
        $this->manager->enable('Alpha');
        $this->manager->enable('Beta');
        $this->seedNamespaced('Target', '1.0.0');
        rename($savedDir, $dir);

        $this->assertSame(['An interrupted ModMenu change was rolled back: Target, Alpha, Beta.'], $this->manager->recoverInterrupted());
        $this->assertSame(
            ['Alpha' => 'disabled', 'Beta' => 'disabled', 'Target' => 'disabled'],
            array_column($this->manager->listInstalled(), 'status', 'name')
        );
        $this->assertSame([], OperationJournal::pending($dir));
    }

    public function testFailedConflictInstallRemovesTheDisabledDirectoryItCreated(): void
    {
        $dir = $this->recoveryJournalDir();
        rmdir($this->disabled);
        $this->seedPlugin($this->active, 'Rival', '1.0.0');
        $url = 'https://x/target.zip';
        $this->stubDownloads([]);
        $this->manager->setCatalog([
            'Target' => ['name' => 'Target', 'download' => $url, 'sha256' => str_repeat('0', 64)],
        ]);

        try {
            $this->manager->resolveConflictsAndActivate('Target', 'install', $url, [], ['Rival']);
            $this->fail('Expected the target download to fail.');
        } catch (ModMenuException $e) {
            $this->assertStringContainsString('Unable to download the plugin archive.', $e->getMessage());
        }

        $this->assertDirectoryExists($this->active . '/Rival');
        $this->assertDirectoryDoesNotExist($this->disabled);
        $this->assertSame([], OperationJournal::pending($dir));
    }

    public function testConflictInstallPreflightFailureDoesNotDisableAConflict()
    {
        $this->seedPlugin($this->active, 'Rival', '1.0.0');
        $url = 'https://x/harbor.zip';
        $downloader = $this->createMock(ArchiveDownloader::class);
        $downloader->expects($this->never())->method('download');
        $this->manager->setArchiveDownloader($downloader)->setCatalog([
            'Harbor' => ['name' => 'Harbor', 'download' => $url, 'sha256' => 'invalid'],
        ]);

        try {
            $this->manager->resolveConflictsAndActivate('Harbor', 'install', $url, [], ['Rival']);
            $this->fail('Expected the invalid checksum to abort conflict resolution.');
        } catch (ModMenuException $e) {
            $this->assertSame('The directory lists an invalid checksum for this plugin. Nothing was installed.', $e->getMessage());
        }

        $this->assertSame('active', array_column($this->manager->listInstalled(), 'status', 'name')['Rival']);
    }

    public function testConflictResolutionRefusesAConflictThatAppearsAfterLocksAreChosen()
    {
        $this->seedPlugin($this->active, 'Rival', '1.0.0');
        $this->seedPlugin($this->active, 'LateRival', '1.0.0');
        $manager = new class ($this->container) extends PluginManager {
            private int $checks = 0;

            public function activeConflicts(string $name, array $declared = [], array $replaces = []): array
            {
                return ++$this->checks === 1 ? ['Rival'] : ['Rival', 'LateRival'];
            }
        };
        $manager->setDirectories($this->active, $this->disabled)->setCatalog([]);

        try {
            $manager->resolveConflictsAndActivate('Target', 'enable', '', []);
            $this->fail('Expected the changed conflict set to be refused.');
        } catch (ModMenuException $e) {
            $this->assertSame('Plugin conflicts changed; try again.', $e->getMessage());
        }

        $statuses = array_column($manager->listInstalled(), 'status', 'name');
        $this->assertSame('active', $statuses['Rival']);
        $this->assertSame('active', $statuses['LateRival']);
    }

    // ── concurrent installs ───────────────────────────────────────────────

    private function pluginLockPath(string $name): string
    {
        return $this->active . '/.modmenu-state/locks/' . hash('sha256', strtolower($name)) . '.lock';
    }

    public function testPluginLockLivesInStateFolder(): void
    {
        $path = $this->pluginLockPath('Alpha');
        $this->manager->withPluginLocks(['Alpha'], function () use ($path): void {
            $this->assertFileExists($path);
            $this->assertSame(0600, fileperms($path) & 0777);
            $this->assertSame(0700, fileperms(dirname($path)) & 0777);
        });
    }

    public function testReopeningExistingLockIsWritableAndPreservesContents(): void
    {
        $path = $this->root . '/test.lock';
        $failed = static fn () => new RuntimeException('Could not open test lock.');
        $handle = SecureFile::openLockFile($path, $failed, $failed);
        try {
            $this->assertSame(1, fwrite($handle, 'x'));
        } finally {
            fclose($handle);
        }

        $handle = SecureFile::openLockFile($path, $failed, $failed);
        try {
            $this->assertMatchesRegularExpression('/[+wcxa]/', stream_get_meta_data($handle)['mode']);
            $this->assertTrue(flock($handle, LOCK_EX | LOCK_NB));
            $this->assertSame('x', file_get_contents($path));
        } finally {
            fclose($handle);
        }
    }

    public function testLockIgnoresDataDirLockFiles(): void
    {
        $legacyLock = $this->root . '/.modmenu-install-' . hash('sha256', 'alpha') . '.lock';
        touch($legacyLock);
        $second = (new PluginManager($this->container))->setDirectories($this->active, $this->disabled);

        $this->manager->withPluginLocks(['Alpha'], function () use ($legacyLock, $second): void {
            $this->assertTrue(unlink($legacyLock));
            $this->assertTrue(touch($legacyLock));
            $this->expectException(ModMenuException::class);
            $this->expectExceptionCode(2);
            $second->withPluginLocks(['Alpha'], fn () => null);
        });
    }

    /** @dataProvider unsafePluginLockFiles */
    #[\PHPUnit\Framework\Attributes\DataProvider('unsafePluginLockFiles')]
    public function testUnsafeLockFileIsRefused(string $type): void
    {
        $path = $this->pluginLockPath('Alpha');
        mkdir(dirname($path), 0700, true);
        if ($type === 'symlink') {
            $target = $this->root . '/lock-target';
            touch($target);
            chmod($target, 0600);
            symlink($target, $path);
        } elseif ($type === 'directory') {
            mkdir($path, 0700);
        } else {
            touch($path);
            chmod($path, 0644);
        }
        $this->assertUnsafePluginLockIsRefused();
    }

    public function testOwnershipForeignLockFolderIsRefused(): void
    {
        fclose($this->openInstallLock('Alpha'));
        $this->changeToForeignOwner(dirname($this->pluginLockPath('Alpha')));
        $this->assertUnsafePluginLockIsRefused();
    }

    public function testOwnershipForeignLockFileIsRefused(): void
    {
        fclose($this->openInstallLock('Alpha'));
        $this->changeToForeignOwner($this->pluginLockPath('Alpha'));
        $this->assertUnsafePluginLockIsRefused();
    }

    public function testUnsafeStateFolderIsReportedWhenAcquiringPluginLock(): void
    {
        mkdir($this->active . '/.modmenu-state', 0755);
        $this->assertUnsafePluginLockIsRefused('.modmenu-state');
    }

    private function assertUnsafePluginLockIsRefused(string $path = '.modmenu-state/locks'): void
    {
        $this->seedPlugin($this->active, 'Alpha', '1.0.0');
        $plugin = $this->active . '/Alpha';
        $before = $this->manager->installedMap();
        $contents = file_get_contents($plugin . '/Plugin.php');

        try {
            $this->manager->disable('Alpha');
            $this->fail('Expected the unsafe lock path to be refused.');
        } catch (ModMenuException $e) {
            $message = "ModMenu couldn't use $path in the plugins folder. Check that it is owned by the web server user and has private permissions, then reload.";
            $this->assertSame(htmlspecialchars($message), $e->getMessage());
        }
        $this->assertSame($before, $this->manager->installedMap());
        $this->assertSame($contents, file_get_contents($plugin . '/Plugin.php'));
        $this->assertDirectoryDoesNotExist($this->disabled . '/Alpha');
    }

    public static function unsafePluginLockFiles(): iterable
    {
        yield 'symlink' => ['symlink'];
        yield 'directory' => ['directory'];
        yield 'mode 0644' => ['mode 0644'];
    }

    private function openInstallLock(string $name = 'Harbor')
    {
        $path = $this->pluginLockPath($name);
        $dir = dirname($path);
        if (! is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        $lock = fopen($path, 'c');
        $this->assertIsResource($lock);
        chmod($path, 0600);
        return $lock;
    }

    public function testFooAndfooShareOneLock(): void
    {
        $url = 'https://x/foo.zip';
        $zip = $this->makeZip('foo', '1.0.0');
        $this->stubDownloads([$url => $zip]);
        $this->manager->setCatalog(['foo' => ['download' => $url, 'sha256' => hash_file('sha256', $zip)]]);
        $holder = (new PluginManager($this->container))->setDirectories($this->active, $this->disabled);
        $refused = null;

        $holder->withPluginLocks(['Foo'], function () use ($url, &$refused): void {
            try {
                $this->manager->installFromUrl($url, 'foo');
            } catch (ModMenuException $e) {
                $refused = $e->getMessage();
            }
        });

        $this->assertSame('foo is busy with another ModMenu action. Try again in a moment.', $refused);
        $this->assertDirectoryDoesNotExist($this->active . '/foo');
        $this->assertSame('foo', $this->manager->installFromUrl($url, 'foo'));
    }

    public function testWithPluginLocksInOppositeOrdersRefusesInsteadOfDeadlocking(): void
    {
        $second = (new PluginManager($this->container))->setDirectories($this->active, $this->disabled);
        $refused = null;

        $result = $this->manager->withPluginLocks(['B', 'A'], function () use ($second, &$refused) {
            try {
                $second->withPluginLocks(['A', 'B'], fn () => $this->fail('Both sets were locked twice.'));
            } catch (ModMenuException $e) {
                $refused = $e->getMessage();
            }
            return 'held';
        });

        $this->assertSame('held', $result);
        $this->assertSame('A is busy with another ModMenu action. Try again in a moment.', $refused);
        $this->assertSame('free', $second->withPluginLocks(['A', 'B'], fn () => 'free'));
    }

    public function testLocksAcquiredInSortedOrder(): void
    {
        $spy = (new LockOrderSpyPluginManager($this->container))->setDirectories($this->active, $this->disabled);

        $spy->withPluginLocks(['zeta', 'Alpha', 'mid', 'ZETA'], fn () => null);

        $this->assertSame(['alpha', 'mid', 'zeta'], array_map('strtolower', $spy->acquired));
    }

    public function testPluginLocksRefuseAnInvalidName(): void
    {
        foreach (['bad-name', '', '../x'] as $name) {
            try {
                $this->manager->withPluginLocks(['Good', $name], fn () => $this->fail('Locked ' . $name));
                $this->fail('Expected ' . $name . ' to be refused.');
            } catch (ModMenuException $e) {
                $this->assertSame('Invalid plugin name.', $e->getMessage());
            }
        }
    }

    public function testResolveAndActivateHoldsEveryPlanLock(): void
    {
        $this->seedPlugin($this->disabled, 'Cal', '1.1.0');
        $this->seedPluginWithDeps($this->disabled, 'Dep', '1.0.0', [['plugin' => 'Cal', 'min_version' => '1.1.0']]);
        $plan = [['plugin' => 'Cal', 'action' => 'enable', 'download' => null, 'min_version' => '1.1.0']];
        $manager = (new MigrationTestPluginManager($this->container))->setDirectories($this->active, $this->disabled);
        $refused = null;
        $manager->beforeEnable = function (string $name) use (&$refused): void {
            if ($name !== 'Cal') {
                return;
            }
            try {
                $this->manager->enable('Dep');
            } catch (ModMenuException $e) {
                $refused = $e->getMessage();
            }
        };

        $manager->resolveAndActivate('Dep', 'enable', '', $plan);

        $this->assertSame('Dep is busy with another ModMenu action. Try again in a moment.', $refused);
        $this->assertDirectoryExists($this->active . '/Cal');
        $this->assertDirectoryExists($this->active . '/Dep');
    }

    public function testMigrationRefusesAPlanThatGrowsAfterLocking(): void
    {
        $this->seedPlugin($this->active, 'ShadcnTheme', '1.3.0', ['deprecated' => ['superseded_by' => 'Harbor']]);
        $this->seedPlugin($this->disabled, 'Harbor', '2.0.0');
        $this->seedPlugin($this->disabled, 'Extra', '1.0.0');
        $manager = new class ($this->container) extends PluginManager {
            public int $checks = 0;

            public function migrationCheck(string $old, string $successor, array $catalog): array
            {
                $check = parent::migrationCheck($old, $successor, $catalog);
                if (++$this->checks > 1) {
                    $check['plan'][] = ['plugin' => 'Extra', 'action' => 'enable', 'download' => null, 'min_version' => null];
                }
                return $check;
            }
        };
        $manager->setDirectories($this->active, $this->disabled);
        $before = $manager->installedMap();

        try {
            $manager->migrate('ShadcnTheme', [], true);
            $this->fail('Expected the grown plan to be refused.');
        } catch (ModMenuException $e) {
            $this->assertSame(PluginManager::MIGRATION_PLAN_CHANGED, $e->getCode());
            $this->assertSame(PluginManager::MIGRATION_PLAN_CHANGED_MESSAGE, $e->getMessage());
        }
        $this->assertSame($before, $manager->installedMap());
        $this->assertSame('free', $this->manager->withPluginLocks(['ShadcnTheme', 'Harbor', 'Extra'], fn () => 'free'));
    }

    public function testDisabledInstallRefusesToProceedWhilePluginLockIsHeld()
    {
        $url = 'https://x/harbor.zip';
        $zip = $this->makeZip('Harbor', '2.0.0');
        $this->stubDownloads([$url => $zip]);
        $this->manager->setCatalog(['Harbor' => ['download' => $url, 'sha256' => hash_file('sha256', $zip)]]);
        $lock = $this->openInstallLock();

        try {
            $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB));
            try {
                $this->manager->installFromUrl($url, 'Harbor', true);
                $this->fail('Expected the competing install to be refused.');
            } catch (ModMenuException $e) {
                $this->assertSame('Harbor is busy with another ModMenu action. Try again in a moment.', $e->getMessage());
            }
            $this->assertDirectoryDoesNotExist($this->disabled . '/Harbor');
        } finally {
            fclose($lock);
        }

        $this->assertSame('Harbor', $this->manager->installFromUrl($url, 'Harbor', true));
        $this->assertFileExists($this->disabled . '/Harbor/Plugin.php');
    }

    /** @dataProvider lockedPluginActions */
    public function testPluginActionsReportLockContention(string $action, string $status): void
    {
        $directory = $status === 'disabled' ? $this->disabled : $this->active;
        $this->seedPlugin($directory, 'Harbor', '1.0.0');
        $before = $this->manager->installedMap();
        $message = 'Harbor is busy with another ModMenu action. Try again in a moment.';
        $lock = $this->openInstallLock();

        try {
            $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB));
            if ($action === 'update') {
                $url = 'https://x/harbor.zip';
                $zip = $this->makeZip('Harbor', '2.0.0');
                $this->stubDownloads([$url => $zip]);
                $this->assertSame(
                    ['updated' => [], 'failed' => ['Harbor' => $message]],
                    $this->manager->updateAll(['Harbor' => ['version' => '2.0.0', 'download' => $url, 'sha256' => hash_file('sha256', $zip)]])
                );
            } else {
                try {
                    $this->manager->$action('Harbor');
                    $this->fail('Expected the competing action to be refused.');
                } catch (ModMenuException $e) {
                    $this->assertSame($message, $e->getMessage());
                }
            }
            $this->assertSame($before, $this->manager->installedMap());
        } finally {
            fclose($lock);
        }
    }

    public static function lockedPluginActions(): array
    {
        return [
            'enable' => ['enable', 'disabled'],
            'disable' => ['disable', 'active'],
            'uninstall' => ['uninstall', 'active'],
            'update' => ['update', 'active'],
        ];
    }

    /** @dataProvider pendingJournalActions */
    #[\PHPUnit\Framework\Attributes\DataProvider('pendingJournalActions')]
    public function testPendingJournalRefusesEveryEntryPoint(string $action, string $status): void
    {
        $this->assertSame([], $this->manager->recoverInterrupted($recovery));
        $this->assertSame('complete', $recovery['status']);
        $this->manager = (new PluginManager($this->container))->setDirectories($this->active, $this->disabled);

        $active = $this->active . '/Alpha';
        $disabled = $this->disabled . '/Alpha';
        [$original, $interrupted] = $status === 'active' ? [$disabled, $active] : [$active, $disabled];
        $this->seedPlugin(dirname($original), 'Alpha', '1.0.0', ['deprecated' => ['superseded_by' => 'Beta']]);
        touch($original, 946684800);
        $this->seedPlugin($this->disabled, 'Beta', '1.0.0');

        $url = 'https://x/alpha.zip';
        $catalog = [];
        if (in_array($action, ['updateFromUrl', 'installFromUrl', 'installFromFile', 'updateAll', 'applySelected'], true)) {
            $zip = $this->makeZip('Alpha', '2.0.0');
            $this->stubDownloads([$url => $zip]);
            $catalog = ['Alpha' => ['version' => '2.0.0', 'download' => $url, 'sha256' => hash_file('sha256', $zip)]];
            $this->manager->setCatalog($catalog);
        }
        $state = new PrivateState($this->container);
        if (in_array($action, ['adopt', 'unbind', 'dismiss'], true)) {
            $sourceUrl = 'https://raw.githubusercontent.com/acme/dir/main/plugins.json';
            (new SourceRepository($this->container))->addPrivateSource($sourceUrl, 'vault://1/token', ['alpha']);
            $sourceId = GithubUrl::source($sourceUrl)['id'];
            if ($action === 'unbind') {
                $state->mutate(static function (array $doc) use ($sourceId): array {
                    $doc['bindings']['alpha'] = $sourceId;
                    return $doc;
                });
            }
            $doc = $state->read();
            $fetch = [
                'frozen' => false,
                'private_ok' => true,
                'snapshot' => ['epoch' => $doc['epoch'], 'generation' => $doc['generation']],
                'listed' => [$sourceId => ['alpha']],
            ];
        }
        $args = match ($action) {
            'updateFromUrl', 'installFromUrl' => [$url, 'Alpha'],
            'installFromFile' => [$zip],
            'updateAll' => [$catalog],
            'applySelected' => [['Alpha'], $catalog],
            'migrate' => ['Alpha', []],
            'resolveAndActivate', 'resolveConflictsAndActivate' => ['Alpha', 'enable', '', []],
            'adopt', 'dismiss' => ['Alpha', $sourceId, $fetch],
            default => ['Alpha'],
        };
        $bulk = in_array($action, ['updateAll', 'applySelected'], true);
        $change = fn () => $this->manager->$action(...$args);
        $beforeState = $state->read();

        $writer = (new PluginManager($this->container))->setDirectories($this->active, $this->disabled);
        $role = $status === 'active' ? 'disabled' : 'active';
        $writer->withPluginLocks(['Alpha'], function () use ($writer, $original, $interrupted, $status, $role, $change, $bulk): void {
            $journal = (new ReflectionMethod(PluginManager::class, 'beginJournal'))->invoke($writer, ['alpha']);
            $journal->record(['op' => 'move', 'name' => 'Alpha', 'from' => $status, 'to' => $role, 'aside' => '0123456789abcdef']);
            $this->assertTrue(rename($original, $interrupted));
            // A journal whose writer still holds the lock must report contention first.
            try {
                $result = $change();
                if ($bulk) {
                    $this->assertSame(['Alpha' => 'Alpha is busy with another ModMenu action. Try again in a moment.'], $result['failed']);
                    $this->assertSame([], $result['updated']);
                    return;
                }
                $this->fail('Expected the writer to still hold the lock.');
            } catch (ModMenuException $e) {
                $this->assertSame('Alpha is busy with another ModMenu action. Try again in a moment.', $e->getMessage());
            }
        });
        unset($writer);

        clearstatcache();
        $before = [fileinode($interrupted), filemtime($interrupted), hash_file('sha256', $interrupted . '/plugin.json')];
        $refusal = "Alpha has an interrupted ModMenu change that must be repaired first. Open ModMenu's Installed page to retry the repair.";
        try {
            $result = $change();
            if ($bulk) {
                $this->assertSame(['Alpha' => $refusal], $result['failed']);
                $this->assertSame([], $result['updated']);
            } else {
                $this->fail('Expected the interrupted change to block ' . $action);
            }
        } catch (ModMenuException $e) {
            $this->assertSame($refusal, $e->getMessage());
            $this->assertSame(3, $e->getCode());
        }
        clearstatcache();
        $this->assertDirectoryDoesNotExist($original);
        $this->assertSame($before, [fileinode($interrupted), filemtime($interrupted), hash_file('sha256', $interrupted . '/plugin.json')]);
        $this->assertSame($beforeState, $state->read());

        $this->assertSame(['An interrupted ModMenu change was rolled back: alpha.'], $this->manager->recoverInterrupted());
        $this->assertDirectoryDoesNotExist($interrupted);
        $this->assertSame($before, [fileinode($original), filemtime($original), hash_file('sha256', $original . '/plugin.json')]);
        $this->assertSame([], OperationJournal::pending($this->recoveryJournalDir()));
    }

    public static function pendingJournalActions(): iterable
    {
        foreach ([
            'enable' => 'disabled', 'disable' => 'active', 'uninstall' => 'active',
            'updateFromUrl' => 'active', 'installFromUrl' => 'disabled', 'migrate' => 'active',
            'resolveAndActivate' => 'disabled', 'adopt' => 'active', 'unbind' => 'active', 'dismiss' => 'active',
            'installFromFile' => 'active', 'resolveConflictsAndActivate' => 'disabled', 'updateAll' => 'active', 'applySelected' => 'active',
        ] as $action => $status) {
            yield $action => [$action, $status];
        }
    }

    public function testPendingJournalOnOtherPluginDoesNotRefuse(): void
    {
        $dir = $this->journalInterruptedMove();
        $pending = OperationJournal::pending($dir);
        $this->seedPlugin($this->disabled, 'Gamma', '1.0.0');

        $this->manager->enable('Gamma');

        $this->assertDirectoryExists($this->active . '/Gamma');
        $this->assertDirectoryExists($this->disabled . '/Alpha');
        $this->assertSame($pending, OperationJournal::pending($dir));
    }

    public function testUnreadablePendingJournalRefusesFailClosed(): void
    {
        $this->seedPlugin($this->disabled, 'Alpha', '1.0.0');
        $dir = $this->recoveryJournalDir();
        mkdir($dir, 0700, true);
        chmod(dirname($dir), 0700);
        $path = $dir . '/ffffffffffffffff.php';
        file_put_contents($path, 'garbage');
        chmod($path, 0600);

        try {
            $this->manager->enable('Alpha');
            $this->fail('Expected the unreadable journal to block enable.');
        } catch (ModMenuException $e) {
            $this->assertSame("Alpha has an interrupted ModMenu change that must be repaired first. Open ModMenu's Installed page to retry the repair.", $e->getMessage());
            $this->assertSame(3, $e->getCode());
        }
        $this->assertDirectoryExists($this->disabled . '/Alpha');
        $this->assertDirectoryDoesNotExist($this->active . '/Alpha');
        $this->assertFileExists($path);
    }

    public function testOwnJournalDoesNotRefuseNestedLocks(): void
    {
        $this->seedPlugin($this->active, 'Alpha', '1.0.0', ['deprecated' => ['superseded_by' => 'Beta']]);
        $this->seedPlugin($this->disabled, 'Beta', '1.0.0', ['requires' => [['plugin' => 'Foundation']]]);
        $url = 'https://x/foundation.zip';
        $zip = $this->makeZip('Foundation', '1.0.0');
        $catalog = ['Foundation' => ['download' => $url, 'version' => '1.0.0', 'sha256' => hash_file('sha256', $zip)]];
        $manager = (new MigrationTestPluginManager($this->container))->setDirectories($this->active, $this->disabled);
        $this->manager = $manager;
        $this->stubDownloads([$url => $zip]);
        $nested = false;
        $manager->beforeEnable = function (string $name) use ($manager, &$nested): void {
            if ($name !== 'Beta') {
                return;
            }
            $dir = $this->recoveryJournalDir();
            [$id] = OperationJournal::pending($dir);
            $journal = OperationJournal::load($dir, $id, $this->journalKeyFile());
            $this->assertSame(['Alpha', 'Beta', 'Foundation'], $journal->locks);
            $path = $dir . '/' . $id . '.php';
            // Reusing a held lock skips the scan. A fresh nested lock proves the owned ID is excluded.
            chmod($path, 0644);
            try {
                $nested = $manager->withPluginLocks(['Gamma'], static fn () => true);
            } finally {
                chmod($path, 0600);
            }
        };

        $this->assertSame('Beta', $manager->migrate('Alpha', $catalog, true));
        $this->assertTrue($nested);
        $this->assertDirectoryExists($this->active . '/Foundation');
        $this->assertDirectoryExists($this->active . '/Beta');
        $this->assertSame([], OperationJournal::pending($this->recoveryJournalDir()));
    }

    public function testOverlappingPendingJournalsBlockBoth(): void
    {
        $dir = $this->journalInterruptedMove();
        OperationJournal::begin($dir, ['alpha'], $this->journalKeyFile())
            ->record(['op' => 'move', 'name' => 'Alpha', 'from' => 'disabled', 'to' => 'active', 'aside' => 'fedcba9876543210']);
        $ids = OperationJournal::pending($dir);

        $messages = $this->manager->recoverInterrupted($recovery);

        $this->assertSame('blocked', $recovery['status']);
        $this->assertFalse($recovery['changed']);
        $this->assertCount(2, $messages);
        foreach ($ids as $index => $id) {
            $this->assertSame('rollback_blocked', $recovery['journals'][$id]['outcome']);
            $plugins = implode(', ', $recovery['journals'][$id]['plugins']);
            [$first, $second] = $ids;
            $detail = "Journals $first, $second touch the same plugins, so ModMenu won't guess their order. Check those plugins, then move one of these files out of the plugins folder (keep a copy) so ModMenu can roll back the other: .modmenu-state/journal/$first.php, .modmenu-state/journal/$second.php";
            $this->assertSame(htmlspecialchars($detail), $recovery['journals'][$id]['detail']);
            $message = "ModMenu couldn't finish rolling back an interrupted change to $plugins (journal $id): $detail Fix that, then open ModMenu's Installed page to retry.";
            $this->assertSame(htmlspecialchars($message), $messages[$index]);
        }
        $this->assertSame($ids, OperationJournal::pending($dir));
        $this->assertDirectoryExists($this->disabled . '/Alpha');
        $this->assertDirectoryDoesNotExist($this->active . '/Alpha');
    }

    public function testDamagedJournalDoesNotStallRecovery(): void
    {
        $dir = $this->journalInterruptedMove();
        // Sort the damaged journal after the healthy one so it is still pending during undo.
        $id = 'ffffffffffffffff';
        file_put_contents($dir . '/' . $id . '.php', "<?php exit; ?>\ngarbage");
        chmod($dir . '/' . $id . '.php', 0600);

        $messages = $this->manager->recoverInterrupted();

        $this->assertSame(['An interrupted ModMenu change was rolled back: Alpha, Beta.', 'A damaged ModMenu journal was set aside: ' . $id], $messages);
        $this->assertDirectoryExists($this->active . '/Alpha');
        $this->assertDirectoryDoesNotExist($this->disabled . '/Alpha');
        $this->assertFileExists($dir . '/' . $id . '.invalid.php');
        $this->assertSame([], OperationJournal::pending($dir));
    }

    public function testFreshInstallStillReportsAnInstalledPlugin(): void
    {
        $this->seedPlugin($this->active, 'Harbor', '1.0.0');
        $url = 'https://x/harbor.zip';
        $zip = $this->makeZip('Harbor', '2.0.0');
        $this->stubDownloads([$url => $zip]);
        $this->manager->setCatalog(['Harbor' => ['download' => $url, 'sha256' => hash_file('sha256', $zip)]]);

        try {
            $this->manager->installFromUrl($url, 'Harbor', true);
            $this->fail('Expected the duplicate install to be refused.');
        } catch (ModMenuException $e) {
            $this->assertSame('"Harbor" is already installed.', html_entity_decode($e->getMessage(), ENT_QUOTES));
        }
    }

    /** @dataProvider destinationsOccupiedDuringStaging */
    public function testInstallRechecksDestinationsAfterStaging(bool $installDisabled, string $occupied, string $message)
    {
        $url = 'https://x/harbor.zip';
        $zip = $this->makeZip('Harbor', '2.0.0');
        $downloader = $this->createMock(ArchiveDownloader::class);
        $downloader->method('download')->willReturn($zip);
        $existing = $occupied === 'active' ? $this->active : $this->disabled;
        $other = $occupied === 'active' ? $this->disabled : $this->active;
        $afterStaging = function () use ($existing): void {
            $lock = $this->openInstallLock();
            try {
                $this->assertFalse(flock($lock, LOCK_EX | LOCK_NB, $wouldBlock));
                $this->assertSame(1, $wouldBlock);
                $this->seedPlugin($existing, 'Harbor', '1.0.0');
            } finally {
                fclose($lock);
            }
        };
        $manager = new class ($this->container, $afterStaging) extends PluginManager {
            public function __construct(\Pimple\Container $container, private \Closure $afterStaging)
            {
                parent::__construct($container);
            }

            protected function stageArchive(PluginArchive $archive, string $zipPath, string $staging): void
            {
                parent::stageArchive($archive, $zipPath, $staging);
                ($this->afterStaging)();
            }
        };
        $manager->setDirectories($this->active, $this->disabled)->setArchiveDownloader($downloader);
        $manager->setCatalog(['Harbor' => ['download' => $url, 'sha256' => hash_file('sha256', $zip)]]);

        try {
            $manager->installFromUrl($url, 'Harbor', $installDisabled);
            $this->fail('Expected the newly occupied destination to block the install.');
        } catch (ModMenuException $e) {
            $this->assertSame($message, html_entity_decode($e->getMessage(), ENT_QUOTES));
        }
        $this->assertDirectoryDoesNotExist($other . '/Harbor');
        $this->assertStringContainsString('1.0.0', file_get_contents($existing . '/Harbor/plugin.json'));
    }

    public static function destinationsOccupiedDuringStaging(): array
    {
        $disabledMessage = '"Harbor" is already installed but disabled. Enable it instead.';
        return [
            'active appears during a disabled install' => [true, 'active', '"Harbor" is already installed.'],
            'disabled appears during a disabled install' => [true, 'disabled', $disabledMessage],
            'disabled appears during an active install' => [false, 'disabled', $disabledMessage],
        ];
    }

    // ── catalog name must match the archive ────────────────────────────────

    public function testInstallFromUrlRefusesArchiveForAnotherPlugin()
    {
        $this->seedNamespaced('Beta', '1.0.0');
        $url = 'https://x/alpha.zip';
        $zip = $this->makeZip('Beta', '9.0.0');
        $this->stubDownloads([$url => $zip]);
        $this->manager->setCatalog(['Alpha' => ['download' => $url, 'sha256' => hash_file('sha256', $zip)]]);
        try {
            $this->manager->installFromUrl($url, 'Alpha');
            $this->fail('expected ModMenuException');
        } catch (ModMenuException $e) {
            $this->assertSame('The archive for &quot;Alpha&quot; contains &quot;Beta&quot;. Nothing was installed.', $e->getMessage());
        }
        $this->assertStringContainsString('1.0.0', file_get_contents("{$this->active}/Beta/plugin.json"));
        $this->assertDirectoryDoesNotExist("{$this->active}/Alpha");
        $this->assertSame([], $this->dotDirs('.modmenu-'));
    }

    public function testInstallFromUrlAcceptsMatchingNameAndRemovesDownloadedFile()
    {
        $client = $this->createMock(\Kanboard\Core\Http\Client::class);
        $client->expects($this->never())->method('get');
        $this->container['httpClient'] = $client;
        $url = 'https://x/alpha.zip';
        $path = $this->makeZip('Alpha', '1.0.0');
        $downloader = $this->createMock(ArchiveDownloader::class);
        $downloader->expects($this->once())->method('download')->with($url)->willReturn($path);
        $this->manager->setArchiveDownloader($downloader);
        $this->manager->setCatalog(['Alpha' => ['download' => $url, 'sha256' => hash_file('sha256', $path)]]);

        $this->assertSame('Alpha', $this->manager->installFromUrl($url, 'Alpha'));
        $this->assertFileDoesNotExist($path);
    }

    /** @dataProvider namedInstallPaths */
    public function testNamedInstallWithoutDirectoryEntryIsRefused(bool $dependency): void
    {
        $url = 'https://x/alpha.zip';
        $zip = $this->makeZip('Alpha', '2.0.0');
        $downloads = [];
        $downloader = $this->createMock(ArchiveDownloader::class);
        $downloader->method('download')->willReturnCallback(function (string $url) use ($zip, &$downloads): string {
            $downloads[] = $url;
            return $zip;
        });
        $this->manager->setArchiveDownloader($downloader);
        $this->seedPlugin($this->disabled, 'Target', '1.0.0');
        $before = $this->manager->installedMap();

        try {
            if ($dependency) {
                $this->manager->resolveAndActivate('Target', 'enable', '', [
                    ['plugin' => 'Alpha', 'action' => 'install', 'download' => $url],
                ]);
            } else {
                $this->manager->installFromUrl($url, 'Alpha');
            }
            $this->fail('Expected an unlisted plugin to be refused.');
        } catch (ModMenuException $e) {
            $this->assertSame("Alpha isn't listed in the directory, so its download can't be verified. Nothing was installed.", $e->getMessage());
        }

        $this->assertSame([], $downloads);
        $this->assertSame($before, $this->manager->installedMap());
    }

    public static function namedInstallPaths(): array
    {
        return [
            'named install from URL' => [false],
            'dependency plan install' => [true],
        ];
    }

    /** @dataProvider directoryChecksumActions */
    public function testDirectoryEntryWithoutChecksumIsRefused(string $action, bool $installed, array $checksum = []): void
    {
        $url = 'https://x/alpha.zip';
        $catalog = ['Alpha' => ['download' => $url, 'version' => '2.0.0'] + $checksum];
        $zip = $this->makeZip('Alpha', '2.0.0');
        $downloads = [];
        $downloader = $this->createMock(ArchiveDownloader::class);
        $downloader->method('download')->willReturnCallback(function (string $url) use ($zip, &$downloads): string {
            $downloads[] = $url;
            return $zip;
        });
        $this->manager->setArchiveDownloader($downloader)->setCatalog($catalog);
        if ($installed) {
            $this->seedNamespaced('Alpha', '1.0.0');
        }
        $before = $this->manager->installedMap();

        try {
            $failure = match ($action) {
                'install' => $this->manager->installFromUrl($url, 'Alpha'),
                'updateAll' => $this->manager->updateAll($catalog)['failed']['Alpha'] ?? null,
                'applySelected' => $this->manager->applySelected(['Alpha'], $catalog)['failed']['Alpha'] ?? null,
            };
        } catch (ModMenuException $e) {
            $failure = $e->getMessage();
        }

        $this->assertSame("The directory lists no checksum for Alpha, so the download can't be verified. Nothing was installed.", $failure);
        $this->assertSame([], $downloads);
        $this->assertSame($before, $this->manager->installedMap());
    }

    public static function directoryChecksumActions(): array
    {
        return [
            'install' => ['install', false],
            'update' => ['updateAll', true],
            'bulk install' => ['applySelected', false],
            'bulk update' => ['applySelected', true],
            'null checksum' => ['install', false, ['sha256' => null]],
            'empty checksum' => ['install', false, ['sha256' => '']],
        ];
    }

    public function testUploadAndInstallFromUrlStillNeedNoChecksum(): void
    {
        $url = 'https://x/alpha.zip';
        $this->stubDownloads([$url => $this->makeZip('Alpha', '1.0.0')]);

        $this->assertSame('Alpha', $this->manager->installFromUrl($url));
        $this->assertSame('Beta', $this->manager->installFromFile($this->makeZip('Beta', '1.0.0')));
        $this->assertFileExists("{$this->active}/Alpha/Plugin.php");
        $this->assertFileExists("{$this->active}/Beta/Plugin.php");
    }

    public function testInstallFromUrlAcceptsMatchingUppercaseChecksum()
    {
        $url = 'https://x/alpha.zip';
        $zip = $this->makeZip('Alpha', '1.0.0');
        $this->stubDownloads([$url => $zip]);
        $this->manager->setCatalog(['Alpha' => ['download' => $url, 'sha256' => strtoupper(hash_file('sha256', $zip))]]);

        $this->assertSame('Alpha', $this->manager->installFromUrl($url, 'Alpha'));
    }

    public function testInstallFromUrlChecksHashBeforeInspectingArchiveAndDeletesDownload()
    {
        $url = 'https://x/alpha.zip';
        $path = tempnam($this->root, 'download-');
        file_put_contents($path, 'Not a ZIP archive');
        $downloader = $this->createMock(ArchiveDownloader::class);
        $downloader->expects($this->once())->method('download')->with($url)->willReturn($path);
        $this->manager->setArchiveDownloader($downloader);
        $this->manager->setCatalog(['Alpha' => ['download' => $url, 'sha256' => str_repeat('0', 64)]]);

        try {
            $this->manager->installFromUrl($url, 'Alpha');
            $this->fail('Expected a checksum mismatch before archive inspection.');
        } catch (ModMenuException $e) {
            $this->assertSame('The downloaded archive does not match the checksum in the directory. Nothing was installed.', $e->getMessage());
        }
        $this->assertFileDoesNotExist($path);
        $this->assertSame([], $this->manager->listInstalled());
    }

    /** @dataProvider malformedCatalogChecksums */
    public function testInstallFromUrlRejectsMalformedCatalogChecksumBeforeDownloading($checksum)
    {
        $url = 'https://x/alpha.zip';
        $downloader = $this->createMock(ArchiveDownloader::class);
        $downloader->expects($this->never())->method('download');
        $this->manager->setArchiveDownloader($downloader);
        $this->manager->setCatalog(['Alpha' => ['download' => $url, 'sha256' => $checksum]]);

        $this->expectException(ModMenuException::class);
        $this->expectExceptionMessage('The directory lists an invalid checksum for this plugin. Nothing was installed.');
        $this->manager->installFromUrl($url, 'Alpha');
    }

    public static function malformedCatalogChecksums(): array
    {
        return [
            'trailing newline' => [str_repeat('a', 64) . "\n"],
            'nonhex' => [str_repeat('g', 64)],
            'array' => [[]],
        ];
    }

    public function testUpdateAllRefusesMismatchedCatalogChecksum()
    {
        $url = 'https://x/alpha.zip';
        $this->seedNamespaced('Alpha', '1.0.0');
        $this->stubDownloads([$url => $this->makeZip('Alpha', '1.1.0')]);
        $result = $this->manager->updateAll([
            'Alpha' => ['download' => $url, 'version' => '1.1.0', 'sha256' => str_repeat('0', 64)],
        ]);

        $this->assertSame([
            'updated' => [],
            'failed' => ['Alpha' => 'The downloaded archive does not match the checksum in the directory. Nothing was installed.'],
        ], $result);
        $this->assertSame('1.0.0', $this->manager->installedMap()['Alpha']['version']);
    }

    public function testMigrateRefusesMismatchedSuccessorChecksum()
    {
        $url = 'https://x/harbor.zip';
        $this->seedPlugin($this->active, 'ShadcnTheme', '1.3.0', ['deprecated' => ['superseded_by' => 'Harbor']]);
        $this->stubDownloads([$url => $this->makeZip('Harbor', '2.0.0')]);
        $before = $this->manager->installedMap();

        try {
            $this->manager->migrate('ShadcnTheme', ['Harbor' => ['download' => $url, 'sha256' => str_repeat('0', 64)]]);
            $this->fail('Expected a checksum mismatch on the successor.');
        } catch (ModMenuException $e) {
            $this->assertStringContainsString('The downloaded archive does not match the checksum in the directory. Nothing was installed.', $e->getMessage());
        }
        $this->assertSame($before, $this->manager->installedMap());
    }

    /** @dataProvider journalledDependencyDownloads */
    public function testMigrationDependencyDownloadsCheckCatalogChecksum(string $action)
    {
        $url = 'https://x/foundation.zip';
        if ($action === 'update') {
            $this->seedNamespaced('Foundation', '1.0.0');
        }
        $this->stubDownloads([$url => $this->makeZip('Foundation', '2.0.0')]);
        $this->manager->setCatalog(['Foundation' => ['download' => $url, 'sha256' => str_repeat('0', 64)]]);
        $before = $this->manager->installedMap();

        $this->manager->withPluginLocks(['Foundation'], function () use ($action, $url): void {
            $journal = OperationJournal::begin($this->recoveryJournalDir(), ['Foundation'], $this->journalKeyFile());
            try {
                $this->manager->resolveDependencies([
                    ['plugin' => 'Foundation', 'action' => $action, 'download' => $url],
                ], $journal);
                $this->fail('Expected a checksum mismatch on the dependency.');
            } catch (ModMenuException $e) {
                $this->assertSame('The downloaded archive does not match the checksum in the directory. Nothing was installed.', $e->getMessage());
                $this->assertSame([], $journal->steps());
            } finally {
                $journal->close();
            }
        });
        $this->assertSame($before, $this->manager->installedMap());
    }

    public static function journalledDependencyDownloads(): array
    {
        return [['install'], ['update']];
    }

    public function testDownloaderFailureLeavesNothingInstalled()
    {
        $client = $this->createMock(\Kanboard\Core\Http\Client::class);
        $client->expects($this->never())->method('get');
        $this->container['httpClient'] = $client;
        $url = 'https://x/alpha.zip';
        $downloader = $this->createMock(ArchiveDownloader::class);
        $downloader->expects($this->once())->method('download')->with($url)
            ->willThrowException(new ModMenuException('The plugin archive is larger than 50 MB.'));
        $this->manager->setArchiveDownloader($downloader);
        $zip = $this->makeZip('Alpha', '1.0.0');
        $this->manager->setCatalog(['Alpha' => ['download' => $url, 'sha256' => hash_file('sha256', $zip)]]);

        try {
            $this->manager->installFromUrl($url, 'Alpha');
            $this->fail('Expected the downloader error.');
        } catch (ModMenuException $e) {
            $this->assertSame('The plugin archive is larger than 50 MB.', $e->getMessage());
        }
        $this->assertSame([], $this->manager->listInstalled());
    }

    public function testUpdateAllRefusesArchiveWhoseFolderDiffersFromCatalogName()
    {
        $this->seedNamespaced('Alpha', '1.0.0');
        $this->seedNamespaced('Beta', '1.0.0');
        $url = 'https://x/alpha.zip';
        $zip = $this->makeZip('Beta', '9.0.0');
        $this->stubDownloads([$url => $zip]);

        $result = $this->manager->updateAll(['Alpha' => ['version' => '1.1.0', 'download' => $url, 'sha256' => hash_file('sha256', $zip)]]);

        $this->assertSame([], $result['updated']);
        $this->assertArrayHasKey('Alpha', $result['failed']);
        $this->assertStringContainsString('1.0.0', file_get_contents("{$this->active}/Beta/plugin.json"));
    }

    public function testResolveAndActivatePassesExpectedNames()
    {
        $this->seedNamespaced('Beta', '1.0.0');
        $url = 'https://x/dep.zip';
        $zip = $this->makeZip('Beta', '9.0.0');
        $this->stubDownloads([$url => $zip]);
        $this->manager->setCatalog(['Dep' => ['download' => $url, 'sha256' => hash_file('sha256', $zip)]]);
        try {
            $this->manager->resolveAndActivate('Target', 'install', 'https://x/t.zip', [
                ['plugin' => 'Dep', 'action' => 'install', 'download' => $url],
            ]);
            $this->fail('expected ModMenuException');
        } catch (ModMenuException $e) {
            $this->assertStringContainsString('The archive for &quot;Dep&quot; contains &quot;Beta&quot;. Nothing was installed.', $e->getMessage());
        }
        $this->assertStringContainsString('1.0.0', file_get_contents("{$this->active}/Beta/plugin.json"));
    }
}
