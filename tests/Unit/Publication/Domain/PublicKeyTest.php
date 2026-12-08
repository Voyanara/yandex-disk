<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Unit\Publication\Domain;

use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;
use Voyanara\YandexDisk\Publication\Domain\PublicKey;
use Voyanara\YandexDisk\Shared\Domain\InvalidValue;
use Voyanara\YandexDisk\Tests\Support\AssertsNoSecretLeak;

/**
 * A public key or a public link. The SDK never connects to the link itself: it goes into the query of a request to
 * cloud-api.yandex.net, so hosts are not restricted (disk.yandex.com, .kz and others exist).
 * Forms: docs-official/spec/20-publish-public-trash.md, 30-admin-shared-disks.md; yadi.sk from the Polygon run.
 */
final class PublicKeyTest extends TestCase
{
    use AssertsNoSecretLeak;

    /**
     * @return iterable<string, array{string}>
     */
    public static function valid(): iterable
    {
        yield 'short link' => ['https://yadi.sk/d/2mDfjmYS3XkBqF'];
        yield 'short link over http' => ['http://yadi.sk/d/2mDfjmYS3XkBqF'];
        yield 'disk.yandex.ru link' => ['https://disk.yandex.ru/d/5a3f2c1e-7b9d-4e8a-a6c3-1f2e3d4c5b6a'];
        yield 'public hash link' => ['https://disk.yandex.ru/public/?hash=AbCdEf%2BgHiJ%3D'];
        yield 'international domain' => ['https://disk.yandex.com/d/abc'];
        yield 'upper-case scheme' => ['HTTPS://yadi.sk/d/abc'];
        yield 'raw base64 key' => ['IMnB9TiA37bOdlrA3KuSCF6ACK0aDGoq2/WNwmdp0Fk='];
    }

    #[DataProvider('valid')]
    public function test_accepts_a_key_or_a_link(string $key): void
    {
        self::assertSame($key, PublicKey::fromString($key)->value());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalid(): iterable
    {
        yield 'empty' => [''];
        yield 'space inside' => ['https://yadi.sk/d/abc def'];
        yield 'leading space' => [' https://yadi.sk/d/abc'];
        yield 'line feed' => ["abc\n"];
        yield 'invalid UTF-8' => ["abc\xFF"];
        yield 'other scheme' => ['ftp://yadi.sk/d/abc'];
        yield 'javascript with slashes' => ['javascript://yadi.sk/%0aalert(1)'];
        yield 'javascript' => ['javascript:alert(1)'];
        yield 'data URI' => ['data:text/html,<script>alert(1)</script>'];
        yield 'userinfo' => ['https://user:pass@yadi.sk/d/abc'];
        yield 'link without host' => ['https:///d/abc'];
        yield 'too long' => [str_repeat('a', 2049)];
    }

    #[DataProvider('invalid')]
    public function test_rejects_an_invalid_key(string $key): void
    {
        $this->expectException(InvalidValue::class);

        PublicKey::fromString($key);
    }

    public function test_dump_shows_only_the_host_of_a_link(): void
    {
        $printed = print_r(PublicKey::fromString('https://yadi.sk/d/2mDfjmYS3XkBqF'), true);

        self::assertStringContainsString('yadi.sk', $printed);
    }

    public function test_link_does_not_leak_through_dumps_and_encoders(): void
    {
        self::assertNoSecretLeak(PublicKey::fromString('https://yadi.sk/d/2mDfjmYS3XkBqF'), '2mDfjmYS3XkBqF');
    }

    public function test_raw_key_does_not_leak_through_dumps_and_encoders(): void
    {
        self::assertNoSecretLeak(PublicKey::fromString('IMnB9TiA37bOdlrA3KuSCF6ACK0aDGoq2/WNwmdp0Fk='), 'TiA37bOdlrA3KuSCF6');
    }

    public function test_error_message_and_trace_do_not_contain_the_key(): void
    {
        try {
            PublicKey::fromString('https://yadi.sk/d/secret key');
            self::fail('Expected InvalidValue');
        } catch (InvalidValue $e) {
            self::assertStringNotContainsString('secret', $e->getMessage());
            self::assertTraceHasNoSecret($e, 'secret');
        }
    }

    public function test_cannot_be_serialized(): void
    {
        $this->expectException(LogicException::class);

        serialize(PublicKey::fromString('https://yadi.sk/d/abc'));
    }

    public function test_cannot_be_forged_through_unserialize(): void
    {
        $class = PublicKey::class;
        $value = 'javascript:alert(1)';
        $forged = \sprintf('O:%d:"%s":1:{s:5:"value";s:%d:"%s";}', \strlen($class), $class, \strlen($value), $value);

        $this->expectException(Throwable::class);

        unserialize($forged);
    }
}
