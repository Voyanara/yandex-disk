<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Shared\Infrastructure\Http;

use JsonException;
use LogicException;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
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
    private const string USER_AGENT = 'voyanara-yandex-disk/0 (+https://github.com/Voyanara/yandex-disk)';

    public function __construct(
        private ClientInterface $http,
        private RequestFactoryInterface $requests,
        private ?AccessToken $token,
        private ErrorMapper $errors,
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

        return $this->decode($this->send('GET', $path, $query, $operation, changing: false), $operation);
    }

    /**
     * @param array<string, string|int|bool|null> $query
     *
     * @return string the body of a 2xx answer
     *
     * @throws ApiRequestFailed|TransportFailed|UnexpectedResponse
     */
    private function send(string $method, string $path, #[\SensitiveParameter] array $query, string $operation, bool $changing): string
    {
        if (preg_match('#\A/v1(?:/[A-Za-z0-9_-]+)*/?\z#', $path) !== 1) {
            throw new LogicException(\sprintf('"%s" is not a plain path of the REST API.', $path));
        }

        $request = $this->requests
            ->createRequest($method, self::BASE_URL . $path . $this->query($query))
            ->withHeader('Accept', 'application/json')
            ->withHeader('User-Agent', self::USER_AGENT);

        if ($this->token instanceof \Voyanara\YandexDisk\Shared\Domain\AccessToken) {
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

            return (string) $response->getBody();
        } catch (ApiRequestFailed|UnexpectedResponse $e) {
            throw $e;
        } catch (Throwable $e) {
            throw TransportFailed::duringApiCall($e, $operation, $changing);
        }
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
