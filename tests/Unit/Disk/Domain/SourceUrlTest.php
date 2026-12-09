<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Unit\Disk\Domain;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Voyanara\YandexDisk\Disk\Domain\SourceUrl;
use Voyanara\YandexDisk\Shared\Domain\InvalidValue;
use Voyanara\YandexDisk\Tests\Support\AssertsNoSecretLeak;

/**
 * The link of upload-ext (https://yandex.ru/dev/disk-api/doc/ru/reference/upload-ext): http or https; the SDK also
 * refuses credentials, spaces and control characters, and hides the link (it may be presigned).
 */
final class SourceUrlTest extends TestCase
{
    use AssertsNoSecretLeak;

    public function test_keeps_the_link_and_hides_it_in_dumps(): void
    {
        $url = SourceUrl::fromString('HTTPS://example.com/cat.png?X-Amz-Signature=secret123');

        self::assertSame('HTTPS://example.com/cat.png?X-Amz-Signature=secret123', $url->value());
        self::assertNoSecretLeak($url, 'secret123');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalid(): iterable
    {
        yield 'empty' => [''];
        yield 'ftp' => ['ftp://example.com/a'];
        yield 'no host' => ['https:///a'];
        yield 'credentials' => ['https://user:pass@example.com/a'];
        yield 'user only' => ['https://user@example.com/a'];
        yield 'tab' => ["https://example.com/\ta"];
        yield 'not UTF-8' => ["https://example.com/\xC3\x28"];
        yield 'not a link' => ['http://:80'];
    }

    #[DataProvider('invalid')]
    public function test_refuses(string $url): void
    {
        $this->expectException(InvalidValue::class);

        SourceUrl::fromString($url);
    }
}
