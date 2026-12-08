<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Shared\Application\Exception;

/**
 * The SDK stopped waiting for an asynchronous operation. The operation itself may still succeed, so this is not an
 * {@see OperationFailed}: keep waiting with the status link.
 */
final class OperationTimedOut extends YandexDiskFailed
{
    /**
     * @param string $operationHref the status link of the operation, to wait for it again
     * @param string $operation     "METHOD /path" of the request that started it
     * @param float  $waitedSeconds how long the SDK waited
     */
    public function __construct(
        public readonly string $operationHref,
        string $operation,
        public readonly float $waitedSeconds,
    ) {
        parent::__construct(\sprintf(
            'Yandex Disk operation started by %s is still running after %.0f s; it may still succeed, wait for it again.',
            MessageText::clean($operation, 100),
            $waitedSeconds,
        ));
    }
}
