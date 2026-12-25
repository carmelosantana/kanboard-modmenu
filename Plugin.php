<?php

namespace Kanboard\Plugin\ModMenu;

use Kanboard\Core\Plugin\Base;
use Kanboard\Plugin\ModMenu\Api\AddonProcedure;
use Kanboard\Plugin\ModMenu\Model\McpTools;
use Kanboard\Plugin\ModMenu\Model\PluginSwap;

/**
 * ModMenu — a standalone Kanboard plugin manager.
 *
 * Browse/install from directory sources, upload a zip, enable/disable via
 * folder move, detect updates, and uninstall — all admin-only.
 *
 * @author  Carmelo Santana
 * @license MIT
 */
class Plugin extends Base
{
    /**
     * Load guard for self-updates: if this (new) copy fails to register, put
     * the previous copy back so the next request loads it; once it has
     * registered, drop the previous copy. Kanboard's loader only catches
     * Exception, so nothing but a \RuntimeException may leave this method:
     * an \Error would take the whole site down.
     */
    public function initialize()
    {
        try {
            $this->register();
        } catch (\Throwable $e) {
            try {
                // Only roll back the copy that failed: a concurrent request may already have.
                $restored = (new PluginSwap($this->pluginsDir()))->rollback('ModMenu', $this->getPluginVersion());
            } catch (\Throwable $rollbackError) {
                $this->logger->critical('ModMenu: new version failed to load (' . $e->getMessage() . ') and the rollback failed: ' . $rollbackError->getMessage());
                throw new \RuntimeException('ModMenu failed to load: ' . $e->getMessage(), 0, $e);
            }
            if ($restored) {
                $this->logger->critical('ModMenu: new version failed to load, previous version restored: ' . $e->getMessage());
                return;
            }
            throw new \RuntimeException('ModMenu failed to load: ' . $e->getMessage(), 0, $e);
        }

        (new PluginSwap($this->pluginsDir()))->finalize('ModMenu', $this->getPluginVersion());
    }

    protected function pluginsDir(): string
    {
        return PLUGINS_DIR;
    }

    protected function register(): void
    {
        $this->hook->on('template:config:sidebar', ['template' => 'ModMenu:config/sidebar']);

        $this->hook->on('kit:modules', static fn ($controller, $plugin) =>
            self::isModMenuController($controller, $plugin) ? ['settings'] : []
        );

        if (isset($this->container['api'])) {
            // A named callback: withObject() would let the API call every method of the class.
            $this->api->getProcedureHandler()->withCallback('getMyAddons', (new AddonProcedure($this->container))->getMyAddons(...));
        }

        $this->route->addRoute('config/modmenu', 'ModMenuController', 'show', 'ModMenu');
        $this->route->addRoute('config/modmenu/directory', 'ModMenuController', 'directory', 'ModMenu');
        $this->route->addRoute('config/modmenu/sources', 'ModMenuController', 'sources', 'ModMenu');
        $this->route->addRoute('config/modmenu/source/add', 'ModMenuController', 'addSource', 'ModMenu');
        $this->route->addRoute('config/modmenu/source/remove', 'ModMenuController', 'removeSource', 'ModMenu');
        $this->route->addRoute('config/modmenu/source/remove/confirm', 'ModMenuController', 'confirmRemoveSource', 'ModMenu');
        $this->route->addRoute('config/modmenu/registry', 'ModMenuController', 'registry', 'ModMenu');
        $this->route->addRoute('config/modmenu/source/private/add', 'ModMenuController', 'addPrivateSource', 'ModMenu');
        $this->route->addRoute('config/modmenu/source/private/remove', 'ModMenuController', 'removePrivateSource', 'ModMenu');
        $this->route->addRoute('config/modmenu/private/adopt', 'ModMenuController', 'adopt', 'ModMenu');
        $this->route->addRoute('config/modmenu/private/unbind', 'ModMenuController', 'unbind', 'ModMenu');
        $this->route->addRoute('config/modmenu/private/dismiss', 'ModMenuController', 'dismiss', 'ModMenu');
        $this->route->addRoute('config/modmenu/private/reset', 'ModMenuController', 'resetPrivateState', 'ModMenu');
        $this->route->addRoute('config/modmenu/plugin/confirm', 'ModMenuController', 'confirm', 'ModMenu');
        $this->route->addRoute('config/modmenu/plugin/migrate', 'ModMenuController', 'migrate', 'ModMenu');
        $this->route->addRoute('config/modmenu/plugin/migrate/run', 'ModMenuController', 'runMigrate', 'ModMenu');
        $this->route->addRoute('config/modmenu/plugin/resolve', 'ModMenuController', 'resolve', 'ModMenu');
        $this->route->addRoute('config/modmenu/plugin/enable', 'ModMenuController', 'enable', 'ModMenu');
        $this->route->addRoute('config/modmenu/plugin/disable', 'ModMenuController', 'disable', 'ModMenu');
        $this->route->addRoute('config/modmenu/plugin/uninstall', 'ModMenuController', 'uninstall', 'ModMenu');
        $this->route->addRoute('config/modmenu/plugin/install', 'ModMenuController', 'install', 'ModMenu');
        $this->route->addRoute('config/modmenu/plugin/update', 'ModMenuController', 'update', 'ModMenu');
        $this->route->addRoute('config/modmenu/plugin/update-all', 'ModMenuController', 'updateAll', 'ModMenu');
        $this->route->addRoute('config/modmenu/plugin/apply-selected', 'ModMenuController', 'applySelected', 'ModMenu');
        $this->route->addRoute('config/modmenu/installed/catalog', 'ModMenuController', 'installedCatalog', 'ModMenu');
        $this->route->addRoute('config/modmenu/plugin/conflict', 'ModMenuController', 'resolveConflict', 'ModMenu');
        $this->route->addRoute('config/modmenu/request', 'ChangeRequestController', 'show', 'ModMenu');
        $this->route->addRoute('config/modmenu/request/approve', 'ChangeRequestController', 'approve', 'ModMenu');
        $this->route->addRoute('config/modmenu/request/decline', 'ChangeRequestController', 'decline', 'ModMenu');
        $this->route->addRoute('config/modmenu/upload', 'UploadController', 'upload', 'ModMenu');

        if ($this->isModMenuRequest()) {
            $this->hook->on('template:layout:css', ['template' => 'plugins/ModMenu/Assets/css/modmenu.css']);
            $this->hook->on('template:layout:js', ['template' => 'plugins/ModMenu/Assets/js/modmenu.js']);
        }
    }

    private static function isModMenuController(mixed $controller, mixed $plugin): bool
    {
        return $plugin === 'ModMenu' && in_array($controller, ['ModMenuController', 'ChangeRequestController', 'UploadController'], true);
    }

    private function isModMenuRequest(): bool
    {
        $controller = $this->request->getStringParam('controller');
        $plugin = $this->request->getStringParam('plugin');
        if ($controller === '') {
            $path = $this->router->getPath();
            if ($path !== 'config/modmenu' && ! str_starts_with($path, 'config/modmenu/')) {
                return false;
            }
            // Only our static paths need resolving before the router dispatches.
            ['controller' => $controller, 'plugin' => $plugin] = $this->route->findRoute($path);
        }

        return self::isModMenuController($controller, $plugin);
    }

    /**
     * Handlers for mcp-tools.json, read by the McpServer plugin when it is installed.
     *
     * @return array<string, \Closure(array): array>
     */
    public function getMcpHandlers(): array
    {
        $tools = new McpTools($this->container);
        return [
            'createRequest' => $tools->createRequest(...),
            'listInstalled' => $tools->listInstalled(...),
            'listRequests' => $tools->listRequests(...),
            'previewChange' => $tools->previewChange(...),
            'searchDirectory' => $tools->searchDirectory(...),
            'withdrawRequest' => $tools->withdrawRequest(...),
        ];
    }

    public function getPluginName(): string
    {
        return 'ModMenu';
    }

    public function getPluginDescription(): string
    {
        return 'A standalone plugin manager: browse, install, upload, enable/disable, update, and uninstall Kanboard plugins.';
    }

    public function getPluginAuthor(): string
    {
        return 'Carmelo Santana';
    }

    public function getPluginVersion(): string
    {
        return '1.14.0';
    }

    public function getCompatibleVersion(): string
    {
        return '>=1.2.47';
    }

    public function getPluginHomepage(): string
    {
        return 'https://github.com/carmelosantana/kanboard-modmenu';
    }

    public function getPluginLicense(): string
    {
        return 'MIT';
    }
}
