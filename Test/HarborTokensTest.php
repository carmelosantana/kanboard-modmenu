<?php

require_once 'tests/units/Base.php';

use Kanboard\Core\Http\Request;
use Kanboard\Plugin\ModMenu\Plugin;
use KanboardTests\units\Base;

class HarborTokensTest extends Base
{
    private const KIT_TOKENS = [
        'border', 'chart-1', 'destructive', 'muted', 'muted-foreground',
        'primary', 'primary-foreground', 'radius', 'row-line', 'secondary', 'success', 'warning',
    ];

    public function testOwnCssHexOnlyAsTokenFallbacks(): void
    {
        $css = preg_replace('~/\*.*?\*/~s', '', file_get_contents(__DIR__.'/../Assets/css/modmenu.css'));
        $names = implode('|', self::KIT_TOKENS);
        $outsideVar = preg_replace('~var\(--(?:'.$names.'),[^()]*(?:\([^()]*\)[^()]*)*\)~', 'var()', $css);
        $this->assertDoesNotMatchRegularExpression('~#[0-9a-f]{3,8}\b|\b(?:rgba?|hsla?|oklch)\(~i', $outsideVar);
        $this->assertDoesNotMatchRegularExpression('~var\(\s*--[\w-]+\s*\)~', $css);

        $tokens = PLUGINS_DIR.'/Harbor/Assets/css/tokens.css';
        if (is_readable($tokens)) {
            $definitions = file_get_contents($tokens);
            foreach (self::KIT_TOKENS as $name) {
                $this->assertMatchesRegularExpression('~^\s*--'.$name.'\s*:~m', $definitions);
            }
        }
    }

    public function testTemplatesHaveNoStaticStyle(): void
    {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__.'/../Template'));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $this->assertDoesNotMatchRegularExpression('~\sstyle="(?!--[\w-]+:\s*<\?=)~', file_get_contents($file->getPathname()), $file->getFilename());
        }
    }

    public function testHarborIsRecommendedAndOptional(): void
    {
        $manifest = json_decode(file_get_contents(__DIR__.'/../plugin.json'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertNotContains('Harbor', array_column($manifest['requires'] ?? [], 'plugin'));
        $this->assertSame('2.3.0', array_column($manifest['recommends'] ?? [], 'min_version', 'plugin')['Harbor'] ?? null);
    }

    public function testAssetsLoadOnlyOnOwnRoutes(): void
    {
        foreach ([
            ['DashboardController', 'show', '', '/', false],
            ['UploadController', 'upload', 'Other', '/', false],
            ['ModMenuController', 'show', 'ModMenu', '/', true],
            ['UploadController', 'upload', 'ModMenu', '/', true],
            ['', '', '', '/config/modmenu/upload', true],
        ] as [$controller, $action, $plugin, $path, $expected]) {
            $this->container['hook'] = new \Kanboard\Core\Plugin\Hook($this->container);
            $this->route($controller, $action, $plugin, $path);
            $this->container['route']->enable();
            (new Plugin($this->container))->initialize();
            $helper = $this->container['helper']->hook;
            $this->assertSame($expected, str_contains($helper->asset('css', 'template:layout:css'), '/Assets/css/modmenu.css'), "$plugin $controller $path");
            $this->assertSame($expected, str_contains($helper->asset('js', 'template:layout:js'), '/Assets/js/modmenu.js'), "$plugin $controller $path");
        }
    }

    public function testKitModulesRequestSettingsOnlyForTheSettingsController(): void
    {
        (new Plugin($this->container))->initialize();
        foreach ([
            ['ModMenuController', 'show', 'ModMenu', ['settings']],
            ['ModMenuController', 'directory', 'ModMenu', ['settings']],
            ['ModMenuController', 'sources', 'ModMenu', ['settings']],
            ['UploadController', 'upload', 'ModMenu', ['settings']],
            ['OtherController', 'show', 'ModMenu', []],
            ['DashboardController', 'show', '', []],
            ['ModMenuController', 'show', 'Other', []],
            ['UploadController', 'upload', 'Other', []],
        ] as [$controller, $action, $plugin, $expected]) {
            $this->route($controller, $action, $plugin);
            $router = $this->container['router'];
            $router->dispatch();
            $requested = [];
            $this->container['hook']->merge('kit:modules', $requested, [$router->getController(), $router->getPlugin() ?: null]);
            $this->assertSame($expected, $requested, "$plugin $controller $action");
        }
    }

    private function route(string $controller, string $action, string $plugin, string $path = '/'): void
    {
        unset($this->container['request']);
        $this->container['request'] = new Request($this->container, [
            'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => $path, 'PHP_SELF' => '/index.php',
        ], ['controller' => $controller, 'action' => $action, 'plugin' => $plugin]);
    }
}
