<?php
declare(strict_types=1);
namespace Kanboard\Plugin\ModMenu\Model;

final class RegistryUrl
{
    public static function accepts(array $source, mixed $url): bool
    {
        return is_string($url) && preg_match('~^'.preg_quote($source['base'],'~').'/releases/[0-9a-f]{32}/zip$~D',$url) === 1;
    }

    public static function source(string $url): ?array
    {
        $endpoint = SourceUrl::canonical($url);
        if (!$endpoint || !preg_match('~^(https://[a-z0-9.-]+(?:/[A-Za-z0-9_-]+)*/registry/v1/sites/[a-f0-9]{32})/plugins\.json$~D',$endpoint,$m)) {
            return null;
        }
        return ['endpoint'=>$endpoint,'id'=>SourceUrl::id($endpoint),'base'=>$m[1]];
    }
}
