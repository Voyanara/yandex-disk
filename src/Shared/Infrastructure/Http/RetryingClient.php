<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Shared\Infrastructure\Http;

use Psr\Clock\ClockInterface;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Voyanara\YandexDisk\Shared\Application\RetryPolicy;
use Voyanara\YandexDisk\Shared\Application\Sleeper;

/**
 * A PSR-18 decorator that repeats requests to the REST API (only to it: uploads are repeated by the transfer code,
 * which knows how to get a fresh link).
 *
 * Which answers are repeated depends on the operation, not on the policy:
 * - GET and HEAD: 429, 500, 502, 503, 504 and any failure of the HTTP client (Guzzle reports a reset connection or
 *   a broken HTTP/2 stream as RequestException, not as NetworkException);
 * - every other method: only 429, because after a 5xx or a dropped connection the change may already be applied
 *   (a repeated DELETE answers 404, a repeated copy copies twice).
 * The policy picks the pauses; whatever it says, there are at most 10 attempts and a non-finite pause stops them.
 * A body is sent again from the position it had at the first attempt; a body that cannot be rewound is never sent
 * twice. The last answer or client failure goes back to the caller.
 *
 * @internal
 */
final readonly class RetryingClient implements ClientInterface
{
    private const array SAFE_METHODS = ['GET', 'HEAD'];
    private const array SERVER_FAILURES = [500, 502, 503, 504];
    private const int MAX_ATTEMPTS = 10;

    private RetryAfter $retryAfter;

    public function __construct(
        private ClientInterface $client,
        private RetryPolicy $policy,
        private Sleeper $sleeper,
        ClockInterface $clock,
    ) {
        $this->retryAfter = new RetryAfter($clock);
    }

    public function sendRequest(#[\SensitiveParameter] RequestInterface $request): ResponseInterface
    {
        $safe = \in_array(strtoupper($request->getMethod()), self::SAFE_METHODS, true);
        $body = $request->getBody();
        $start = $body->isSeekable() ? $body->tell() : null;

        for ($retry = 1; ; ++$retry) {
            try {
                $response = $this->client->sendRequest($request);
            } catch (ClientExceptionInterface $e) {
                $delay = $safe ? $this->pause($retry, null) : null;
                if ($delay === null || !$this->rewind($request, $start)) {
                    throw $e;
                }

                $this->sleeper->sleep($delay);

                continue;
            }

            $status = $response->getStatusCode();
            $retryable = $status === 429 || ($safe && \in_array($status, self::SERVER_FAILURES, true));
            $delay = $retryable ? $this->pause($retry, $this->retryAfter->seconds($response)) : null;
            if ($delay === null || !$this->rewind($request, $start)) {
                return $response;
            }

            $this->sleeper->sleep($delay);
        }
    }

    /**
     * The pause before repetition $retry, or null to stop: the hard limit of attempts, a non-finite pause.
     */
    private function pause(int $retry, ?int $retryAfter): ?float
    {
        if ($retry >= self::MAX_ATTEMPTS) {
            return null;
        }

        $delay = $this->policy->delay($retry, $retryAfter);

        return $delay === null || !is_finite($delay) ? null : max(0.0, $delay);
    }

    /**
     * Prepares the body for sending again; false when it cannot be sent again.
     */
    private function rewind(#[\SensitiveParameter] RequestInterface $request, ?int $start): bool
    {
        $body = $request->getBody();
        if ($start !== null) {
            $body->seek($start);

            return true;
        }

        return $body->getSize() === 0;
    }
}
