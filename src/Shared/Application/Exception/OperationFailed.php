<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Shared\Application\Exception;

/**
 * An asynchronous operation (copying, moving or deleting a folder, cleaning the Trash) ended with status "failed".
 * The SDK does not repeat it: the documentation leaves that decision to the caller.
 */
final class OperationFailed extends YandexDiskFailed
{
    /**
     * @param string $operationHref the status link of the operation
     * @param string $operation     "METHOD /path" of the request that started it
     */
    public function __construct(
        public readonly string $operationHref,
        string $operation,
    ) {
        parent::__construct(\sprintf('Yandex Disk operation started by %s failed.', MessageText::clean($operation, 100)));
    }
}
