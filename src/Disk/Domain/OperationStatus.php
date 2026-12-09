<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Disk\Domain;

/**
 * Status of an asynchronous operation (GET /v1/disk/operations/…).
 */
enum OperationStatus: string
{
    case Success = 'success';
    case Failed = 'failed';
    case InProgress = 'in-progress';

    public function isFinished(): bool
    {
        return $this !== self::InProgress;
    }
}
