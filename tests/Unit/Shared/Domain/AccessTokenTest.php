<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Unit\Shared\Domain;

use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;
use Voyanara\YandexDisk\Shared\Domain\AccessToken;
use Voyanara\YandexDisk\Shared\Domain\InvalidValue;
use Voyanara\YandexDisk\Tests\Support\AssertsNoSecretLeak;

final class AccessTokenTest extends TestCase
{
    use AssertsNoSecretLeak;

    // Shape of a real OAuth token of Yandex ID (letters, digits, "_" and "-"); the value itself is made up.
    private const string TOKEN = 'y0_AgAAAAAAxxxxAAbcdefGhIjKlMnOpQrStUvWxYz0123';

    public function test_keeps_the_token_for_the_authorization_header(): void
    {
        self::assertSame(self::TOKEN, AccessToken::fromString(self::TOKEN)->reveal());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalid_tokens(): iterable
    {
        yield 'empty' => [''];
        yield 'space inside' => ['y0_abc def'];
        yield 'leading space' => [' y0_abc'];
        yield 'header injection' => ["y0_abc\r\nX-Evil: 1"];
        yield 'trailing line feed (token read from a file)' => ["y0_abc\n"];
        yield 'trailing CRLF' => ["y0_abc\r\n"];
        yield 'tab' => ["y0_abc\t"];
        yield 'non-ASCII' => ['y0_абв'];
        yield 'longer than 1024 characters' => [str_repeat('a', 1025)];
    }

    #[DataProvider('invalid_tokens')]
    public function test_rejects_a_malformed_token(string $token): void
    {
        $this->expectException(InvalidValue::class);

        AccessToken::fromString($token);
    }

    public function test_error_message_and_trace_do_not_contain_the_token(): void
    {
        try {
            AccessToken::fromString('y0_secret part');
            self::fail('Expected InvalidValue');
        } catch (InvalidValue $e) {
            self::assertStringNotContainsString('secret', $e->getMessage());
            self::assertTraceHasNoSecret($e, 'secret');
        }
    }

    public function test_does_not_leak_through_dumps_and_encoders(): void
    {
        self::assertNoSecretLeak(AccessToken::fromString(self::TOKEN), self::TOKEN);
    }

    public function test_dump_shows_only_the_last_characters_of_a_long_token(): void
    {
        $printed = print_r(AccessToken::fromString(self::TOKEN), true);

        self::assertStringContainsString('…0123', $printed);
        self::assertStringNotContainsString('y0_A', $printed);
    }

    public function test_short_token_is_masked_completely(): void
    {
        $printed = print_r(AccessToken::fromString('y0_short_token_1234'), true);

        self::assertStringNotContainsString('1234', $printed);
    }

    public function test_cannot_be_serialized(): void
    {
        $this->expectException(LogicException::class);

        serialize(AccessToken::fromString(self::TOKEN));
    }

    public function test_cannot_be_forged_through_unserialize(): void
    {
        $class = AccessToken::class;
        $value = "a\r\nX-Evil: 1";
        $forged = \sprintf('O:%d:"%s":1:{s:5:"token";s:%d:"%s";}', \strlen($class), $class, \strlen($value), $value);

        $this->expectException(Throwable::class);

        unserialize($forged);
    }
}
