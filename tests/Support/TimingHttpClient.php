<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Support;

use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Logs every HTTP request of the network tests to STDERR with its duration and the pause before it, to see where a
 * slow run spends its time. Only the method, the API path (or the bare host of a transfer link), the "path" query
 * parameter and the status are written: never headers, other query parameters or transfer link paths.
 */
final class TimingHttpClient implements ClientInterface
{
    private ?float $lastEnd = null;

    /**
     * @param resource|null $output STDERR by default
     */
    public function __construct(
        private readonly ClientInterface $client,
        private $output = null,
    ) {}

    public function sendRequest(#[\SensitiveParameter] RequestInterface $request): ResponseInterface
    {
        $start = microtime(true);
        $pause = $this->lastEnd === null ? 0.0 : $start - $this->lastEnd;
        $status = 'failed';

        try {
            $response = $this->client->sendRequest($request);
            $status = (string) $response->getStatusCode();

            return $response;
        } catch (\Throwable $e) {
            $status = 'failed: ' . new \ReflectionClass($e)->getShortName();

            throw $e;
        } finally {
            $this->lastEnd = microtime(true);
            fwrite($this->output ?? \STDERR, \sprintf(
                "  HTTP %+6.2fs wait %6.2fs  %-6s %s %s\n",
                $this->lastEnd - $start,
                $pause,
                $request->getMethod(),
                self::target($request),
                $status,
            ));
        }
    }

    public static function target(RequestInterface $request): string
    {
        $uri = $request->getUri();
        if ($uri->getHost() !== 'cloud-api.yandex.net') {
            return $uri->getHost();
        }

        parse_str($uri->getQuery(), $query);
        $path = $query['path'] ?? null;

        return $uri->getPath() . (\is_string($path) ? ' path=' . $path : '');
    }
}
