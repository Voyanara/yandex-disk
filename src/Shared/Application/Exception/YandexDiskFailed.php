<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Shared\Application\Exception;

use RuntimeException;

/**
 * Base of every failure of the SDK while talking to Yandex Disk: catch it to handle them all.
 *
 * Errors in the caller's input (an invalid path, token or link) are {@see \Voyanara\YandexDisk\Shared\Domain\InvalidValue}.
 */
abstract class YandexDiskFailed extends RuntimeException {}
