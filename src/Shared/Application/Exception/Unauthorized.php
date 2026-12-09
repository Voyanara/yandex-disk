<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Shared\Application\Exception;

/**
 * 401: the token is missing, expired or revoked. Yandex ID revokes all tokens when the password is changed or the user
 * signs out everywhere (https://yandex.ru/dev/id/doc/ru/tokens/token-invalidate), so a scheduled job may start failing
 * with this one day.
 */
final class Unauthorized extends ApiRequestFailed
{
    protected function hint(): string
    {
        return ' The OAuth token is missing, expired or revoked (for example after a password change): get a new token.';
    }
}
