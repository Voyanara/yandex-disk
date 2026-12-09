<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Shared\Infrastructure\Http;

use Closure;
use Psr\Clock\ClockInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use Throwable;
use Voyanara\YandexDisk\Shared\Application\Exception\ApiRequestFailed;
use Voyanara\YandexDisk\Shared\Application\Exception\Conflict;
use Voyanara\YandexDisk\Shared\Application\Exception\TransportFailed;
use Voyanara\YandexDisk\Shared\Application\Exception\UnexpectedResponse;
use Voyanara\YandexDisk\Shared\Application\RetryPolicy;
use Voyanara\YandexDisk\Shared\Application\Sleeper;
use Voyanara\YandexDisk\Shared\Domain\InvalidValue;
use Voyanara\YandexDisk\Shared\Domain\YandexHosts;

/**
 * File contents on Yandex upload, download and storage hosts: never with the token, never anywhere else.
 *
 * Every attempt asks the caller for a fresh link (an upload link lives 30 minutes; a used one may be spent).
 * Uploads are repeated on 429 and 5xx only with a body that can be rewound, and after a network failure only when
 * overwriting (otherwise a repetition of an upload that did get through would answer 409). 412, 413, 423, 507 are never
 * repeated. Downloads are repeated until the body is handed out, never after. Messages name the host, never the link:
 * it works as a credential.
 *
 * Redirects of downloads are followed here (at most 3), only to transfer hosts. That check holds only when the HTTP
 * client does not follow redirects itself: Guzzle's sendRequest() does not; for Symfony HttpClient set
 * "max_redirects" to 0 (it drops credentials on another host, but would not check the host).
 *
 * @internal
 */
final readonly class TransferClient
{
    private const int MAX_ATTEMPTS = 10;
    private const int MAX_REDIRECTS = 3;
    private const array REPEATED = [429, 500, 502, 503, 504];
    private const array REDIRECTS = [301, 302, 303, 307, 308];

    private RetryAfter $retryAfter;

    public function __construct(
        private ClientInterface $http,
        private RequestFactoryInterface $requests,
        private ErrorMapper $errors,
        private RetryPolicy $policy,
        private Sleeper $sleeper,
        ClockInterface $clock,
    ) {
        $this->retryAfter = new RetryAfter($clock);
    }

    /**
     * @param Closure(): string $link gives a fresh upload link for each attempt
     *
     * @return int the status of the uploader: 201 stored, 202 accepted but not yet in the Disk
     *
     * @throws ApiRequestFailed|TransportFailed|UnexpectedResponse
     */
    public function upload(#[\SensitiveParameter] Closure $link, StreamInterface $body, bool $overwrite): int
    {
        $seekable = $body->isSeekable();
        $body = $seekable ? $this->fromCurrentPosition($body) : $body;
        // A pipe or socket reports size 0 or a guess (fstat), not its length: send it chunked whatever it says.
        $size = $seekable ? $body->getSize() : null;
        $uncertain = null;

        for ($attempt = 1; ; ++$attempt) {
            $url = $this->link($link, $uncertain);
            $label = 'PUT ' . YandexHosts::transferHost($url);
            $request = $this->requests->createRequest('PUT', $url)
                ->withHeader('User-Agent', ApiClient::USER_AGENT)
                ->withBody($body);
            $request = $size === null
                ? $request->withHeader('Transfer-Encoding', 'chunked')
                : $request->withHeader('Content-Length', (string) $size);

            try {
                $response = $this->http->sendRequest($request);
            } catch (Throwable $e) {
                $delay = $overwrite && $seekable ? $this->pause($attempt, null) : null;
                if ($delay === null) {
                    throw TransportFailed::duringTransfer($e, (string) YandexHosts::transferHost($url), $label, true);
                }

                $body->rewind();
                $this->sleeper->sleep($delay);

                continue;
            }

            $status = $response->getStatusCode();
            if ($status >= 200 && $status < 300) {
                return $status;
            }

            $delay = $seekable && \in_array($status, self::REPEATED, true)
                ? $this->pause($attempt, $this->retryAfter->seconds($response))
                : null;
            $failure = $this->failure($response, $label, true);
            if ($delay === null) {
                throw $failure;
            }

            // After a 5xx the file may already be stored: a 409 on the next link means "maybe ours", not a conflict.
            $uncertain = $failure instanceof ApiRequestFailed && $failure->isOutcomeUnknown() ? $failure : $uncertain;
            $body->rewind();
            $this->sleeper->sleep($delay);
        }
    }

    /**
     * Asks for a fresh link. Without overwrite, a 409 after an attempt that may have stored the file is reported as
     * that attempt's failure (outcome unknown), not as somebody else's file.
     *
     * @param Closure(): string $link
     *
     * @throws ApiRequestFailed|TransportFailed|UnexpectedResponse
     */
    private function link(#[\SensitiveParameter] Closure $link, ?ApiRequestFailed $uncertain): string
    {
        try {
            return $this->checked($link(), 'PUT');
        } catch (Conflict $e) {
            throw $uncertain ?? $e;
        }
    }

    /**
     * A seekable body is sent from where the caller left it, also when the client rewinds it.
     *
     * @throws InvalidValue when the stream is positioned past its end
     */
    private function fromCurrentPosition(StreamInterface $body): StreamInterface
    {
        $start = $body->tell();
        $size = $body->getSize();
        if ($size !== null && $start > $size) {
            throw new InvalidValue('Invalid upload contents: the stream is positioned past its end.');
        }

        return $start === 0 ? $body : new OffsetStream($body, $start);
    }

    /**
     * @param Closure(): string $link gives a fresh download link for each attempt
     *
     * @return StreamInterface the body as the HTTP client gives it; reading it may still fail
     *
     * @throws ApiRequestFailed|TransportFailed|UnexpectedResponse
     */
    public function download(#[\SensitiveParameter] Closure $link): StreamInterface
    {
        for ($attempt = 1; ; ++$attempt) {
            // Asked outside the try: the API request has its own retries, they must not multiply with these.
            $url = $this->checked($link(), 'GET');

            try {
                $response = $this->follow($url);
            } catch (TransportFailed $e) {
                $delay = $this->pause($attempt, null);
                if ($delay === null) {
                    throw $e;
                }

                $this->sleeper->sleep($delay);

                continue;
            }

            [$response, $label] = $response;
            $status = $response->getStatusCode();
            if ($status >= 200 && $status < 300) {
                return $response->getBody();
            }

            $delay = \in_array($status, self::REPEATED, true) ? $this->pause($attempt, $this->retryAfter->seconds($response)) : null;
            if ($delay === null) {
                throw $this->failure($response, $label, false);
            }

            $this->sleeper->sleep($delay);
        }
    }

    /**
     * GET with redirects to transfer hosts.
     *
     * @return array{ResponseInterface, string} the last answer and "GET <host>" of it
     *
     * @throws TransportFailed|UnexpectedResponse
     */
    private function follow(#[\SensitiveParameter] string $url): array
    {
        for ($redirect = 0; ; ++$redirect) {
            $host = (string) YandexHosts::transferHost($url);
            $label = 'GET ' . $host;
            $request = $this->requests->createRequest('GET', $url)->withHeader('User-Agent', ApiClient::USER_AGENT);

            try {
                $response = $this->http->sendRequest($request);
            } catch (Throwable $e) {
                // Anything the client throws carries the request with the signed link: it is never passed on.
                throw TransportFailed::duringTransfer($e, $host, $label, false);
            }

            if (!\in_array($response->getStatusCode(), self::REDIRECTS, true)) {
                return [$response, $label];
            }

            if ($redirect >= self::MAX_REDIRECTS) {
                throw UnexpectedResponse::unexpectedStatus($label . ' (too many redirects)', $response->getStatusCode());
            }

            $url = $this->checked($this->resolve($url, $response->getHeaderLine('Location')), 'GET');
        }
    }

    /**
     * @throws UnexpectedResponse
     */
    private function checked(#[\SensitiveParameter] string $url, string $method): string
    {
        return YandexHosts::isTransferUrl($url) ? $url : throw UnexpectedResponse::foreignTransferLink($method . ' (transfer link)');
    }

    /**
     * Resolves a Location against the link it came from (RFC 3986 §5.2; RFC 9110 allows relative references).
     * A fragment-only reference resolves to "" and is refused by the host check.
     */
    private function resolve(#[\SensitiveParameter] string $base, #[\SensitiveParameter] string $location): string
    {
        if ($location === '' || str_starts_with($location, '#') || preg_match('#\A[a-z][a-z0-9+.-]*:#i', $location) === 1) {
            return str_starts_with($location, '#') ? '' : $location;
        }

        if (str_starts_with($location, '//')) {
            return 'https:' . $location;
        }

        $origin = 'https://' . YandexHosts::transferHost($base);
        $basePath = (string) parse_url($base, \PHP_URL_PATH);
        if (str_starts_with($location, '?')) {
            return $origin . $basePath . $location;
        }

        $cut = strpos($location, '?');
        $path = $cut === false ? $location : substr($location, 0, $cut);
        $query = $cut === false ? null : substr($location, $cut + 1);
        if (!str_starts_with($path, '/')) {
            $path = substr($basePath, 0, (int) strrpos($basePath, '/') + 1) . $path;
        }

        return $origin . $this->withoutDotSegments($path) . ($query === null ? '' : '?' . $query);
    }

    /**
     * remove_dot_segments of RFC 3986 §5.2.4 for an absolute path.
     */
    private function withoutDotSegments(string $path): string
    {
        $output = [];
        $segments = explode('/', substr($path, 1));
        foreach ($segments as $segment) {
            if ($segment === '..') {
                array_pop($output);
            } elseif ($segment !== '.') {
                $output[] = $segment;
            }
        }

        $last = end($segments);
        $resolved = '/' . implode('/', $output) . ($last === '.' || $last === '..' ? '/' : '');

        return $output === [] ? '/' : $resolved;
    }

    /**
     * The transfer link from an answer of the API (object Link), checked against the transfer hosts.
     *
     * @param array<array-key, mixed> $data
     *
     * @throws UnexpectedResponse for an answer without a link or with a link elsewhere
     */
    public static function href(#[\SensitiveParameter] array $data, string $operation): string
    {
        $href = $data['href'] ?? null;
        if (!\is_string($href)) {
            throw UnexpectedResponse::missingField($operation, 'href');
        }

        return YandexHosts::isTransferUrl($href) ? $href : throw UnexpectedResponse::foreignTransferLink($operation);
    }

    private function failure(ResponseInterface $response, string $label, bool $changing): ApiRequestFailed|UnexpectedResponse
    {
        $status = $response->getStatusCode();

        return $status >= 400
            ? $this->errors->toException($response, $label, $changing, fromTransferHost: true)
            : UnexpectedResponse::unexpectedStatus($label, $status);
    }

    /**
     * The pause before repetition $retry, or null to stop.
     */
    private function pause(int $retry, ?int $retryAfter): ?float
    {
        if ($retry >= self::MAX_ATTEMPTS) {
            return null;
        }

        $delay = $this->policy->delay($retry, $retryAfter);

        return $delay === null || !is_finite($delay) ? null : max(0.0, $delay);
    }
}
