<?php
declare(strict_types=1);
namespace Kanboard\Plugin\ModMenu\Test;
use Kanboard\Plugin\ModMenu\Model;
final class RegistryFetcherTest extends \PHPUnit\Framework\TestCase
{
    public function testRegistryFetcher(): void
    {
        $url = 'https://registry.example/registry/v1/sites/'.str_repeat('a',32);
        $source = Model\RegistryUrl::source($url.'/plugins.json');
        $file = $url.'/releases/'.str_repeat('b',32).'/zip';
        self::assertTrue(Model\RegistryUrl::accepts($source,$file));
        self::assertFalse(Model\RegistryUrl::accepts($source,str_replace('registry.example','other.example',$file)));
        self::assertFalse(Model\RegistryUrl::accepts($source,str_replace(str_repeat('a',32),str_repeat('f',32),$file)));
        $hits=0;
        $d = new Model\ArchiveDownloader(fn()=>['8.8.8.8'],function() use (&$hits,$file) { ++$hits; return [302,$file]; });
        try { $d->registryDownload($file,['Authorization: Bearer placeholder']); self::fail(); }
        catch (\Kanboard\Plugin\ModMenu\Exception\ModMenuException $e) { self::assertSame(1,$hits); }
    }
}
