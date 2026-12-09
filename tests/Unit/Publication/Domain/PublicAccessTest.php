<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Unit\Publication\Domain;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Voyanara\YandexDisk\Publication\Domain\AvailablePublicSettings;
use Voyanara\YandexDisk\Publication\Domain\PublicAccess;
use Voyanara\YandexDisk\Publication\Domain\PublicRight;
use Voyanara\YandexDisk\Publication\Domain\PublicSettings;
use Voyanara\YandexDisk\Shared\Domain\InvalidValue;

/**
 * Rules of https://yandex.ru/dev/disk-api/doc/ru/reference/public-settings-change: everyone and employees get any
 * right; users, groups and departments only read or write; one right per subject.
 */
final class PublicAccessTest extends TestCase
{
    public function test_builds_the_objects_of_the_api(): void
    {
        self::assertSame(['type' => 'macro', 'macros' => ['all'], 'rights' => ['read']], PublicAccess::everyone(PublicRight::Read)->toApi());
        self::assertSame(
            ['type' => 'macro', 'macros' => ['employees'], 'org_id' => 8012499, 'rights' => ['read_with_password']],
            PublicAccess::employees(8012499, PublicRight::ReadWithPassword)->toApi(),
        );
        self::assertSame(['type' => 'user', 'id' => 1130000066112030, 'rights' => ['write']], PublicAccess::user('1130000066112030', PublicRight::Write)->toApi());
        self::assertSame(['type' => 'group', 'id' => 32, 'rights' => ['read']], PublicAccess::group(32, PublicRight::Read)->toApi());
        self::assertSame(['type' => 'department', 'id' => 0, 'rights' => ['read']], PublicAccess::department(0, PublicRight::Read)->toApi());
    }

    public function test_sends_an_id_beyond_php_int_max_as_written(): void
    {
        self::assertSame('99999999999999999999', PublicAccess::user('99999999999999999999', PublicRight::Read)->toApi()['id']);
    }

    public function test_keeps_what_the_api_reported(): void
    {
        $access = PublicAccess::fromApi('outer_user', PublicRight::Unknown, '7', null, 5);

        self::assertSame(['outer_user', PublicRight::Unknown, '7', null, 5], [$access->type, $access->right, $access->id, $access->macro, $access->orgId]);
        // org_id goes only with the "employees" macro.
        self::assertSame(['type' => 'outer_user', 'id' => 7, 'rights' => ['unknown']], $access->toApi());
    }

    /**
     * @return iterable<string, array{\Closure(): PublicAccess}>
     */
    public static function invalid(): iterable
    {
        yield 'unknown right for everyone' => [static fn(): PublicAccess => PublicAccess::everyone(PublicRight::Unknown)];
        yield 'password right for a user' => [static fn(): PublicAccess => PublicAccess::user(1, PublicRight::ReadWithPassword)];
        yield 'no download right for a group' => [static fn(): PublicAccess => PublicAccess::group(1, PublicRight::ReadWithoutDownload)];
        yield 'negative id' => [static fn(): PublicAccess => PublicAccess::department(-1, PublicRight::Read)];
        yield 'id with letters' => [static fn(): PublicAccess => PublicAccess::user('12a', PublicRight::Read)];
        yield 'id with a leading zero' => [static fn(): PublicAccess => PublicAccess::user('012', PublicRight::Read)];
        yield 'organisation 0' => [static fn(): PublicAccess => PublicAccess::employees(0, PublicRight::Read)];
    }

    /**
     * @param \Closure(): PublicAccess $build
     */
    #[DataProvider('invalid')]
    public function test_refuses(\Closure $build): void
    {
        $this->expectException(InvalidValue::class);

        $build();
    }

    public function test_tells_rights_that_need_a_password(): void
    {
        self::assertTrue(PublicRight::ReadWithPassword->needsPassword());
        self::assertTrue(PublicRight::ReadWithPasswordWithoutDownload->needsPassword());
        self::assertFalse(PublicRight::Read->needsPassword());
        self::assertSame(PublicRight::Unknown, PublicRight::fromApi('comment'));
    }

    public function test_settings_hold_what_they_are_given(): void
    {
        $settings = new PublicSettings(3600, [PublicAccess::everyone(PublicRight::Read)], false);
        $available = new AvailablePublicSettings([PublicRight::Read]);

        self::assertSame(3600, $settings->availableUntil);
        self::assertCount(1, $settings->accesses);
        self::assertTrue($available->allows(PublicRight::Read));
        self::assertFalse($available->allows(PublicRight::Write));
        self::assertSame([], $available->extra);
    }
}
