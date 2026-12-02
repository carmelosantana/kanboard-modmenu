<?php

use Kanboard\Plugin\ModMenu\Exception\ModMenuException;
use Kanboard\Plugin\ModMenu\Model\ArchiveDownloader;
use Kanboard\Plugin\ModMenu\Model\PluginArchive;
use PHPUnit\Framework\TestCase;

class ArchiveDownloaderTest extends TestCase
{
    public function testPublicAddressPolicy(): void
    {
        foreach ([
            '0.0.0.0', '10.255.255.255', '100.64.0.1', '100.127.255.254',
            '127.0.0.1', '127.255.255.254', '169.254.169.254', '172.16.0.1',
            '172.31.255.254', '192.168.3.4', '192.0.0.8', '192.0.2.1',
            '198.18.0.1', '198.51.100.1', '203.0.113.1', '224.0.0.1',
            '239.255.255.255', '240.0.0.1', '255.255.255.255', '::', '::1',
            'fc00::1', 'fdff::1', 'fe80::1', 'febf::1', 'ff02::1', '2001:db8::1',
            '3fff::1', '64:ff9b::7f00:1', '2002:7f00:1::1',
            '::ffff:127.0.0.1', '::ffff:192.168.3.4', '::ffff:100.64.0.1',
            '::ffff:192.0.2.1', '::ffff:224.0.0.1', 'invalid',
        ] as $ip) {
            $this->assertFalse(ArchiveDownloader::isPublicAddress($ip), $ip);
        }

        foreach (['140.82.112.3', '2606:50c0:8000::153', '::ffff:140.82.112.3'] as $ip) {
            $this->assertTrue(ArchiveDownloader::isPublicAddress($ip), $ip);
        }
    }

    public function testMixedAndEmptyAnswersAreRefusedBeforeTransport(): void
    {
        foreach ([['140.82.112.3', '192.168.3.4'], ['2606:50c0:8000::153', '::1'], []] as $answers) {
            $downloader = new ArchiveDownloader(
                fn ($host) => $answers,
                fn () => $this->fail('Transport must only receive approved hops.')
            );

            $this->assertRefused($downloader, 'The download was refused: downloads.example is not a public address.');
        }
    }

    public function testIpv4FallbackIsCheckedAlongsideDnsIpv6Answers(): void
    {
        $resolve = (new ReflectionMethod(ArchiveDownloader::class, 'resolveHost'))->getClosure();
        $downloader = new ArchiveDownloader(
            fn ($host) => $resolve(
                $host,
                function ($name, $types) {
                    $this->assertSame('downloads.example.', $name);
                    $this->assertSame(DNS_A | DNS_AAAA, $types);
                    return [['ipv6' => '2606:50c0:8000::153']];
                },
                function ($name) {
                    $this->assertSame('downloads.example', $name);
                    return ['140.82.112.3', '127.0.0.1'];
                }
            ),
            fn () => $this->fail('A private fallback address must block the download.')
        );

        $this->assertRefused($downloader, 'The download was refused: downloads.example is not a public address.');
    }

    public function testPublicIpv4FallbackIsPinnedWhenDnsHasNoARecords(): void
    {
        $resolve = (new ReflectionMethod(ArchiveDownloader::class, 'resolveHost'))->getClosure();
        $downloader = new ArchiveDownloader(
            fn ($host) => $resolve(
                $host,
                fn () => [['ipv6' => '2606:50c0:8000::153']],
                fn () => ['140.82.112.3']
            ),
            function ($url, $address, $header, $write) {
                $this->assertSame('140.82.112.3', $address);
                $write(null, 'archive');
                return [200, null];
            }
        );

        $path = $downloader->download('https://downloads.example/plugin.zip');
        try {
            $this->assertSame('archive', file_get_contents($path));
        } finally {
            unlink($path);
        }
    }

    public function testIpv4FallbackIsSkippedWhenDnsReturnsARecords(): void
    {
        $resolve = (new ReflectionMethod(ArchiveDownloader::class, 'resolveHost'))->getClosure();
        $addresses = $resolve(
            'downloads.example',
            fn () => [['ip' => '140.82.112.3'], ['ipv6' => '2606:50c0:8000::153']],
            fn () => $this->fail('IPv4 fallback must be skipped when DNS returns an A record.')
        );

        $this->assertSame(['140.82.112.3', '2606:50c0:8000::153'], $addresses);
    }

    public function testEachRedirectHopIsResolvedAndPinned(): void
    {
        $resolved = [];
        $addresses = ['downloads.example' => '140.82.112.3', 'assets.example' => '2606:50c0:8000::153'];
        $downloader = new ArchiveDownloader(
            function ($host) use (&$resolved, $addresses) {
                $resolved[] = $host;
                return [$addresses[$host]];
            },
            function ($url, $address, $header, $write) use (&$resolved) {
                if ($url === 'https://downloads.example/plugin.zip') {
                    $this->assertSame(['downloads.example'], $resolved);
                    $this->assertSame('140.82.112.3', $address);
                    $write(null, 'redirect body');
                    return [302, 'https://assets.example/plugin.zip'];
                }
                $this->assertSame(['downloads.example', 'assets.example'], $resolved);
                $this->assertSame('https://assets.example/plugin.zip', $url);
                $this->assertSame('2606:50c0:8000::153', $address);
                $write(null, 'archive');
                return [200, null];
            }
        );

        $path = $downloader->download('https://downloads.example/plugin.zip');
        try {
            $this->assertSame('archive', file_get_contents($path));
        } finally {
            unlink($path);
        }
    }

    public function testUnsafeRedirectsNeverReachTransport(): void
    {
        foreach ([
            'http://assets.example/plugin.zip' => 'The download URL must be a valid https:// URL.',
            'https://assets.example/plugin.zip' => 'The download was refused: assets.example is not a public address.',
        ] as $location => $message) {
            $calls = 0;
            $downloader = new ArchiveDownloader(
                fn ($host) => [$host === 'downloads.example' ? '140.82.112.3' : '::1'],
                function () use (&$calls, $location) {
                    $this->assertSame(1, ++$calls);
                    return [302, $location];
                }
            );

            $this->assertRefused($downloader, $message);
            $this->assertSame(1, $calls);
        }
    }

    public function testSixthRedirectIsRefused(): void
    {
        $calls = 0;
        $downloader = new ArchiveDownloader(
            fn () => ['140.82.112.3'],
            function ($url, $address) use (&$calls) {
                $this->assertSame('140.82.112.3', $address);
                return [302, 'https://downloads.example/hop-' . ++$calls];
            }
        );

        $this->assertRefused($downloader, 'Too many redirects while downloading the plugin archive.');
        $this->assertSame(6, $calls);
    }

    public function testContentLengthOverCapAbortsBeforeBody(): void
    {
        $before = $this->tempFiles();
        $downloader = new ArchiveDownloader(
            fn () => ['140.82.112.3'],
            function ($url, $address, $header) use ($before) {
                $path = $this->newTempFile($before);
                $line = 'Content-Length: ' . (PluginArchive::MAX_ARCHIVE_BYTES + 1) . "\r\n";
                $this->assertSame(0, $this->invokeCallback($header, $line));
                $this->assertSame(0, filesize($path));
                return [0, null];
            }
        );

        $this->assertRefused($downloader, 'The plugin archive is larger than 50 MB.');
        $this->assertSame($before, $this->tempFiles());
    }

    public function testStreamingAcceptsExactlyTheCapAndAbortsOnTheNextByte(): void
    {
        $before = $this->tempFiles();
        foreach ([false, true] as $oversized) {
            $downloader = new ArchiveDownloader(
                fn () => ['140.82.112.3'],
                function ($url, $address, $header, $write) use ($before, $oversized) {
                    $path = $this->newTempFile($before);
                    $chunk = str_repeat('x', 1024 * 1024);
                    for ($bytes = 0; $bytes < PluginArchive::MAX_ARCHIVE_BYTES; $bytes += strlen($chunk)) {
                        $this->assertSame(strlen($chunk), $this->invokeCallback($write, $chunk));
                    }
                    clearstatcache(true, $path);
                    $this->assertSame(PluginArchive::MAX_ARCHIVE_BYTES, filesize($path));
                    if ($oversized) {
                        $this->assertSame(0, $this->invokeCallback($write, 'x'));
                        return [0, null];
                    }
                    return [200, null];
                }
            );

            if ($oversized) {
                $this->assertRefused($downloader, 'The plugin archive is larger than 50 MB.');
            } else {
                $path = $downloader->download('https://downloads.example/plugin.zip');
                try {
                    $this->assertSame(PluginArchive::MAX_ARCHIVE_BYTES, filesize($path));
                } finally {
                    unlink($path);
                }
            }
            $this->assertSame($before, $this->tempFiles());
        }
    }

    public function testRedirectBodiesCountTowardsTheArchiveLimit(): void
    {
        $before = $this->tempFiles();
        $calls = 0;
        $downloader = new ArchiveDownloader(
            fn () => ['140.82.112.3'],
            function ($url, $address, $header, $write) use (&$calls) {
                ++$calls;
                $chunk = str_repeat('x', 1024 * 1024);
                for ($mb = 0; $mb < 40; ++$mb) {
                    $expected = $calls === 2 && $mb === 10 ? 0 : strlen($chunk);
                    $this->assertSame($expected, $this->invokeCallback($write, $chunk));
                    if ($expected === 0) {
                        return [0, null];
                    }
                }
                return $calls < 6 ? [302, 'https://downloads.example/hop-' . $calls] : [200, null];
            }
        );

        $this->assertRefused($downloader, 'The plugin archive is larger than 50 MB.');
        $this->assertSame(2, $calls);
        $this->assertSame($before, $this->tempFiles());
    }

    public function testCatalogHeaderUsesRemainingBytesAcrossRedirects(): void
    {
        $before = $this->tempFiles();
        $downloader = new ArchiveDownloader(
            fn () => ['140.82.112.3'],
            function ($url, $address, $header, $write) {
                if ($url === 'https://downloads.example/redirect') {
                    $chunk = str_repeat('x', 3 * 1024 * 1024);
                    $this->assertSame(strlen($chunk), $this->invokeCallback($write, $chunk));
                    return [302, 'https://downloads.example/file'];
                }
                $this->assertSame(0, $this->invokeCallback($header, "Content-Length: 3145728\r\n"));
                return [0, null];
            }
        );

        try {
            $downloader->fetchJson('https://downloads.example/redirect');
            $this->fail('Expected the listing to exceed its remaining byte budget.');
        } catch (ModMenuException $e) {
            $this->assertSame('The directory listing is larger than 5 MB.', $e->getMessage());
        }
        $this->assertSame($before, $this->tempFiles());
    }

    /** @dataProvider redirectDeadlines */
    public function testRedirectsUseOneDeadlineIncludingAddressResolution(string $method, int $total, int $connect, string $message): void
    {
        $before = $this->tempFiles();
        $now = 0;
        $calls = 0;
        $downloader = new ArchiveDownloader(
            static function () use (&$now) {
                $now += 1;
                return ['140.82.112.3'];
            },
            function ($url, $address, $header, $write, $headers, $timeout, $connectTimeout) use (&$now, &$calls, $total, $connect) {
                if (++$calls === 1) {
                    $this->assertSame($total - 1, $timeout);
                    $this->assertSame($connect, $connectTimeout);
                    $now = $total - 2001;
                    return [302, 'https://assets.example/file'];
                }
                $this->assertSame(2000, $timeout);
                $this->assertSame(2000, $connectTimeout);
                $now = $total;
                $this->assertSame(0, $this->invokeCallback($header, "HTTP/2 200\r\n"));
                $this->assertSame(0, $this->invokeCallback($write, '[]'));
                return [0, null];
            },
            static function () use (&$now): int {
                return $now;
            }
        );

        try {
            $downloader->$method('https://downloads.example/redirect');
            $this->fail('Expected the transfer to exceed the deadline.');
        } catch (ModMenuException $e) {
            $this->assertSame($message, $e->getMessage());
        }
        $this->assertSame(2, $calls);
        $this->assertSame($before, $this->tempFiles());
    }

    public static function redirectDeadlines(): array
    {
        return [
            'archive' => ['download', 120000, 10000, 'Unable to download the plugin archive.'],
            'catalog' => ['fetchJson', 15000, 5000, "Couldn't load this directory listing."],
        ];
    }

    public function testCatalogContentLengthOverCapAbortsBeforeBody(): void
    {
        $before = $this->tempFiles();
        $downloader = new ArchiveDownloader(
            fn () => ['140.82.112.3'],
            function ($url, $address, $header) use ($before) {
                $path = $this->newTempFile($before);
                $line = 'Content-Length: ' . (5 * 1024 * 1024 + 1) . "\r\n";
                $this->assertSame(0, $this->invokeCallback($header, $line));
                $this->assertSame(0, filesize($path));
                return [0, null];
            }
        );

        try {
            $downloader->fetchJson('https://downloads.example/plugins.json');
            $this->fail('Expected the listing to be refused.');
        } catch (ModMenuException $e) {
            $this->assertSame('The directory listing is larger than 5 MB.', $e->getMessage());
        }
        $this->assertSame($before, $this->tempFiles());
    }

    public function testFirstHopHeadersOnlyOnHopZero(): void
    {
        $calls = [];
        $downloader = new ArchiveDownloader(
            fn () => ['140.82.112.3'],
            function ($url, $address, $header, $write, $headers) use (&$calls) {
                $calls[] = $headers;
                if (count($calls) === 1) {
                    return [302, 'https://objects.example/x?sig=1'];
                }
                $this->assertSame('https://objects.example/x?sig=1', $url);
                $write(null, 'archive');
                return [200, null];
            }
        );

        $path = $downloader->downloadWith('https://api.github.com/a', ['Authorization: Bearer T'], ['Accept: application/octet-stream']);
        unlink($path);
        $this->assertCount(2, $calls);
        $this->assertSame(['Accept: application/octet-stream', 'Authorization: Bearer T'], $calls[0]);
        $this->assertSame(['Accept: application/octet-stream'], $calls[1]);
    }

    public function testRedirectBackToApiHostCarriesNoToken(): void
    {
        $calls = [];
        $downloader = new ArchiveDownloader(
            fn () => ['140.82.112.3'],
            function ($url, $address, $header, $write, $headers) use (&$calls) {
                $calls[] = [$url, $headers];
                if (count($calls) === 1) {
                    return [302, 'https://api.github.com/x'];
                }
                $write(null, 'archive');
                return [200, null];
            }
        );

        $path = $downloader->downloadWith('https://api.github.com/a', ['Authorization: Bearer T'], []);
        unlink($path);
        $this->assertSame(['https://api.github.com/x', []], $calls[1]);
        $this->assertStringNotContainsString('Authorization', implode("\n", $calls[1][1]));
    }

    public function testNoRedirectModeRefuses3xx(): void
    {
        $before = $this->tempFiles();
        $calls = 0;
        $downloader = new ArchiveDownloader(
            fn () => ['140.82.112.3'],
            function () use (&$calls) {
                ++$calls;
                return [302, 'https://objects.example/x'];
            }
        );

        try {
            $downloader->fetchJsonWith('https://api.github.com/a', ['Authorization: Bearer T'], 1024 * 1024, false, []);
            $this->fail('Expected the redirect to be refused.');
        } catch (ModMenuException $e) {
            $this->assertSame("Couldn't load this directory listing.", $e->getMessage());
        }
        $this->assertSame(1, $calls);
        $this->assertSame($before, $this->tempFiles());
    }

    public function testRedirectWithFragmentRefused(): void
    {
        $calls = 0;
        $downloader = new ArchiveDownloader(
            fn () => ['140.82.112.3'],
            function () use (&$calls) {
                ++$calls;
                return [302, 'https://h.example/x#frag'];
            }
        );

        $this->assertRefused($downloader, 'The download URL must be a valid https:// URL.');
        $this->assertSame(1, $calls);
    }

    public function testInitialUrlWithFragmentRefused(): void
    {
        foreach (['https://downloads.example/plugin.zip#x', 'https://downloads.example/plugin.zip#'] as $url) {
            $downloader = new ArchiveDownloader(
                fn () => ['140.82.112.3'],
                fn () => $this->fail('A fragment URL must never reach transport.')
            );
            try {
                $downloader->download($url);
                $this->fail('Expected the fragment URL to be refused.');
            } catch (ModMenuException $e) {
                $this->assertSame('The download URL must be a valid https:// URL.', $e->getMessage());
            }
        }
    }

    public function testFetchJsonWithHonoursByteLimit(): void
    {
        $before = $this->tempFiles();
        $downloader = new ArchiveDownloader(
            fn () => ['140.82.112.3'],
            function ($url, $address, $header, $write) {
                $this->assertSame(1024 * 1024, $this->invokeCallback($write, str_repeat('x', 1024 * 1024)));
                $this->assertSame(0, $this->invokeCallback($write, 'x'));
                return [0, null];
            }
        );

        try {
            $downloader->fetchJsonWith('https://api.github.com/a', [], 1024 * 1024, false, []);
            $this->fail('Expected the oversize body to be refused.');
        } catch (ModMenuException $e) {
            $this->assertSame('The directory listing is larger than 1 MB.', $e->getMessage());
        }
        $this->assertSame($before, $this->tempFiles());
    }

    public function testFetchJsonWithDecodesAndSendsHeaders(): void
    {
        $downloader = new ArchiveDownloader(
            fn () => ['140.82.112.3'],
            function ($url, $address, $header, $write, $headers) {
                $this->assertSame(['Accept: application/vnd.github+json', 'Authorization: Bearer T'], $headers);
                $write(null, '{"assets":[]}');
                return [200, null];
            }
        );

        $this->assertSame(
            ['assets' => []],
            $downloader->fetchJsonWith('https://api.github.com/a', ['Authorization: Bearer T'], 1024 * 1024, false, ['Accept: application/vnd.github+json'])
        );
    }

    public function testCurlOptionsArePinned(): void
    {
        $timeout = 2500;
        $connectTimeout = 1000;
        $options = (new ReflectionMethod(ArchiveDownloader::class, 'curlOptions'))->invoke(
            null,
            'https://api.github.com/a',
            '140.82.112.3',
            fn () => 0,
            fn () => 0,
            ['Authorization: Bearer T'],
            $timeout,
            $connectTimeout
        );

        $this->assertFalse($options[CURLOPT_FOLLOWLOCATION]);
        $this->assertSame(CURLPROTO_HTTPS, $options[CURLOPT_PROTOCOLS]);
        $this->assertSame(CURLPROTO_HTTPS, $options[CURLOPT_REDIR_PROTOCOLS]);
        $this->assertSame('', $options[CURLOPT_PROXY]);
        $this->assertSame($connectTimeout, $options[CURLOPT_CONNECTTIMEOUT_MS]);
        $this->assertSame($timeout, $options[CURLOPT_TIMEOUT_MS]);
        $this->assertArrayHasKey(CURLOPT_VERBOSE, $options);
        $this->assertFalse($options[CURLOPT_VERBOSE]);
        $this->assertArrayNotHasKey(CURLINFO_HEADER_OUT, $options);
        $this->assertSame(['api.github.com:443:140.82.112.3'], $options[CURLOPT_RESOLVE]);
    }

    public function testLastStatusIsTheFinalHopStatus(): void
    {
        $calls = 0;
        $downloader = new ArchiveDownloader(
            fn () => ['140.82.112.3'],
            function () use (&$calls) {
                return ++$calls === 1 ? [302, 'https://objects.example/x'] : [403, null];
            }
        );

        $this->assertSame(0, $downloader->lastStatus());
        $this->assertRefused($downloader, 'Unable to download the plugin archive.');
        $this->assertSame(403, $downloader->lastStatus());
    }

    public function testLastHopIsTheIndexOfTheMostRecentRequestAndResetsPerCall(): void
    {
        $calls = 0;
        $downloader = new ArchiveDownloader(
            fn () => ['140.82.112.3'],
            function () use (&$calls) {
                $calls++;
                return $calls <= 2 ? [302, 'https://objects.example/x' . $calls] : [403, null];
            }
        );

        $this->assertSame(0, $downloader->lastHop());
        $this->assertRefused($downloader, 'Unable to download the plugin archive.');
        $this->assertSame(2, $downloader->lastHop());
        $this->assertSame(403, $downloader->lastStatus());

        $this->assertRefused($downloader, 'Unable to download the plugin archive.');
        $this->assertSame(0, $downloader->lastHop());
        $this->assertSame(403, $downloader->lastStatus());
    }

    private function invokeCallback(callable $callback, string $data): mixed
    {
        try {
            return $callback(null, $data);
        } catch (\Throwable $e) {
            $this->fail('callback must return the abort value, not throw: ' . $e->getMessage());
        }
    }

    private function assertRefused(ArchiveDownloader $downloader, string $message): void
    {
        try {
            $path = $downloader->download('https://downloads.example/plugin.zip');
            if (is_file($path)) {
                unlink($path);
            }
            $this->fail('Expected the download to be refused.');
        } catch (ModMenuException $e) {
            $this->assertSame($message, $e->getMessage());
        }
    }

    private function tempFiles(): array
    {
        return glob(sys_get_temp_dir() . '/modmenu_dl*');
    }

    private function newTempFile(array $before): string
    {
        $files = array_values(array_diff($this->tempFiles(), $before));
        $this->assertCount(1, $files);
        return $files[0];
    }
}
