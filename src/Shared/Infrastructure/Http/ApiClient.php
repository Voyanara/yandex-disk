<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Shared\Infrastructure\Http;

use Http\Discovery\Psr17FactoryDiscovery;
use JsonException;
use LogicException;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Throwable;
use Voyanara\YandexDisk\Shared\Application\Exception\ApiRequestFailed;
use Voyanara\YandexDisk\Shared\Application\Exception\TransportFailed;
use Voyanara\YandexDisk\Shared\Application\Exception\UnexpectedResponse;
use Voyanara\YandexDisk\Shared\Domain\AccessToken;
use Voyanara\YandexDisk\Shared\Domain\YandexHosts;

/**
 * Requests to the REST API at https://cloud-api.yandex.net: the only place that adds the OAuth token.
 *
 * Paths are fixed strings of the SDK; user data goes only into the query, encoded per RFC 3986, so a name like
 * "a&permanently=true" stays one value. Query values (paths, public keys) are kept out of exception traces.
 * Every failure becomes an exception of Shared\Application\Exception: whatever the HTTP client or a lazily read body
 * throws is turned into TransportFailed, which never keeps the original exception (it carries the request with the
 * token).
 *
 * @internal
 */
final readonly class ApiClient
{
    private const string BASE_URL = 'https://' . YandexHosts::API_HOST;
    public const string USER_AGENT = 'voyanara-yandex-disk/1 (+https://github.com/Voyanara/yandex-disk)';
    /** The methods the SDK uses; only PATCH carries a body (JSON, see sendJson()). */
    private const array METHODS = ['GET', 'PUT', 'POST', 'DELETE'];
    private const array JSON_METHODS = ['PATCH'];

    public function __construct(
        private ClientInterface $http,
        private RequestFactoryInterface $requests,
        private ?AccessToken $token,
        private ErrorMapper $errors,
        private ?StreamFactoryInterface $streams = null,
    ) {}

    /**
     * @param string                              $path  "/v1/…", a fixed path of the SDK
     * @param array<string, string|int|bool|null> $query null values are left out
     *
     * @return array<array-key, mixed> the decoded JSON object; numbers beyond PHP_INT_MAX stay strings
     *
     * @throws ApiRequestFailed|TransportFailed|UnexpectedResponse
     */
    public function getJson(string $path, #[\SensitiveParameter] array $query = []): array
    {
        $operation = 'GET ' . $path;

        return $this->send('GET', $path, $query)->data ?? throw UnexpectedResponse::invalidJson($operation);
    }

    /**
     * GET of a link the API returned (the status of an operation), exactly as given. The token goes with it only
     * when the link passes {@see YandexHosts::isApiUrl()}; anything else is refused without a request.
     *
     * @param string $operation "METHOD /path" for messages
     *
     * @return array<array-key, mixed>
     *
     * @throws ApiRequestFailed|TransportFailed|UnexpectedResponse
     */
    public function getJsonFrom(#[\SensitiveParameter] string $url, string $operation): array
    {
        if (!YandexHosts::isApiUrl($url)) {
            throw UnexpectedResponse::foreignLink($operation);
        }

        return $this->exchange('GET', $url, $operation)->data ?? throw UnexpectedResponse::invalidJson($operation);
    }

    /**
     * Any request to the API. The body of 204 is ignored; an empty body gives null data.
     *
     * After a 5xx or a failure of the HTTP client a changing request (anything but GET) is reported as
     * possibly applied: PSR-18 says RequestExceptionInterface means "not sent", but Guzzle throws it for a reset
     * connection too, so the SDK never relies on it.
     *
     * @param array<string, string|int|bool|null> $query null values are left out
     *
     * @throws ApiRequestFailed|TransportFailed|UnexpectedResponse
     */
    public function send(string $method, string $path, #[\SensitiveParameter] array $query = []): ApiAnswer
    {
        if (!\in_array($method, self::METHODS, true)) {
            throw new LogicException(\sprintf('"%s" is not a method of the REST API.', $method));
        }

        $this->checkPath($path);

        return $this->exchange($method, self::BASE_URL . $path . $this->query($query), $method . ' ' . $path);
    }

    private function checkPath(string $path): void
    {
        if (preg_match('#\A/v1(?:/[A-Za-z0-9_-]+)*/?\z#', $path) !== 1) {
            throw new LogicException(\sprintf('"%s" is not a plain path of the REST API.', $path));
        }
    }

    private function streams(): StreamFactoryInterface
    {
        return $this->streams ?? ($this->requests instanceof StreamFactoryInterface ? $this->requests : Psr17FactoryDiscovery::findStreamFactory());
    }

    /**
     * A request with a JSON body (PATCH of custom_properties and of public settings). Like send(), a failure after
     * sending is reported as possibly applied.
     *
     * @param array<string, string|int|bool|null> $query null values are left out
     * @param array<array-key, mixed>|\stdClass   $body     encoded as is; a \stdClass (or (object) []) stays "{}"
     * @param bool                                $readBody false for an answer the API does not document: any 2xx
     *                                                      body is then ignored, the change is applied
     *
     * @throws ApiRequestFailed|TransportFailed|UnexpectedResponse
     */
    public function sendJson(string $method, string $path, #[\SensitiveParameter] array $query, #[\SensitiveParameter] array|\stdClass $body, bool $readBody = true): ApiAnswer
    {
        if (!\in_array($method, self::JSON_METHODS, true)) {
            throw new LogicException(\sprintf('"%s" with a JSON body is not a method of the REST API.', $method));
        }

        $this->checkPath($path);

        try {
            $json = json_encode($body, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_PRESERVE_ZERO_FRACTION);
        } catch (JsonException) {
            // Not kept as previous: the trace of json_encode() holds the body, and a body may hold a password.
            throw new LogicException('The request body cannot be encoded as JSON (text that is not UTF-8?).');
        }

        return $this->exchange($method, self::BASE_URL . $path . $this->query($query), $method . ' ' . $path, $json, $readBody);
    }

    /**
     * @throws ApiRequestFailed|TransportFailed|UnexpectedResponse
     */
    private function exchange(string $method, #[\SensitiveParameter] string $url, string $operation, #[\SensitiveParameter] ?string $json = null, bool $readBody = true): ApiAnswer
    {
        $changing = $method !== 'GET';
        $request = $this->requests
            ->createRequest($method, $url)
            ->withHeader('Accept', 'application/json')
            ->withHeader('User-Agent', self::USER_AGENT);

        if ($json !== null) {
            $request = $request
                ->withHeader('Content-Type', 'application/json')
                ->withBody($this->streams()->createStream($json));
        }

        if ($this->token instanceof AccessToken) {
            $request = $request->withHeader('Authorization', 'OAuth ' . $this->token->reveal());
        }

        try {
            $response = $this->http->sendRequest($request);
            $status = $response->getStatusCode();
            if ($status >= 400) {
                throw $this->errors->toException($response, $operation, $changing);
            }

            if ($status < 200 || $status >= 300) {
                throw UnexpectedResponse::unexpectedStatus($operation, $status);
            }

            $body = $status === 204 || !$readBody ? '' : (string) $response->getBody();
        } catch (ApiRequestFailed|UnexpectedResponse $e) {
            throw $e;
        } catch (Throwable $e) {
            throw TransportFailed::duringApiCall($e, $operation, $changing);
        }

        return new ApiAnswer($status, $body === '' ? null : $this->decode($body, $operation));
    }

    /**
     * @param array<string, string|int|bool|null> $query
     */
    private function query(#[\SensitiveParameter] array $query): string
    {
        $values = array_map(
            static fn(string|int|bool $value): string|int => \is_bool($value) ? ($value ? 'true' : 'false') : $value,
            array_filter($query, static fn(string|int|bool|null $value): bool => $value !== null),
        );

        return $values === [] ? '' : '?' . http_build_query($values, '', '&', \PHP_QUERY_RFC3986);
    }

    /**
     * @return array<array-key, mixed>
     *
     * @throws UnexpectedResponse
     */
    private function decode(string $body, string $operation): array
    {
        try {
            $decoded = json_decode($body, true, 512, \JSON_THROW_ON_ERROR | \JSON_BIGINT_AS_STRING);
        } catch (JsonException) {
            throw UnexpectedResponse::invalidJson($operation);
        }

        if (!\is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            throw UnexpectedResponse::invalidJson($operation);
        }

        return $decoded;
    }
}
