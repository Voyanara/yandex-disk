<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Shared\Application\Exception;

/**
 * 507: not enough free space on the Disk. Files in the Trash also take space.
 */
final class InsufficientStorage extends ApiRequestFailed {}
