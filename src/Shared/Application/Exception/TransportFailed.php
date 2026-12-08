<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Shared\Application\Exception;

use Throwable;

/**
 * No HTTP answer at all: connection refused, DNS, TLS or a timeout of the HTTP client.
 *
 * The cause of the HTTP client is never kept as "previous": PSR-18 exceptions carry the original request with the
 * Authorization header, and messages of HTTP clients contain full links. Only the cause class and a cleaned message
 * (without URL queries) end up here.
 */
final class TransportFailed extends YandexDiskFailed implements OutcomeMayBeUnknown
{
    private function __construct(
        string $message,
        private readonly bool $outcomeUnknown,
    ) {
        parent::__construct(
            $message . ($outcomeUnknown ? ' The request may have been applied: check the state before repeating it.' : ''),
        );
    }

    /**
     * A request to the REST API failed.
     */
    public static function duringApiCall(#[\SensitiveParameter] Throwable $cause, string $operation, bool $outcomeUnknown): self
    {
        return new self(
            \sprintf(
                'Network error during %s (%s): %s.',
                MessageText::clean($operation, 100),
                get_debug_type($cause),
                rtrim(MessageText::clean(MessageText::withoutQueries($cause->getMessage()), 200), '.'),
            ),
            $outcomeUnknown,
        );
    }

    /**
     * An upload or download failed. The message of the cause is dropped too: the link works as a credential.
     */
    public static function duringTransfer(#[\SensitiveParameter] Throwable $cause, string $host, string $operation, bool $outcomeUnknown): self
    {
        return new self(
            \sprintf(
                'Network error talking to %s during %s (%s).',
                MessageText::clean($host, 100),
                MessageText::clean($operation, 100),
                get_debug_type($cause),
            ),
            $outcomeUnknown,
        );
    }

    public function isOutcomeUnknown(): bool
    {
        return $this->outcomeUnknown;
    }
}
