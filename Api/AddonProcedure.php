<?php

namespace Kanboard\Plugin\ModMenu\Api;

use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Base;

/**
 * What installed plugins offer to an app outside Kanboard, for the account that asks.
 *
 * A plugin announces itself on the `beige:addons` hook. It leaves out what this account may not use.
 */
final class AddonProcedure extends Base
{
    private const array SCOPES = ['project', 'account'];

    /** @return list<array{id: string, api: int, scope: string}> */
    public function getMyAddons(): array
    {
        // The shared application token belongs to no account, even when a session is also present.
        if ($this->api->getUsername() === 'jsonrpc' || ! $this->userSession->isLogged()) {
            throw new AccessDeniedException('This procedure is not available with the API credentials');
        }

        $addons = [];
        foreach ($this->hook->getListeners('beige:addons') as $listener) {
            try {
                $announced = $listener();
            } catch (\Throwable $e) {
                $this->logger->error('ModMenu: a plugin could not announce its add-ons: ' . $e->getMessage());
                continue;
            }
            foreach (is_array($announced) ? $announced : [] as $addon) {
                if (self::isValid($addon)) {
                    $addons[$addon['id']] ??= ['id' => $addon['id'], 'api' => $addon['api'], 'scope' => $addon['scope']];
                }
            }
        }

        return array_values($addons);
    }

    private static function isValid(mixed $addon): bool
    {
        return is_array($addon)
            && is_string($addon['id'] ?? null) && preg_match('/^[a-z][a-z0-9-]{0,39}$/D', $addon['id']) === 1
            && is_int($addon['api'] ?? null)
            && in_array($addon['scope'] ?? null, self::SCOPES, true);
    }
}
