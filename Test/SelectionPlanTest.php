<?php

require_once 'tests/units/Base.php';

use KanboardTests\units\Base;
use Kanboard\Plugin\ModMenu\Exception\ModMenuException;
use Kanboard\Plugin\ModMenu\Model\ArchiveDownloader;
use Kanboard\Plugin\ModMenu\Model\PluginManager;
use Kanboard\Plugin\ModMenu\Model\PluginSwap;

/** The plan a change request shows, and the digest that ties an approval to it. */
class SelectionPlanTest extends Base
{
    private string $root;
    private PluginManager $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/modmenu-plan-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/plugins', 0755, true);
        mkdir($this->root . '/disabled', 0755, true);
        $this->container['modMenuPrivateStateDir'] = $this->root . '/state';
        $this->manager = (new PluginManager($this->container))->setDirectories($this->root . '/plugins', $this->root . '/disabled');
    }

    protected function tearDown(): void
    {
        PluginSwap::removeTree($this->root);
        parent::tearDown();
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
            'name' => $name, 'version' => $version, 'download' => "https://x/$name.zip",
            'sha256' => hash('sha256', $name . $version), 'source_url' => 'https://x/plugins.json',
        ];
    }

    public function testPlanListsInstallsAndUpdatesWithModMenuLast(): void
    {
        $this->seed('Alpha', '1.0.0');
        $this->seed('ModMenu', '1.0.0');
        $catalog = [
            'Alpha' => self::entry('Alpha', '1.1.0'),
            'Beta' => self::entry('Beta', '2.0.0'),
            'ModMenu' => self::entry('ModMenu', '1.2.0'),
        ];

        $plan = $this->manager->selectionPlan(['ModMenu', 'Beta', 'Alpha'], $catalog);

        $this->assertSame(
            [['Alpha', 'update', '1.0.0', '1.1.0'], ['Beta', 'install', null, '2.0.0'], ['ModMenu', 'update', '1.0.0', '1.2.0']],
            array_map(static fn (array $r) => [$r['plugin'], $r['action'], $r['from'], $r['to']], $plan['rows'])
        );
        $this->assertSame($catalog['Beta']['sha256'], $plan['rows'][1]['sha256']);
        $this->assertTrue($plan['updates_modmenu']);
        $this->assertTrue($plan['runnable']);
        $this->assertTrue($plan['ready']);
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $plan['digest']);
    }

    public function testPlanNamesWhatCannotRun(): void
    {
        $this->seed('Current', '1.0.0');
        $this->seed('Parked', '1.0.0', [], 'disabled');
        $catalog = [
            'Current' => self::entry('Current', '1.0.0'),
            'Parked' => self::entry('Parked', '2.0.0'),
            'Beta' => self::entry('Beta', '1.0.0'),
            'NoSum' => self::entry('NoSum', '1.0.0', ['sha256' => '']),
        ];

        $plan = $this->manager->selectionPlan(['Current', 'Parked', 'Missing', 'beta', '../etc', 'NoSum'], $catalog);

        $this->assertSame(['Current', 'Parked', 'Missing', 'beta', '../etc'], array_keys($plan['skipped']));
        $this->assertStringContainsString('Already up to date', $plan['skipped']['Current']);
        $this->assertStringContainsString('Enable it first', $plan['skipped']['Parked']);
        $this->assertStringContainsString('Not in the directory', $plan['skipped']['Missing']);
        $this->assertStringContainsString('Beta', $plan['skipped']['beta']);
        $this->assertSame(['NoSum'], array_keys($plan['blocked']));
        $this->assertStringContainsString('no checksum', $plan['blocked']['NoSum']);
        $this->assertFalse($plan['runnable']);
        $this->assertFalse($plan['ready']);
    }

    /** A leftover name that needs nothing does not stop the rest, but a new request must not carry it. */
    public function testSkippedNameLeavesThePlanRunnableButNotReady(): void
    {
        $this->seed('Current', '1.0.0');
        $plan = $this->manager->selectionPlan(['Current', 'Beta'], [
            'Current' => self::entry('Current', '1.0.0'), 'Beta' => self::entry('Beta', '1.0.0'),
        ]);

        $this->assertTrue($plan['runnable']);
        $this->assertFalse($plan['ready']);
        $this->assertFalse($this->manager->selectionPlan(['Current'], ['Current' => self::entry('Current', '1.0.0')])['runnable']);
    }

    public function testAnInstallNeedsWhatTheSelectionLacks(): void
    {
        $this->seed('Base', '1.0.0');
        $catalog = [
            'Child' => self::entry('Child', '1.0.0', ['requires' => [['plugin' => 'Base', 'min_version' => '2.0.0']]]),
            'Base' => self::entry('Base', '2.0.0'),
        ];

        $alone = $this->manager->selectionPlan(['Child'], $catalog);
        $this->assertSame(['Child' => [['plugin' => 'Base', 'action' => 'update', 'min_version' => '2.0.0']]], $alone['needs']);
        $this->assertFalse($alone['ready']);

        $both = $this->manager->selectionPlan(['Child', 'Base'], $catalog);
        $this->assertSame([], $both['needs']);
        $this->assertTrue($both['ready']);
    }

    public function testAnUpdateWithUnmetNeedsIsWarnedAboutAndStaysReady(): void
    {
        $this->seed('Child', '1.0.0');
        $plan = $this->manager->selectionPlan(['Child'], [
            'Child' => self::entry('Child', '1.1.0', ['requires' => [['plugin' => 'Base']]]),
            'Base' => self::entry('Base', '1.0.0'),
        ]);

        $this->assertSame(['Child'], array_keys($plan['needs']));
        $this->assertTrue($plan['ready']);
    }

    public function testAPluginThatNeedsANewerModMenuIsBlockedEvenWhenModMenuIsSelected(): void
    {
        $this->seed('ModMenu', '1.0.0');
        $this->seed('Alpha', '1.0.0');
        $catalog = [
            'ModMenu' => self::entry('ModMenu', '2.0.0'),
            'Alpha' => self::entry('Alpha', '2.0.0', ['requires' => [['plugin' => 'ModMenu', 'min_version' => '2.0.0']]]),
            'Beta' => self::entry('Beta', '2.0.0', ['requires' => [['plugin' => 'ModMenu', 'min_version' => '2.0.0']]]),
        ];

        $plan = $this->manager->selectionPlan(['ModMenu', 'Alpha', 'Beta'], $catalog);

        $this->assertSame(['Alpha', 'Beta'], array_keys($plan['blocked']));
        $this->assertFalse($plan['runnable']);
        $this->assertTrue($this->manager->selectionPlan(['ModMenu'], $catalog)['ready']);
    }

    public function testConflictsCoverInstalledAndSelectedPlugins(): void
    {
        $this->seed('OldTheme', '1.0.0');
        $catalog = [
            'Theme' => self::entry('Theme', '1.0.0', ['conflicts' => ['OldTheme']]),
            'One' => self::entry('One', '1.0.0', ['conflicts' => ['Two']]),
            'Two' => self::entry('Two', '1.0.0'),
        ];

        $this->assertSame(['Theme' => ['OldTheme']], $this->manager->selectionPlan(['Theme'], $catalog)['conflicts']);
        $pair = $this->manager->selectionPlan(['One', 'Two'], $catalog);
        $this->assertSame(['One' => ['Two'], 'Two' => ['One']], $pair['conflicts']);
        $this->assertFalse($pair['runnable']);
        $this->assertTrue($this->manager->selectionPlan(['One'], $catalog)['ready']);
    }

    public function testDigestFollowsWhatWouldBeInstalledAndNotTheNameOrder(): void
    {
        $this->seed('Alpha', '1.0.0');
        $catalog = ['Alpha' => self::entry('Alpha', '1.1.0'), 'Beta' => self::entry('Beta', '1.0.0')];
        $digest = fn (array $catalog, array $names = ['Alpha', 'Beta']) => $this->manager->selectionPlan($names, $catalog)['digest'];
        $base = $digest($catalog);

        $this->assertSame($base, $digest($catalog, ['Beta', 'Alpha']));
        $this->assertSame($base, $digest(array_reverse($catalog)));
        foreach ([
            'version' => '1.2.0', 'sha256' => str_repeat('a', 64), 'download' => 'https://y/Beta.zip',
            'source_url' => 'https://y/plugins.json', 'source_id' => str_repeat('b', 64),
        ] as $field => $value) {
            $this->assertNotSame($base, $digest(array_replace_recursive($catalog, ['Beta' => [$field => $value]])), $field);
        }
        $private = array_replace_recursive($catalog, ['Beta' => ['source_id' => str_repeat('b', 64)]]);
        $this->assertNotSame($digest($private), $digest(array_replace_recursive($private, ['Beta' => ['private' => true]])));
        $this->assertNotSame($base, $digest($catalog, ['Alpha']));
        // The version on disk is part of the plan too.
        file_put_contents($this->root . '/plugins/Alpha/plugin.json', json_encode(['name' => 'Alpha', 'version' => '1.0.1']));
        $this->assertNotSame($base, $digest($catalog));
    }

    public function testApplySelectedRefusesAnotherDigestBeforeAnyDownload(): void
    {
        $catalog = ['Beta' => self::entry('Beta', '1.0.0')];
        $downloader = $this->createMock(ArchiveDownloader::class);
        $downloader->expects($this->never())->method('download');
        $this->manager->setArchiveDownloader($downloader);
        $approved = $this->manager->selectionPlan(['Beta'], $catalog)['digest'];
        $catalog['Beta']['sha256'] = str_repeat('c', 64);

        $this->expectException(ModMenuException::class);
        $this->expectExceptionMessage('The plan changed since you confirmed it. Review it again.');
        $this->manager->applySelected(['Beta'], $catalog, null, $approved);
    }

    public function testApplySelectedRunsTheApprovedPlan(): void
    {
        $zip = $this->root . '/Beta.zip';
        $archive = new ZipArchive();
        $archive->open($zip, ZipArchive::CREATE);
        $archive->addFromString('Beta/Plugin.php', "<?php\nnamespace Kanboard\\Plugin\\Beta;\nclass Plugin {}\n");
        $archive->addFromString('Beta/plugin.json', json_encode(['name' => 'Beta', 'version' => '1.0.0']));
        $archive->close();
        $catalog = ['Beta' => self::entry('Beta', '1.0.0', ['sha256' => hash_file('sha256', $zip)])];
        $downloader = $this->createMock(ArchiveDownloader::class);
        $downloader->expects($this->once())->method('download')->with('https://x/Beta.zip')->willReturn($zip);
        $this->manager->setArchiveDownloader($downloader);

        $result = $this->manager->applySelected(['Beta'], $catalog, null, $this->manager->selectionPlan(['Beta'], $catalog)['digest']);

        $this->assertSame(['installed' => ['Beta'], 'updated' => [], 'skipped' => [], 'failed' => []], $result);
    }
}
