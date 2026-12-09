<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Laravel;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Voyanara\YandexDisk\Laravel\Settings;
use Voyanara\YandexDisk\Shared\Application\ExponentialBackoff;
use Voyanara\YandexDisk\Shared\Application\NoRetry;

/**
 * Values from .env arrive as strings; a published config may hold real types or nulls.
 */
final class SettingsTest extends PackageTestCase
{
    public function test_absent_options_fall_back_to_the_defaults(): void
    {
        $this->config()->set('yandex-disk', []);
        $settings = new Settings($this->config());

        self::assertNull($settings->token());
        self::assertSame('app:/', $settings->root());
        self::assertFalse($settings->trash());
        self::assertInstanceOf(ExponentialBackoff::class, $settings->retry());
        self::assertSame(600.0, $settings->operationTimeout());
    }

    public function test_options_of_a_disk_win_over_the_package(): void
    {
        $this->config()->set('yandex-disk.root', 'disk:/');
        $this->config()->set('yandex-disk.trash', false);
        $settings = new Settings($this->config());

        self::assertSame('app:/media', $settings->root('app:/media'));
        self::assertTrue($settings->trash(1));
        self::assertSame('disk:/', $settings->root());
    }

    /**
     * @return iterable<string, array{mixed, bool}>
     */
    public static function flags(): iterable
    {
        yield 'bool' => [true, true];
        yield 'text true' => ['true', true];
        yield 'text off' => ['off', false];
        yield 'one' => [1, true];
        yield 'zero as text' => ['0', false];
        yield 'empty .env value' => ['', false];
    }

    #[DataProvider('flags')]
    public function test_reads_flags_written_in_any_common_way(mixed $value, bool $expected): void
    {
        $this->config()->set('yandex-disk.trash', $value);

        self::assertSame($expected, new Settings($this->config())->trash());
    }

    public function test_one_attempt_disables_repetitions(): void
    {
        $this->config()->set('yandex-disk.retry.attempts', '1');

        self::assertInstanceOf(NoRetry::class, new Settings($this->config())->retry());
    }

    /**
     * @return iterable<string, array{string, mixed, string}>
     */
    public static function malformed(): iterable
    {
        yield 'root as a number' => ['root', 5, 'yandex-disk.root'];
        yield 'root without a scheme' => ['root', 'backups', 'yandex-disk.root'];
        yield 'scheme without a slash' => ['root', 'app:', 'yandex-disk.root'];
        yield 'trash as a list' => ['trash', ['yes'], 'yandex-disk.trash'];
        yield 'trash as a float' => ['trash', 1.0, 'yandex-disk.trash'];
        yield 'max delay as a list' => ['retry.max_delay', [30], 'yandex-disk.retry.max_delay'];
        yield 'base delay above the ceiling' => ['retry', ['attempts' => 3, 'base_delay' => 60], 'yandex-disk.retry'];
    }

    #[DataProvider('malformed')]
    public function test_a_malformed_option_is_named_without_its_value(string $key, mixed $value, string $option): void
    {
        $this->config()->set('yandex-disk.' . $key, $value);
        $settings = new Settings($this->config());

        try {
            $settings->root();
            $settings->trash();
            $settings->retry();
            self::fail('A malformed option was accepted.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString($option, $e->getMessage());
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function roots(): iterable
    {
        yield 'application folder' => ['app:/'];
        yield 'folder in it' => ['app:/media'];
        yield 'whole Disk' => ['disk:/'];
        yield 'slash means the whole Disk' => ['/Backups'];
        yield 'scheme in capitals' => ['APP:/media'];
    }

    #[DataProvider('roots')]
    public function test_accepts_roots_with_a_scheme_or_a_leading_slash(string $root): void
    {
        $this->config()->set('yandex-disk.root', $root);

        self::assertSame($root, new Settings($this->config())->root());
    }

    public function test_a_root_of_a_disk_without_a_scheme_is_named(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('root of the disk');

        new Settings($this->config())->root('backups');
    }

    public function test_a_malformed_root_of_a_disk_is_named(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('root of the disk');

        new Settings($this->config())->root(['app:/']);
    }
}
