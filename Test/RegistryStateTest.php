<?php
declare(strict_types=1);
namespace Kanboard\Plugin\ModMenu\Test;
use Kanboard\Plugin\ModMenu\Model;
final class RegistryStateTest extends \PHPUnit\Framework\TestCase
{
    public function testRegistryState(): void
    {
        $url = 'https://registry.example/registry/v1/sites/'.str_repeat('a',32).'/plugins.json';
        $source = Model\RegistryUrl::source($url);
        self::assertSame(Model\SourceRepository::sourceKey($url),$source['id']);
        self::assertNull(Model\RegistryUrl::source($url.'?a=1'));
        $doc = ['version'=>1,'epoch'=>str_repeat('a',32),'generation'=>1,'sources'=>[$source['id']=>['url'=>$url,'token_ref'=>'vault://1/token']],'bindings'=>[],'removed'=>[],'seen'=>[],'dismissed'=>[]];
        self::assertTrue(Model\PrivateState::validate($doc));
        $doc['sources'] = [];
        $doc['removed'][$source['id']] = $url;
        self::assertTrue(Model\PrivateState::validate($doc));
    }
}
