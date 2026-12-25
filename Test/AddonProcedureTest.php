<?php

require_once 'tests/units/Base.php';

use JsonRPC\Exception\AccessDeniedException;
use JsonRPC\Server;
use Kanboard\Core\Security\Role;
use Kanboard\Model\UserModel;
use Kanboard\Plugin\ModMenu\Plugin;
use Kanboard\ServiceProvider\ApiProvider;
use KanboardTests\units\Base;

class AddonProcedureTest extends Base
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->container->register(new ApiProvider());
        (new Plugin($this->container))->initialize();
    }

    private function loginAsPlainUser(): void
    {
        $id = (new UserModel($this->container))->create(['username' => 'dana', 'role' => Role::APP_USER]);
        $_SESSION['user'] = ['id' => $id, 'username' => 'dana', 'role' => Role::APP_USER];
    }

    private function ask(): mixed
    {
        return $this->container['api']->getProcedureHandler()->executeProcedure('getMyAddons');
    }

    public function testAnyAccountReadsWhatPluginsAnnounce(): void
    {
        $this->loginAsPlainUser();
        $this->assertSame([], $this->ask());

        $hook = $this->container['hook'];
        $hook->on('beige:addons', static fn (): array => [['id' => 'artifacts', 'api' => 1, 'scope' => 'project']]);
        $hook->on('beige:addons', static fn (): array => [['id' => 'weather', 'api' => 2, 'scope' => 'account']]);

        $this->assertSame([
            ['id' => 'artifacts', 'api' => 1, 'scope' => 'project'],
            ['id' => 'weather', 'api' => 2, 'scope' => 'account'],
        ], $this->ask());
    }

    public function testABrokenAnnouncementLeavesTheOthers(): void
    {
        $this->loginAsPlainUser();
        $hook = $this->container['hook'];
        $hook->on('beige:addons', static fn () => throw new \Error('broken'));
        $hook->on('beige:addons', static fn () => null);
        $hook->on('beige:addons', static fn (): array => [
            'text',
            ['id' => 'no-api', 'scope' => 'project'],
            ['id' => '../etc', 'api' => 1, 'scope' => 'project'],
            ['id' => 'odd', 'api' => 1, 'scope' => 'everything'],
            ['id' => 'artifacts', 'api' => 1, 'scope' => 'project', 'secret' => 'left out'],
            ['id' => 'artifacts', 'api' => 9, 'scope' => 'project'],
        ]);

        $this->assertSame([['id' => 'artifacts', 'api' => 1, 'scope' => 'project']], $this->ask());
    }

    public function testNothingElseOfTheClassCanBeCalled(): void
    {
        $this->loginAsPlainUser();
        $this->expectException(\BadFunctionCallException::class);
        $this->container['api']->getProcedureHandler()->executeProcedure('isValid', ['addon' => []]);
    }

    public function testTheSharedApplicationTokenIsRefused(): void
    {
        $_SESSION = [];
        $this->expectException(AccessDeniedException::class);
        $this->ask();
    }

    public function testTheSharedApplicationTokenIsRefusedEvenWithASession(): void
    {
        $this->loginAsPlainUser();
        $procedures = $this->container['api']->getProcedureHandler();
        unset($this->container['api']);
        $this->container['api'] = new class extends Server {
            public function getUsername(): string
            {
                return 'jsonrpc';
            }
        };

        $this->expectException(AccessDeniedException::class);
        $procedures->executeProcedure('getMyAddons');
    }
}
