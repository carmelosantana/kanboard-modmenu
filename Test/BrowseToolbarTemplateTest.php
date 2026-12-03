<?php

require_once 'tests/units/Base.php';

use KanboardTests\units\Base;
use Kanboard\Core\Http\Response;
use Kanboard\Plugin\ModMenu\Controller\ModMenuController;
use Kanboard\Plugin\ModMenu\Model\ArchiveDownloader;
use Kanboard\Plugin\ModMenu\Model\PluginManager;

/**
 * Browse toolbar: search, category and sort controls rendered hidden (the JS
 * reveals them), plus the data-* attributes, category badge and updated date
 * on each card that the client-side filter and sort read.
 */
class BrowseToolbarTemplateTest extends Base
{
    private const INSTALLER_LINE = 'Kanboard\'s built-in plugin installer is off (PLUGIN_INSTALLER = false, the default). ModMenu is a separate installer for administrators: it keeps working while the plugins folder is writable and the PHP zip extension is loaded.';
    private const INSTALLER_WARNING = 'Kanboard\'s built-in plugin installer is also on (PLUGIN_INSTALLER = true). It doesn\'t share ModMenu\'s locks, so don\'t use both at the same time.';

    private function browse(array $plugins, array $counts = [], array $extra = []): string
    {
        return $this->container['template']->render('ModMenu:settings/directory', $extra + [
            'tab' => 'browse', 'errors' => [], 'is_configured' => true, 'updates' => [],
            'category_counts' => $counts,
            'plugins' => array_map(fn ($p) => $p + ['version' => '1.0.0', 'status' => 'available', 'category' => 'Other', 'added' => '', 'last_updated' => ''], $plugins),
        ]);
    }

    public function testInstallerNoteShownWhenPluginInstallerOff()
    {
        $html = html_entity_decode($this->browse([], [], ['plugin_installer_enabled' => false]), ENT_QUOTES | ENT_HTML5);
        $this->assertStringContainsString('<p class="alert alert-info">' . self::INSTALLER_LINE . '</p>', $html);
        $this->assertStringNotContainsString(self::INSTALLER_WARNING, $html);
    }

    public function testInstallerWarningReplacesInfoWhenPluginInstallerOn()
    {
        $html = html_entity_decode($this->browse([], [], ['plugin_installer_enabled' => true]), ENT_QUOTES | ENT_HTML5);
        $this->assertStringContainsString('<p class="alert alert-warning">' . self::INSTALLER_WARNING . '</p>', $html);
        $this->assertStringNotContainsString(self::INSTALLER_LINE, $html);
    }

    private function sample(): string
    {
        return $this->browse([
            ['name' => 'Pulse', 'title' => 'Pulse', 'author' => 'Carmelo Santana', 'category' => 'Reporting',
                'description' => 'Activity heatmap', 'added' => '2026-11-18', 'last_updated' => '2026-11-19'],
            ['name' => 'Fun1', 'title' => 'Fun one', 'category' => 'Fun'],
            ['name' => 'Fun2', 'category' => 'Fun'],
        ], ['Fun' => 2, 'Reporting' => 1]);
    }

    private function toolbar(string $html): string
    {
        $this->assertMatchesRegularExpression('#<div class="modmenu-toolbar"[^>]*>#', $html);
        preg_match('#<div class="modmenu-toolbar"[^>]*>.*?<!-- /modmenu-toolbar -->#s', $html, $m);
        $this->assertNotEmpty($m, 'toolbar block found');
        return $m[0];
    }

    public function testToolbarRendersHiddenSoNoJsShowsNoDeadControls()
    {
        $this->assertMatchesRegularExpression('#<div class="modmenu-toolbar"[^>]*\shidden[\s>]#', $this->sample());
    }

    public function testToolbarSitsBelowTheUpdatesPanelAndAboveTheCards()
    {
        $html = $this->container['template']->render('ModMenu:settings/directory', [
            'tab' => 'browse', 'errors' => [], 'is_configured' => true, 'category_counts' => ['Other' => 1],
            'updates' => [['plugin' => 'A', 'from' => '1.0.0', 'to' => '1.1.0']],
            'plugins' => [['name' => 'A', 'version' => '1.1.0', 'status' => 'update', 'category' => 'Other', 'added' => '', 'last_updated' => '']],
        ]);
        $updates = strpos($html, 'modmenu-updates');
        $toolbar = strpos($html, 'modmenu-toolbar');
        $card = strpos($html, 'class="modmenu-card"');
        $this->assertTrue($updates < $toolbar && $toolbar < $card);
    }

    public function testSearchIsALabelledSearchInput()
    {
        $bar = $this->toolbar($this->sample());
        $this->assertMatchesRegularExpression('#<label for="modmenu-search"[^>]*>\s*Search plugins\s*</label>#', $bar);
        $this->assertMatchesRegularExpression('#<input type="search" id="modmenu-search" class="modmenu-toolbar__search"[^>]*placeholder="Search plugins"#', $bar);
    }

    public function testCategoryChipsListAllThenEachCategoryWithCounts()
    {
        $bar = $this->toolbar($this->sample());
        $this->assertMatchesRegularExpression('#<div id="modmenu-category" class="modmenu-chips" role="group" aria-labelledby="modmenu-category-label">#', $bar);
        preg_match_all('#<button type="button" class="modmenu-chip" data-category="([^"]*)" aria-pressed="(true|false)">\s*(.*?)\s*<span class="modmenu-chip__n">(\d+)</span>\s*</button>#s', $bar, $chips, PREG_SET_ORDER);
        $this->assertSame(
            [['', 'true', 'All', '3'], ['Fun', 'false', 'Fun', '2'], ['Reporting', 'false', 'Reporting', '1']],
            array_map(fn ($c) => [$c[1], $c[2], $c[3], $c[4]], $chips)
        );
    }

    public function testSortOffersFiveOrdersAndADirectionToggle()
    {
        $bar = $this->toolbar($this->sample());
        preg_match('#<select id="modmenu-sort"[^>]*>(.*?)</select>#s', $bar, $m);
        $this->assertNotEmpty($m);
        preg_match_all('#<option value="([^"]*)"([^>]*)>\s*(.*?)\s*</option>#s', $m[1], $opts, PREG_SET_ORDER);
        $this->assertSame(
            [['updated', 'Last updated'], ['added', 'Newly added'], ['name', 'Name'], ['author', 'Author'], ['category', 'Category']],
            array_map(fn ($o) => [$o[1], $o[3]], $opts)
        );
        $this->assertStringContainsString('selected', $opts[0][2]);
        $this->assertMatchesRegularExpression('#<label for="modmenu-sort"#', $bar);
        $this->assertMatchesRegularExpression('#<button type="button" id="modmenu-dir" class="btn modmenu-dir" data-dir="desc" aria-label="Descending" title="Descending"#', $bar);
    }

    public function testStatusAndStateFiltersOfferTheProposedChoices()
    {
        $bar = $this->toolbar($this->sample());
        foreach ([
            'modmenu-status' => [['all', 'Any status'], ['installed', 'Installed'], ['available', 'Not installed'], ['update', 'Update available']],
            'modmenu-state' => [['all', 'Any state'], ['enabled', 'Enabled'], ['disabled', 'Disabled'], ['conflict', 'Conflict']],
        ] as $id => $expected) {
            preg_match('#<select id="' . $id . '"[^>]*>(.*?)</select>#s', $bar, $m);
            $this->assertNotEmpty($m, $id);
            preg_match_all('#<option value="([^"]*)"[^>]*>\s*(.*?)\s*</option>#s', $m[1], $opts, PREG_SET_ORDER);
            $this->assertSame($expected, array_map(fn ($o) => [$o[1], $o[2]], $opts), $id);
        }
    }

    public function testSourceFilterShowsOnlyWithTwoOrMoreSources()
    {
        $this->assertStringNotContainsString('id="modmenu-source"', $this->sample());
        $html = $this->browse([['name' => 'A'], ['name' => 'B']], ['Other' => 2], ['sources' => ['acme/private', 'carmelosantana/dir']]);
        preg_match('#<select id="modmenu-source"[^>]*>(.*?)</select>#s', $html, $m);
        $this->assertNotEmpty($m);
        preg_match_all('#<option value="([^"]*)"[^>]*>\s*(.*?)\s*</option>#s', $m[1], $opts, PREG_SET_ORDER);
        $this->assertSame([['all', 'Any source'], ['acme/private', 'acme/private'], ['carmelosantana/dir', 'carmelosantana/dir']], array_map(fn ($o) => [$o[1], $o[2]], $opts));
    }

    public function testLiveCountAndHiddenEmptyState()
    {
        $html = $this->sample();
        $this->assertMatchesRegularExpression('#<p class="modmenu-toolbar__count">\s*<span aria-live="polite" data-format="Showing \{shown\} of \{total\}">\s*Showing 3 of 3\s*</span>#', $html);
        $this->assertMatchesRegularExpression('#<p class="modmenu-empty"[^>]*\shidden[\s>][^<]*No plugins match\.#', $html);
    }

    public function testCardsCarryFilterAndSortAttributes()
    {
        $html = $this->sample();
        $this->assertMatchesRegularExpression(
            '#<div class="modmenu-card" data-part="record" data-title="Pulse" data-name="Pulse" data-search="pulse pulse activity heatmap carmelo santana reporting" data-category="Reporting" data-author="Carmelo Santana" data-added="2026-11-18" data-updated="2026-11-19" data-status="available" data-state="" data-conflict="0" data-source="">#',
            $html
        );
        // Title falls back to name; missing fields render empty.
        $this->assertStringContainsString('data-title="Fun2" data-name="Fun2" data-search="fun2 fun2 fun" data-category="Fun" data-author="" data-added="" data-updated=""', $html);
    }

    public function testDataAttributesAreEscaped()
    {
        $html = $this->browse([[
            'name' => 'X', 'title' => 'A "quoted" <b>title</b>', 'author' => 'O\'Brien & Co',
            'category' => '"><script>', 'description' => 'D',
        ]], ['"><script>' => 1]);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('<b>title', $html);
        $this->assertStringContainsString('data-title="A &quot;quoted&quot; &lt;b&gt;title&lt;/b&gt;"', $html);
        $this->assertStringContainsString('data-author="O&#039;Brien &amp; Co"', $html);
        $this->assertStringContainsString('data-category="&quot;&gt;&lt;script&gt;"', $html);
        $this->assertStringContainsString('data-category="&quot;&gt;&lt;script&gt;" aria-pressed="false"', $html);
    }

    public function testCardShowsACategoryBadge()
    {
        $this->assertMatchesRegularExpression('#<span class="modmenu-category">\s*Reporting\s*</span>#', $this->sample());
    }

    public function testStatusLineShowsTheUpdatedDateOnlyWhenKnown()
    {
        $html = $this->sample();
        $this->assertSame(1, substr_count($html, 'Updated 2026-11-19'));
        $this->assertSame(1, substr_count($html, 'Updated '));
    }

    public function testNoToolbarWithoutPlugins()
    {
        $html = $this->browse([]);
        $this->assertStringNotContainsString('modmenu-toolbar', $html);
        $this->assertStringContainsString('No plugins available', $html);
    }

    public function testTemplateCarriesNoInlineScript()
    {
        $html = $this->sample();
        $this->assertStringNotContainsString('<script', $html);
        $this->assertDoesNotMatchRegularExpression('/\son[a-z]+=/', $html);
    }

    public function testZeroCategoryShowsAsABadgeAndAChip()
    {
        $html = $this->browse([['name' => 'Z', 'category' => '0']], ['0' => 1]);
        $this->assertMatchesRegularExpression('#<span class="modmenu-category">\s*0\s*</span>#', $html);
        $this->assertMatchesRegularExpression('#<button type="button" class="modmenu-chip" data-category="0" aria-pressed="false">\s*0\s*<span class="modmenu-chip__n">1</span>#', $html);
    }

    public function testCardsCarryTheirNameForTieBreaks()
    {
        $this->assertStringContainsString('data-title="Fun2" data-name="Fun2"', $this->sample());
    }

    public function testDeprecatedCardStartsHiddenButStillHasAnInstallForm()
    {
        $html = $this->browse([
            ['name' => 'Harbor', 'category' => 'Theme'],
            [
                'name' => 'ShadcnTheme', 'category' => 'Theme',
                'deprecated' => ['superseded_by' => 'Harbor', 'since' => '1.3.0', 'reason' => ''],
                'download' => 'https://example.com/shadcn.zip',
            ],
        ], ['Theme' => 1]);

        $this->assertSame(1, preg_match('#<div class="modmenu-card"[^>]*data-name="ShadcnTheme"[^>]*>#', $html, $card));
        $this->assertMatchesRegularExpression('#\shidden[\s>]#', $card[0]);
        $this->assertStringContainsString('data-deprecated="1"', $card[0]);
        $this->assertMatchesRegularExpression('#<form method="post" class="modmenu-action"[^>]*>\s*.*?name="name" value="ShadcnTheme".*?>Install</button>\s*</form>#s', $html);
        $this->assertMatchesRegularExpression('#data-category="" aria-pressed="true">\s*All\s*<span class="modmenu-chip__n">1</span>#', $html);
        $this->assertStringContainsString('Showing 1 of 1', $html);
    }

    public function testInstalledDeprecatedPluginStillAppearsInBrowseUpdates()
    {
        session_set('user', $this->container['userModel']->getById(1));
        $listing = [[
            'name' => 'ShadcnTheme', 'version' => '1.3.0',
            'deprecated' => ['superseded_by' => 'Harbor', 'since' => '1.3.0'],
            'download' => 'https://example.com/shadcn.zip',
        ]];
        $this->container['modMenuDirectoryDownloader'] = new ArchiveDownloader(
            static fn () => ['140.82.112.3'],
            static function ($url, $address, $header, $write) use ($listing) {
                $write(null, json_encode($listing));
                return [200, null];
            }
        );

        $manager = $this->getMockBuilder(PluginManager::class)
            ->setConstructorArgs([$this->container])->onlyMethods(['listInstalled', 'isConfigured'])->getMock();
        $manager->method('isConfigured')->willReturn(true);
        $manager->method('listInstalled')->willReturn([
            [
                'name' => 'ShadcnTheme', 'version' => '1.2.0', 'status' => 'active',
                'conflicts' => [], 'replaces' => [], 'deprecated' => null,
            ],
        ]);
        $response = $this->createMock(Response::class);
        $response->expects($this->once())->method('html')->with($this->callback(function ($html) {
            $this->assertMatchesRegularExpression(
                '#<ul class="modmenu-updates__list">\s*<li>\s*<span class="modmenu-updates__name">ShadcnTheme</span>\s*<span class="modmenu-updates__version">1\.2\.0 &rarr; <strong>1\.3\.0</strong></span>#',
                $html
            );
            return true;
        }));
        $this->container['response'] = $response;

        $controller = $this->getMockBuilder(ModMenuController::class)
            ->setConstructorArgs([$this->container])->onlyMethods(['manager'])->getMock();
        $controller->method('manager')->willReturn($manager);
        $controller->directory();
    }

    // ── Bulk select ─────────────────────────────────────────────────────────

    private function bulkSample(): string
    {
        return $this->browse([
            ['name' => 'New', 'status' => 'available', 'download' => 'https://x/new.zip'],
            ['name' => 'Old', 'status' => 'update', 'version' => '2.0.0', 'download' => 'https://x/old.zip'],
            ['name' => 'Same', 'status' => 'installed', 'download' => 'https://x/same.zip'],
            ['name' => 'Off', 'status' => 'disabled', 'download' => 'https://x/off.zip'],
            ['name' => 'NoZip', 'status' => 'available'],
        ], ['Other' => 5]);
    }

    public function testOnlyInstallableAndUpdatableCardsGetACheckbox()
    {
        $html = $this->bulkSample();
        preg_match_all('#<input type="checkbox" class="modmenu-select" name="names\[\]" value="([^"]+)" form="modmenu-bulk" aria-label="Select ([^"]+)">#', $html, $m);
        $this->assertSame(['New', 'Old'], $m[1]);
    }

    public function testBulkFormPostsTheSelectionBackToBrowse()
    {
        $html = $this->bulkSample();
        $this->assertSame(1, preg_match('#<form id="modmenu-bulk" class="modmenu-bulk" method="post" action="([^"]+)"[^>]*>(.*?)</form>#s', $html, $form));
        $this->assertStringContainsString('action=applySelected', html_entity_decode($form[1]));
        $this->assertStringContainsString('name="csrf_token"', $form[2]);
        $this->assertStringContainsString('<input type="hidden" name="back" value="browse">', $form[2]);
        $this->assertMatchesRegularExpression('#<button type="submit" class="btn btn-blue modmenu-bulk__go"[^>]*>\s*Install or update selected\s*</button>#', $form[2]);
        $this->assertStringContainsString('class="modmenu-bulk__count" aria-live="polite"', $form[2]);
    }

    public function testCardsCarryStatusStateConflictAndSource()
    {
        $html = $this->browse([
            ['name' => 'Off', 'status' => 'disabled', 'source_url' => 'https://raw.githubusercontent.com/acme/dir/main/plugins.json', 'conflicts' => ['Harbor']],
            ['name' => 'On', 'status' => 'installed'],
        ], ['Other' => 2]);
        $this->assertStringContainsString('data-name="Off" data-search="off off other" data-category="Other" data-author="" data-added="" data-updated="" data-status="disabled" data-state="disabled" data-conflict="1" data-source="acme/dir"', $html);
        $this->assertStringContainsString('data-name="On" data-search="on on other" data-category="Other" data-author="" data-added="" data-updated="" data-status="installed" data-state="enabled" data-conflict="0" data-source=""', $html);
    }

    // ── Latest hero ─────────────────────────────────────────────────────────

    public function testLatestHeroRendersHiddenSlidesWithEveryScreenshotForTheScriptToPick()
    {
        $latest = [[
            'name' => 'Steward', 'title' => 'Steward', 'version' => '1.3.0', 'status' => 'available', 'category' => 'Admin',
            'description' => 'Admin tools', 'last_updated' => '2026-11-30', 'download' => 'https://x/s.zip',
            'screenshots' => ['https://x/1.webp', 'https://x/"2".webp'],
        ]];
        $html = $this->browse([['name' => 'Steward']], ['Other' => 1], ['latest' => $latest]);

        $this->assertMatchesRegularExpression('#<section class="modmenu-hero" hidden aria-roledescription="carousel" aria-label="Latest releases" data-min-width="960" data-max="6">#', $html);
        $this->assertSame(1, preg_match('#<div class="modmenu-hero__slide" role="group" aria-roledescription="slide" data-shots="([^"]*)">#', $html, $slide));
        $this->assertSame(['https://x/1.webp', 'https://x/"2".webp'], json_decode(html_entity_decode($slide[1], ENT_QUOTES), true));
        $this->assertStringContainsString('Latest · 2026-11-30', $html);
        $this->assertMatchesRegularExpression('#<h3 class="modmenu-hero__title">\s*Steward\s*</h3>#', $html);
        $this->assertMatchesRegularExpression('#<div class="modmenu-hero__track">.*name="name" value="Steward".*>Install</button>#s', $html);
        $this->assertStringContainsString('class="modmenu-hero__dots"', $html);
        $this->assertMatchesRegularExpression('#<button type="button" class="modmenu-hero__pause"[^>]*>\s*Pause\s*</button>#', $html);
    }

    public function testNoHeroWithoutCandidates()
    {
        $this->assertStringNotContainsString('modmenu-hero', $this->sample());
    }
}
