<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Unit\Shared\Domain;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Voyanara\YandexDisk\Shared\Domain\YandexHosts;

final class YandexHostsTest extends TestCase
{
    /**
     * The only host that receives the OAuth token.
     * Sources: docs-official/spec/00-general.md §1; operation links seen on the Polygon (spec/README.md, answer 1).
     *
     * @return iterable<string, array{string}>
     */
    public static function api_urls(): iterable
    {
        yield 'operation, path form' => ['https://cloud-api.yandex.net/v1/disk/operations/86adbe5aeac9e621ec6ff61ed8bee3fa'];
        yield 'operation, query form' => ['https://cloud-api.yandex.net/v1/disk/operations?id=86adbe5aeac9e621'];
        yield 'resource link after publish' => ['https://cloud-api.yandex.net/v1/disk/resources?path=disk%3A%2Ffoo'];
        yield 'explicit port 443' => ['https://cloud-api.yandex.net:443/v1/disk'];
        yield 'upper-case host' => ['https://CLOUD-API.YANDEX.NET/v1/disk'];
    }

    #[DataProvider('api_urls')]
    public function test_recognises_an_api_url(string $url): void
    {
        self::assertTrue(YandexHosts::isApiUrl($url));
    }

    /**
     * Hosts that serve file contents and get no token.
     * Polygon run 08.12.2026: uploader811mbaeji.disk.yandex.net, downloader.disk.yandex.ru, mds.storage.yandex.net.
     * Documentation examples: uploader1d.dst.yandex.net, downloader.dst.yandex.ru.
     *
     * @return iterable<string, array{string}>
     */
    public static function transfer_urls(): iterable
    {
        yield 'uploader seen on the Polygon' => ['https://uploader811mbaeji.disk.yandex.net:443/upload-target/20261209T014812.082.utd.k811mbaeji.558590'];
        yield 'uploader from the documentation' => ['https://uploader1d.dst.yandex.net:443/upload-target/20140818T001303.7z8c'];
        yield 'downloader seen on the Polygon' => ['https://downloader.disk.yandex.ru/disk/53139aa0?uid=1&filename=a.txt'];
        yield 'downloader from the documentation' => ['https://downloader.dst.yandex.ru/disk/53139aa0et584d3bac7eeab405d3574b/535320b4'];
        yield 'storage after the 302 redirect' => ['https://mds.storage.yandex.net/get-mpfs/123/abc?disposition=attachment'];
    }

    #[DataProvider('transfer_urls')]
    public function test_recognises_a_transfer_url(string $url): void
    {
        self::assertTrue(YandexHosts::isTransferUrl($url));
    }

    #[DataProvider('transfer_urls')]
    public function test_a_transfer_url_never_gets_the_token(string $url): void
    {
        self::assertFalse(YandexHosts::isApiUrl($url));
    }

    #[DataProvider('api_urls')]
    public function test_the_api_host_is_not_a_transfer_host(string $url): void
    {
        self::assertFalse(YandexHosts::isTransferUrl($url));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function rejected_for_both(): iterable
    {
        yield 'plain http' => ['http://cloud-api.yandex.net/v1/disk'];
        yield 'plain http transfer' => ['http://downloader.disk.yandex.ru/disk/x'];
        yield 'other port' => ['https://cloud-api.yandex.net:8443/v1/disk'];
        yield 'userinfo trick' => ['https://cloud-api.yandex.net@evil.com/v1/disk'];
        yield 'userinfo on transfer' => ['https://user:pass@downloader.disk.yandex.ru/disk/x'];
        yield 'fragment' => ['https://cloud-api.yandex.net/v1/disk#x'];
        yield 'host as a prefix of an evil host' => ['https://cloud-api.yandex.net.evil.com/v1/disk'];
        yield 'host in the path' => ['https://evil.com/cloud-api.yandex.net/v1/disk'];
        yield 'trailing dot' => ['https://cloud-api.yandex.net./v1/disk'];
        yield 'IPv4 literal' => ['https://77.88.8.8/v1/disk'];
        yield 'IPv6 literal' => ['https://[2a02:6b8::1]/v1/disk'];
        yield 'space' => ['https://cloud-api.yandex.net/v1/disk x'];
        yield 'backslash' => ['https://cloud-api.yandex.net\\@evil.com/v1/disk'];
        yield 'control character' => ["https://cloud-api.yandex.net/v1/disk\n"];
        yield 'non-ASCII host' => ['https://облако.yandex.net/v1/disk'];
        yield 'protocol-relative' => ['//cloud-api.yandex.net/v1/disk'];
        yield 'relative path' => ['/v1/disk'];
        yield 'empty' => [''];
        yield 'not a URL' => ['cloud-api.yandex.net'];
        // Parser-confusion vectors found by the security review (09.12.2026).
        yield 'port then userinfo' => ['https://cloud-api.yandex.net:443@evil.com/v1/disk'];
        yield 'encoded slash in userinfo' => ['https://cloud-api.yandex.net%2F@evil.com/v1/disk'];
        yield 'empty userinfo' => ['https://@cloud-api.yandex.net/v1/disk'];
        yield 'question mark before at' => ['https://evil.com?@cloud-api.yandex.net/v1/disk'];
        yield 'fragment before at' => ['https://downloader.disk.yandex.ru#@evil.com/'];
        yield 'empty fragment' => ['https://cloud-api.yandex.net/v1/disk#'];
        yield 'single slash' => ['https:/cloud-api.yandex.net/v1/disk'];
        yield 'backslashes instead of slashes' => ['https:\\cloud-api.yandex.net/v1/disk'];
        yield 'ideographic full stop' => ['https://cloud-api。yandex.net/v1/disk'];
        yield 'encoded slash in host' => ['https://evil.com%2f.disk.yandex.net/x'];
        yield 'hex IP' => ['https://0x4d.0x58.8.8/v1/disk'];
        yield 'decimal IP' => ['https://2130706433/v1/disk'];
        yield 'underscore in host' => ['https://a_b.disk.yandex.net/x'];
        yield 'label starting with hyphen' => ['https://-a.disk.yandex.net/x'];
        yield 'port with leading zero' => ['https://cloud-api.yandex.net:0443/v1/disk'];
        yield 'port with plus' => ['https://cloud-api.yandex.net:+443/v1/disk'];
        yield 'port out of range (parse_url fails)' => ['https://cloud-api.yandex.net:66979/v1/disk'];
        yield 'non-ASCII in path' => ['https://downloader.disk.yandex.ru/файл'];
        yield 'trailing line feed' => ["https://cloud-api.yandex.net/v1/disk\n"];
        yield 'very long host' => ['https://' . str_repeat('a.', 200000) . 'disk.yandex.net/x'];
    }

    #[DataProvider('rejected_for_both')]
    public function test_rejects_an_unsafe_api_url(string $url): void
    {
        self::assertFalse(YandexHosts::isApiUrl($url));
    }

    #[DataProvider('rejected_for_both')]
    public function test_rejects_an_unsafe_transfer_url(string $url): void
    {
        self::assertFalse(YandexHosts::isTransferUrl($url));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function outside_the_api(): iterable
    {
        yield 'other path' => ['https://cloud-api.yandex.net/robots.txt'];
        yield 'dot segments out of /v1/' => ['https://cloud-api.yandex.net/v1/../robots.txt'];
        yield 'encoded dot segments' => ['https://cloud-api.yandex.net/v1/%2e%2e/robots.txt'];
        yield 'single dot segment' => ['https://cloud-api.yandex.net/v1/./disk'];
    }

    #[DataProvider('outside_the_api')]
    public function test_api_url_must_point_into_the_api(string $url): void
    {
        self::assertFalse(YandexHosts::isApiUrl($url));
    }

    public function test_upper_case_scheme_is_accepted(): void
    {
        self::assertTrue(YandexHosts::isApiUrl('HTTPS://cloud-api.yandex.net/v1/disk'));
    }

    public function test_returns_the_host_of_a_transfer_url_only(): void
    {
        self::assertSame('downloader.disk.yandex.ru', YandexHosts::transferHost('https://downloader.disk.yandex.ru/disk/x'));
        self::assertNull(YandexHosts::transferHost('https://cloud-api.yandex.net/v1/disk'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function foreign_transfer_hosts(): iterable
    {
        yield 'web interface itself' => ['https://disk.yandex.ru/client/disk'];
        yield 'suffix glued to a label' => ['https://evilstorage.yandex.net/x'];
        yield 'another glued label' => ['https://xdisk.yandex.net/x'];
        yield 'suffix in the middle' => ['https://a.storage.yandex.net.evil.com/x'];
        yield 'other Yandex service' => ['https://mail.yandex.ru/x'];
        yield 'public link host' => ['https://yadi.sk/d/abc'];
    }

    #[DataProvider('foreign_transfer_hosts')]
    public function test_rejects_a_host_outside_the_transfer_list(string $url): void
    {
        self::assertFalse(YandexHosts::isTransferUrl($url));
    }
}
