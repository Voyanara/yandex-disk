<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Shared\Application\Exception;

/**
 * 409: the resource already exists, or the parent folder does not exist (see $error:
 * DiskResourceAlreadyExistsError, DiskPathPointsToExistentDirectoryError, DiskPathDoesntExistsError).
 */
final class Conflict extends ApiRequestFailed {}
