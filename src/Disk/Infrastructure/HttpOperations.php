<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Disk\Infrastructure;

use Psr\Clock\ClockInterface;
use Voyanara\YandexDisk\Disk\Application\Operations;
use Voyanara\YandexDisk\Disk\Domain\OperationStatus;
use Voyanara\YandexDisk\Shared\Application\Exception\OperationFailed;
use Voyanara\YandexDisk\Shared\Application\Exception\OperationTimedOut;
use Voyanara\YandexDisk\Shared\Application\Exception\UnexpectedResponse;
use Voyanara\YandexDisk\Shared\Application\Sleeper;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\ApiAnswer;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\ApiClient;

/**
 * GET of the operation link (https://yandex.ru/dev/disk-api/doc/ru/reference/operations). The link is requested exactly
 * as the API gave it; ApiClient refuses anything outside cloud-api.yandex.net/v1/.
 *
 * @internal
 */
final readonly class HttpOperations implements Operations
{
    private const string OPERATION = 'GET /v1/disk/operations';
    private const float FIRST_PAUSE = 0.5;
    private const float LONGEST_PAUSE = 5.0;

    /**
     * @param float $timeout seconds to wait for one operation
     */
    public function __construct(
        private ApiClient $api,
        private Sleeper $sleeper,
        private ClockInterface $clock,
        private float $timeout = 600.0,
    ) {}

    public function status(string $href): OperationStatus
    {
        $data = $this->api->getJsonFrom($href, self::OPERATION);
        if (!\array_key_exists('status', $data)) {
            throw UnexpectedResponse::missingField(self::OPERATION, 'status');
        }

        $status = $data['status'];

        return (\is_string($status) ? OperationStatus::tryFrom($status) : null)
            ?? throw UnexpectedResponse::unknownValue(self::OPERATION, 'status', \is_string($status) ? $status : get_debug_type($status));
    }

    public function wait(string $href): void
    {
        $this->waitFor($href, self::OPERATION);
    }

    /**
     * Waits for the operation when the answer is 202 (the server runs the change in the background); any other
     * success needs nothing.
     *
     * @param string $operation "METHOD /path" of the request, for messages
     *
     * @throws UnexpectedResponse for 202 without a link
     * @throws OperationFailed|OperationTimedOut
     */
    public function settle(ApiAnswer $answer, string $operation): void
    {
        if ($answer->status !== 202) {
            return;
        }

        $href = $answer->data['href'] ?? null;
        if (!\is_string($href)) {
            throw UnexpectedResponse::missingField($operation, 'href');
        }

        $this->waitFor($href, $operation);
    }

    /**
     * @param string $operation "METHOD /path" of the request that started the operation, for messages
     */
    public function waitFor(string $href, string $operation): void
    {
        $start = $this->seconds();
        $pause = self::FIRST_PAUSE;

        while (true) {
            $left = $this->timeout - ($this->seconds() - $start);
            if ($left > 0) {
                $this->sleeper->sleep(min($pause, $left));
            }

            $status = $this->status($href);
            if ($status === OperationStatus::Success) {
                return;
            }

            if ($status === OperationStatus::Failed) {
                throw new OperationFailed($href, $operation);
            }

            $waited = $this->seconds() - $start;
            if ($waited >= $this->timeout) {
                throw new OperationTimedOut($href, $operation, $waited);
            }

            $pause = min($pause * 2, self::LONGEST_PAUSE);
        }
    }

    private function seconds(): float
    {
        return (float) $this->clock->now()->format('U.u');
    }
}
