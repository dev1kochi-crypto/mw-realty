<?php

namespace App\Support;

use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Downloads a file from an address somebody typed (a spreadsheet's photo URLs) without letting it
 * reach this server's own network: the host must resolve to public addresses only, the connection is
 * pinned to the address that was checked, every redirect is checked again, and the size is capped.
 */
class PublicDownload
{
    private const MAX_REDIRECTS = 5;

    /** Saves $url to the file $path; throws when it is refused, too large or not found. */
    public static function to(string $path, string $url, int $maxBytes, int $timeout = 30): void
    {
        $uri = new Uri(trim($url));
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            [$uri, $ip] = self::check($uri);
            $port = $uri->getPort() ?? ($uri->getScheme() === 'https' ? 443 : 80);
            $response = Http::timeout($timeout)->withOptions([
                'allow_redirects' => false,
                'decode_content' => false, // the cap counts what lands on disk
                'curl' => [CURLOPT_RESOLVE => ["{$uri->getHost()}:{$port}:{$ip}"]],
                'progress' => function ($total, $done) use ($maxBytes) {
                    if ($total > $maxBytes || $done > $maxBytes) {
                        throw new RuntimeException('The file is too large.');
                    }
                },
            ])->sink($path)->get((string) $uri);

            if ($response->redirect() && $response->header('Location') !== '') {
                $uri = UriResolver::resolve($uri, new Uri($response->header('Location')));
                continue;
            }
            if (!$response->successful()) {
                throw new RuntimeException("The address answered HTTP {$response->status()}.");
            }

            return;
        }
        throw new RuntimeException('Too many redirects.');
    }

    /** @return array{0: Uri, 1: string} the address to request and the public IP it must connect to */
    private static function check(Uri $uri): array
    {
        $host = $uri->getHost();
        if (preg_match('/[^\x20-\x7e]/', $host) && function_exists('idn_to_ascii')) {
            $host = (string) idn_to_ascii($host);
            $uri = $uri->withHost($host);
        }
        if (!in_array($uri->getScheme(), ['http', 'https'], true) || $uri->getUserInfo() !== '' || !preg_match('/^[a-z0-9._-]+$/i', $host)) {
            throw new RuntimeException('Not a public web address.');
        }
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);
        foreach ($ips as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE)) {
                throw new RuntimeException('Not a public web address.');
            }
        }

        return [$uri, $ips[0] ?? throw new RuntimeException('The address could not be found.')];
    }
}
