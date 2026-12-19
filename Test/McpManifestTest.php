<?php

require_once 'tests/units/Base.php';

use KanboardTests\units\Base;
use Kanboard\Plugin\ModMenu\Plugin;

/** The MCP wave's description budget, the handler list and the version, checked against our own manifest. */
class McpManifestTest extends Base
{
    private static function manifest(): array
    {
        return json_decode(file_get_contents(__DIR__ . '/../mcp-tools.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    public function testManifestBelongsToThisVersion(): void
    {
        $plugin = new Plugin($this->container);
        $this->assertSame('ModMenu', self::manifest()['plugin']);
        $this->assertSame($plugin->getPluginVersion(), self::manifest()['version']);
    }

    public function testEveryHandlerExistsAndIsUsed(): void
    {
        $used = [];
        foreach (self::manifest()['tools'] as $tool) {
            array_push($used, ...array_column($tool['actions'], 'handler'));
            $this->assertSame(['admin'], $tool['profiles']);
            $this->assertLessThanOrEqual(8, count($tool['actions']));
        }
        $handlers = (new Plugin($this->container))->getMcpHandlers();
        sort($used);
        ksort($handlers);
        $this->assertSame($used, array_keys($handlers));
        foreach ($handlers as $handler) {
            $this->assertInstanceOf(\Closure::class, $handler);
        }
    }

    public function testDescriptionsStayInsideTheBudget(): void
    {
        foreach (self::manifest()['tools'] as $tool) {
            $name = $tool['name'];
            $this->assertMatchesRegularExpression('/\Amodmenu_[a-z]+\z/', $name);
            $this->assertLessThanOrEqual(32, strlen($name));
            $this->assertMatchesRegularExpression('/\A[A-Za-z]+( [A-Za-z]+)+\z/', $tool['title']);
            $this->assertLessThanOrEqual(64, strlen($tool['title']));
            $sentences = preg_split('/(?<=\.)\s+/', $tool['description']);
            $this->assertGreaterThanOrEqual(2, count($sentences), $name);
            $this->assertLessThanOrEqual(5, count($sentences), $name);
            $this->assertLessThan(250, strlen($sentences[0]), $name);
            $this->assertGreaterThanOrEqual(200, strlen($tool['description']), $name);
            $this->assertLessThanOrEqual(600, strlen($tool['description']), $name);
            $this->assertStringContainsString('ModMenu', $tool['description']);

            $declared = [];
            foreach ($tool['actions'] as $action) {
                foreach (['required', 'optional'] as $kind) {
                    foreach ($action['params'][$kind] as $argument) {
                        $declared[$argument][] = $action['name'] . " ($kind)";
                    }
                }
            }
            $this->assertEqualsCanonicalizing(array_keys($declared), array_keys($tool['argumentSchemas']), $name);

            // The schema as McpServer publishes it: it adds the action argument and "Used by …" texts.
            $properties = ['action' => ['type' => 'string', 'enum' => array_column($tool['actions'], 'name'), 'description' => 'Action to run']];
            foreach ($tool['argumentSchemas'] as $argument => $schema) {
                $this->assertLessThanOrEqual(160, strlen($schema['description'] ?? ''), "$name.$argument");
                $schema['description'] = trim(($schema['description'] ?? '') . ' Used by ' . implode(', ', $declared[$argument]) . '.');
                $properties[$argument] = $schema;
            }
            $this->assertLessThan(5000, strlen(json_encode(['type' => 'object', 'properties' => $properties, 'required' => ['action']])), $name);
        }
    }

    /** Catches an action missing from the prose: some clients search only names and descriptions. */
    public function testDescriptionsNameEveryAction(): void
    {
        $words = [
            'modmenu_plugins' => ['installed', 'directory', 'preview', 'requests', 'update', 'install'],
            'modmenu_request' => ['create', 'withdraw', 'approve', 'install', 'update'],
        ];
        foreach (self::manifest()['tools'] as $tool) {
            foreach ($words[$tool['name']] as $word) {
                $this->assertStringContainsStringIgnoringCase($word, $tool['description']);
            }
        }
    }

    /** A directory fetch records names seen in private sources, so a read-only token must not reach these tools. */
    public function testNoToolOptsIntoReadOnlyTokens(): void
    {
        $tools = array_column(self::manifest()['tools'], null, 'name');
        $this->assertSame(['readOnlyHint' => true], $tools['modmenu_plugins']['annotations']);
        $this->assertSame(['readOnlyHint' => false], $tools['modmenu_request']['annotations']);
        foreach ($tools as $tool) {
            $this->assertArrayNotHasKey('readTokens', $tool);
        }
    }

    public function testPluginRecommendsTheMcpServerThatReadsThisManifest(): void
    {
        $plugin = json_decode(file_get_contents(__DIR__ . '/../plugin.json'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('0.7.0', array_column($plugin['recommends'], 'min_version', 'plugin')['McpServer'] ?? null);
        $this->assertArrayNotHasKey('requires', $plugin);
    }
}
