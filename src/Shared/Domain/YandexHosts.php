<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Shared\Domain;

/**
 * The single host policy of the SDK.
 *
 * The OAuth token goes only to the REST API host. File contents travel through Yandex upload, download and storage
 * hosts without the token: a test run against the live API (08.12.2026) showed that download links and their 302
 * redirects work without it. Any other address is refused, so a tampered response cannot redirect the SDK elsewhere.
 */
final class YandexHosts
{
    public const string API_HOST = 'cloud-api.yandex.net';

    /**
     * Seen in a test run against the live API (08.12.2026): uploader…disk.yandex.net, downloader.disk.yandex.ru,
     * mds.storage.yandex.net.
     * In the documentation: uploader…dst.yandex.net, downloader.dst.yandex.ru.
     */
    public const array TRANSFER_HOST_SUFFIXES = [
        'disk.yandex.net',
        'disk.yandex.ru',
        'dst.yandex.net',
        'dst.yandex.ru',
        'storage.yandex.net',
    ];

    private const int MAX_HOST_LENGTH = 253;

    /**
     * Whether the URL may receive the OAuth token: https, the API host, a path under /v1/ without dot segments.
     */
    public static function isApiUrl(#[\SensitiveParameter] string $url): bool
    {
        $parts = self::parse($url);

        return $parts !== null
            && $parts['host'] === self::API_HOST
            && str_starts_with($parts['path'], '/v1/')
            && preg_match('#(?:^|/)(?:\.|%2e){1,2}(?:/|$)#i', $parts['path']) !== 1;
    }

    /**
     * Whether the URL is a Yandex upload or download address (a subdomain of one of the transfer suffixes).
     */
    public static function isTransferUrl(#[\SensitiveParameter] string $url): bool
    {
        return self::transferHost($url) !== null;
    }

    /**
     * The lower-case host of a Yandex upload or download address, or null for any other URL.
     */
    public static function transferHost(#[\SensitiveParameter] string $url): ?string
    {
        $host = self::host($url);
        if ($host === null) {
            return null;
        }

        return array_any(self::TRANSFER_HOST_SUFFIXES, static fn(string $suffix): bool => str_ends_with($host, '.' . $suffix))
            ? $host
            : null;
    }

    /**
     * The lower-case host of a URL that passes the common checks, or null.
     */
    public static function host(#[\SensitiveParameter] string $url): ?string
    {
        return self::parse($url)['host'] ?? null;
    }

    /**
     * Common checks: printable ASCII only (no whitespace, control characters or backslashes), the https scheme,
     * an authority that is exactly the host or "host:443" (so no userinfo or odd port spellings), no fragment and
     * an ASCII host name (no IP literals, no trailing dot, at most 253 characters).
     *
     * @return array{host: string, path: string}|null
     */
    private static function parse(#[\SensitiveParameter] string $url): ?array
    {
        if (preg_match('/[^\x21-\x7E]|[\\\\#]/', $url) === 1
            || preg_match('#\Ahttps://([^/?]*)#i', $url, $authority) !== 1) {
            return null;
        }

        $parts = parse_url($url);
        if ($parts === false) {
            return null;
        }

        $host = strtolower($parts['host'] ?? '');
        if (\strlen($host) > self::MAX_HOST_LENGTH
            || preg_match('/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}\z/', $host) !== 1) {
            return null;
        }

        $authority = strtolower($authority[1]);
        if ($authority !== $host && $authority !== $host . ':443') {
            return null;
        }

        return ['host' => $host, 'path' => $parts['path'] ?? ''];
    }
}
