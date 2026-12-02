<?php

require_once 'tests/units/Base.php';

use Dom\HTMLDocument;
use Kanboard\Core\Http\Response;
use Kanboard\Plugin\ModMenu\Controller\ModMenuController;
use Kanboard\Plugin\ModMenu\Controller\UploadController;
use Kanboard\Plugin\ModMenu\Model\ArchiveDownloader;
use Kanboard\Plugin\ModMenu\Model\PluginManager;
use Kanboard\Plugin\ModMenu\Model\PluginSwap;
use Kanboard\Plugin\ModMenu\Model\SourceRepository;
use KanboardTests\units\Base;

class SettingsContractTest extends Base
{
    private string $html;
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/modmenu-settings-'.bin2hex(random_bytes(8));
        mkdir($this->root, 0700);
        $this->container['modMenuPrivateStateDir'] = $this->root.'/state';
        $this->container['userSession']->initialize($this->container['userModel']->getById(1));
        $response = $this->createMock(Response::class);
        $response->expects($this->once())->method('html')->willReturnCallback(function ($html) {
            $this->html = $html;
        });
        $this->container['response'] = $response;
    }

    protected function tearDown(): void
    {
        PluginSwap::removeTree($this->root);
        parent::tearDown();
    }

    public function testInstalledRendersTheSettingsContract(): void
    {
        foreach (['active/OldPlugin' => ['deprecated' => ['superseded_by' => 'NewPlugin']], 'disabled/OtherPlugin' => []] as $path => $meta) {
            mkdir($this->root.'/'.$path, 0755, true);
            file_put_contents($this->root.'/'.$path.'/Plugin.php', '<?php');
            file_put_contents($this->root.'/'.$path.'/plugin.json', json_encode($meta + ['version' => '1.0.0']));
        }
        $manager = (new PluginManager($this->container))->setDirectories($this->root.'/active', $this->root.'/disabled');
        $controller = $this->getMockBuilder(ModMenuController::class)->setConstructorArgs([$this->container])
            ->onlyMethods(['manager'])->getMock();
        $controller->method('manager')->willReturn($manager);
        $controller->show();

        $page = $this->page();
        $this->assertCount(2, $page->querySelectorAll('[data-slot="record-list"] > [data-part="record"]'));
        foreach (['disable', 'enable'] as $action) {
            $this->assertNotNull($page->querySelector('[data-part="actions"] form[action*="action='.$action.'"]'));
        }
        $this->assertNotNull($page->querySelector('[data-part="actions"] a[href*="action=migrate"]'));
        $this->assertFinalDangerSectionHasLinks($page, 'confirm', 2);
    }

    public function testBrowseRendersTheSettingsContract(): void
    {
        $listing = [[
            'name' => 'NewPlugin', 'title' => 'New plugin', 'version' => '1.0.0', 'category' => 'Utilities',
            'download' => 'https://github.com/example/plugin/releases/download/v1.0.0/plugin.zip',
        ], [
            'name' => 'ModMenu', 'title' => 'ModMenu', 'version' => '9.0.0', 'category' => 'Utilities',
            'download' => 'https://github.com/example/modmenu/releases/download/v9.0.0/modmenu.zip',
        ]];
        $downloader = $this->createMock(ArchiveDownloader::class);
        $downloader->method('fetchJson')->willReturn($listing);
        $this->container['modMenuDirectoryDownloader'] = $downloader;
        (new ModMenuController($this->container))->directory();

        $page = $this->page();
        $this->assertCount(2, $page->querySelectorAll('[data-slot="record-list"] > [data-part="record"]'));
        foreach (['install', 'update'] as $action) {
            $this->assertNotNull($page->querySelector('[data-part="actions"] form[action*="action='.$action.'"]'));
        }
        foreach (['modmenu-search', 'modmenu-status', 'modmenu-state', 'modmenu-sort'] as $id) {
            $this->assertNotNull($page->querySelector('[data-slot="setting"] [data-part="control"] #'.$id));
        }
        // Category chips are a full-width row of the toolbar, not a labelled setting.
        $this->assertNotNull($page->querySelector('.modmenu-toolbar #modmenu-category[role="group"]'));
        $this->assertNotNull($page->querySelector('form#modmenu-bulk'));
    }

    public function testSourcesRendersTheSettingsContract(): void
    {
        $repository = new SourceRepository($this->container);
        $repository->addPrivateSource('https://raw.githubusercontent.com/example/dir/main/plugins.json', 'vault://github/token', []);
        (new ModMenuController($this->container))->sources();

        $page = $this->page();
        $this->assertCount(2, $page->querySelectorAll('[data-slot="record-list"] > [data-part="record"]'));
        foreach (['addSource', 'addPrivateSource'] as $action) {
            $this->assertNotNull($page->querySelector('[data-slot="record-list"] [data-part="editor"] form[action*="action='.$action.'"]'));
        }
        $this->assertFinalDangerSectionHasLinks($page, 'confirmRemoveSource', 2);
    }

    public function testUploadRendersTheSettingsContract(): void
    {
        (new UploadController($this->container))->upload();

        $page = $this->page();
        $selector = '[data-slot="setting"][data-kind="action"]';
        $this->assertCount(1, $page->querySelectorAll($selector));
        $this->assertNotNull($page->querySelector($selector.' [data-part="control"] input[type="file"]'));
        $this->assertSame('A .zip with one top-level folder holding Plugin.php.', trim($page->querySelector($selector.' [data-part="desc"]')->textContent));
    }

    private function assertFinalDangerSectionHasLinks(\Dom\Element $page, string $action, int $count): void
    {
        $sections = $page->querySelectorAll('[data-slot="settings-section"]');
        $last = $sections->item($sections->length - 1);
        $this->assertNotNull($last);
        $this->assertSame('danger', $last->getAttribute('data-tone'));
        $this->assertCount($count, $last->querySelectorAll('a.js-modal-confirm[href*="action='.$action.'&"]'));
    }

    private function page(): \Dom\Element
    {
        $content = '#config-section .sidebar-content';
        $this->assertSettingsContract($this->html, 'split', $content, false);
        $page = HTMLDocument::createFromString($this->html, LIBXML_NOERROR)->querySelector($content.' [data-slot="settings-page"]');
        // Row checkboxes (.modmenu-select) pick records for the bulk bar; each carries its own aria-label.
        foreach ($page->querySelectorAll('input:not([type="hidden"]):not(.modmenu-select), select, textarea') as $control) {
            $id = $control->getAttribute('id');
            $this->assertNotNull($page->querySelector('[data-slot="setting"] label[for="'.$id.'"]'), 'Missing setting label for '.$id);
        }
        return $page;
    }

    private function assertSettingsContract(string $html, string $layout, string $contentSelector, bool $stores = true): void
    {
        $document = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $content = $document->querySelector($contentSelector);
        $this->assertNotNull($content);
        $pages = $content->querySelectorAll('[data-slot="settings-page"]');
        $this->assertCount(1, $pages);
        $page = $pages->item(0);
        $this->assertContains($layout, ['split', 'indexed']);
        $this->assertSame($layout, $page->getAttribute('data-layout'));

        $forms = $content->querySelectorAll('form[data-settings-form]');
        $bars = $content->querySelectorAll('[data-slot="save-bar"]');
        if ($stores) {
            $this->assertCount(1, $forms);
            $form = $forms->item(0);
            $this->assertTrue($page->contains($form));
            $this->assertCount(1, $bars);
            $bar = $bars->item(0);
            $this->assertTrue($form->contains($bar));
            $this->assertTrue($bar->classList->contains('form-actions'));
            $submit = $bar->querySelector('button[type="submit"]');
            $this->assertNotNull($submit);
            $this->assertSame('Save', trim($submit->textContent));
        } else {
            $this->assertCount(0, $forms);
            $this->assertCount(0, $bars);
        }

        $settings = $page->querySelectorAll('[data-slot="setting"]');
        $this->assertGreaterThan(0, $settings->length);
        foreach ($settings as $setting) {
            $description = $setting->querySelector('[data-part="desc"].form-help');
            $this->assertNotNull($description);
            $this->assertNotSame('', trim($description->textContent));
            $width = $setting->getAttribute('data-width');
            $widthOptional = in_array($setting->getAttribute('data-kind'), ['toggle', 'action', 'readonly'], true);
            if (!$widthOptional || $setting->hasAttribute('data-width')) {
                $this->assertContains($width, ['xs', 'sm', 'md', 'lg', 'full']);
            }
        }

        foreach ($content->querySelectorAll('label[for]') as $label) {
            $id = $label->getAttribute('for');
            $this->assertNotNull($document->getElementById($id), 'Missing control for label targeting ' . $id);
        }
        $this->assertCount(0, $content->querySelectorAll('[style]'));
    }
}
