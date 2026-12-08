<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Shared\Application\Exception;

/**
 * A failure after which a changing request (copy, move, delete, upload…) may still have been applied:
 * a 5xx answer or a broken connection after the request was sent. Check the state before repeating the request.
 */
interface OutcomeMayBeUnknown
{
    public function isOutcomeUnknown(): bool;
}
