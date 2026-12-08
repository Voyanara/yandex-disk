<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Shared\Application\Exception;

/**
 * Any other error status: 400, 403, 405, 406, 412, 415, 423 (a locked resource), 5xx and others.
 */
final class ApiError extends ApiRequestFailed {}
