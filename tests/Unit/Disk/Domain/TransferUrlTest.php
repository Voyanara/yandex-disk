<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Unit\Disk\Domain;

use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;
use Voyanara\YandexDisk\Disk\Domain\TransferUrl;
use Voyanara\YandexDisk\Shared\Domain\InvalidValue;
use Voyanara\YandexDisk\Tests\Support\AssertsNoSecretLeak;

/**
 * Upload and download links. They act as short-lived credentials (30 minutes for uploads,
 * docs-official/spec/10-files.md), so only the host may appear in dumps and errors.
 */
final class TransferUrlTest extends TestCase
{
    use AssertsNoSecretLeak;

    // Upload link seen on the Polygon (08.12.2026), docs-official/poligon-probe/out/06-upload-link.json.
    private const string UPLOAD = 'https://uploader811mbaeji.disk.yandex.net:443/upload-target/20261209T014812.082.utd.14udpwfa22jvge3ymw66d955n-k811mbaeji.558590';

    public function test_keeps_a_yandex_transfer_link(): void
    {
        $url = TransferUrl::fromString(self::UPLOAD);

        self::assertSame(self::UPLOAD, $url->value());
        self::assertSame('uploader811mbaeji.disk.yandex.net', $url->host());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function rejected(): iterable
    {
        yield 'API host' => ['https://cloud-api.yandex.net/v1/disk'];
        yield 'foreign host' => ['https://evil.com/upload-target/x'];
        yield 'plain http' => ['http://uploader1d.dst.yandex.net/upload-target/x'];
        yield 'empty' => [''];
    }

    #[DataProvider('rejected')]
    public function test_rejects_a_link_outside_yandex_transfer_hosts(string $url): void
    {
        $this->expectException(InvalidValue::class);

        TransferUrl::fromString($url);
    }

    public function test_error_message_and_trace_show_no_path_or_query(): void
    {
        try {
            TransferUrl::fromString('https://evil.com/upload-target/secret-part?sign=secret-sign');
            self::fail('Expected InvalidValue');
        } catch (InvalidValue $e) {
            self::assertStringNotContainsString('secret', $e->getMessage());
            self::assertStringContainsString('evil.com', $e->getMessage());
            self::assertTraceHasNoSecret($e, 'secret');
        }
    }

    public function test_dump_shows_only_the_host(): void
    {
        $printed = print_r(TransferUrl::fromString(self::UPLOAD), true);

        self::assertStringContainsString('uploader811mbaeji.disk.yandex.net', $printed);
    }

    public function test_does_not_leak_through_dumps_and_encoders(): void
    {
        self::assertNoSecretLeak(TransferUrl::fromString(self::UPLOAD), 'upload-target');
    }

    public function test_cannot_be_serialized(): void
    {
        $this->expectException(LogicException::class);

        serialize(TransferUrl::fromString(self::UPLOAD));
    }

    public function test_cannot_be_forged_through_unserialize(): void
    {
        $class = TransferUrl::class;
        $value = 'https://evil.com/x';
        $forged = \sprintf('O:%d:"%s":1:{s:5:"value";s:%d:"%s";}', \strlen($class), $class, \strlen($value), $value);

        $this->expectException(Throwable::class);

        unserialize($forged);
    }
}
