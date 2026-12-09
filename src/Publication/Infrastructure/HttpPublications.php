<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Publication\Infrastructure;

use Generator;
use Voyanara\YandexDisk\Disk\Domain\Path;
use Voyanara\YandexDisk\Disk\Domain\ResourceType;
use Voyanara\YandexDisk\Publication\Application\Publications;
use Voyanara\YandexDisk\Publication\Domain\AvailablePublicSettings;
use Voyanara\YandexDisk\Publication\Domain\PublicAccess;
use Voyanara\YandexDisk\Publication\Domain\PublicKey;
use Voyanara\YandexDisk\Publication\Domain\PublicRight;
use Voyanara\YandexDisk\Publication\Domain\PublicSettings;
use Voyanara\YandexDisk\Publication\Domain\PublishedResource;
use Voyanara\YandexDisk\Shared\Application\Exception\UnexpectedResponse;
use Voyanara\YandexDisk\Shared\Domain\InvalidValue;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\ApiClient;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\JsonFields;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\Pages;

/**
 * publish, unpublish, the list of published resources and access settings
 * (https://yandex.ru/dev/disk-api/doc/ru/reference/publish and the public-settings pages).
 * Publishing without a body works (a test run against the live API, 08.12.2026) and answers only a Link: the key and
 * the link are read with a second request.
 *
 * @internal
 */
final readonly class HttpPublications implements Publications
{
    private const string RESOURCES = '/v1/disk/resources';
    private const string LIST = '/v1/disk/resources/public';
    private const string SETTINGS = '/v1/disk/public/resources/public-settings';
    private const string AVAILABLE = self::SETTINGS . '/available-settings';
    /** Subjects the PATCH of public-settings takes (spec: public-settings-change). */
    private const array ACCESS_TYPES = ['macro', 'user', 'group', 'department'];
    private const array FIELDS = ['path', 'type', 'name', 'public_key', 'public_url', 'modified', 'size'];

    public function __construct(private ApiClient $api) {}

    public function publish(string|Path $path): PublishedResource
    {
        $path = $this->path($path);
        $this->api->send('PUT', self::RESOURCES . '/publish', ['path' => $path->value]);

        $data = $this->api->getJson(self::RESOURCES, ['path' => $path->value, 'fields' => implode(',', self::FIELDS)]);

        return $this->resource($data, 'GET ' . self::RESOURCES);
    }

    public function unpublish(string|Path $path): void
    {
        $this->api->send('PUT', self::RESOURCES . '/unpublish', ['path' => $this->path($path)->value]);
    }

    public function list(?ResourceType $type = null, int $pageSize = 100): iterable
    {
        Pages::checkSize($pageSize);

        return $this->items($type, $pageSize);
    }

    public function settings(string|Path $path): PublicSettings
    {
        $operation = 'GET ' . self::SETTINGS;
        $data = $this->api->getJson(self::SETTINGS, ['path' => RealPath::of($this->api, $this->path($path)), 'allow_address_access' => true]);
        $accesses = $data['accesses'] ?? [];
        if (!\is_array($accesses) || !array_is_list($accesses)) {
            throw UnexpectedResponse::unknownValue($operation, 'accesses', get_debug_type($accesses));
        }

        return new PublicSettings(
            availableUntil: JsonFields::optionalInt($data['available_until'] ?? null),
            accesses: array_map(fn(mixed $access): PublicAccess => $this->access($access, $operation), $accesses),
            hasPassword: JsonFields::optionalText($data['password'] ?? null) !== null,
        );
    }

    public function changeSettings(
        string|Path $path,
        ?int $availableUntil = null,
        #[\SensitiveParameter]
        ?string $password = null,
        ?array $accesses = null,
    ): void {
        $path = $this->path($path);
        $body = $this->change($availableUntil, $password, $accesses);
        $this->api->sendJson('PATCH', self::SETTINGS, [
            'path' => RealPath::of($this->api, $path),
            // Without it the API ignores "accesses" (spec: public-settings-change).
            'allow_address_access' => $accesses === null ? null : true,
        ], $body, readBody: false);
    }

    public function availableSettings(string|Path $path): AvailablePublicSettings
    {
        $data = $this->api->getJson(self::AVAILABLE, ['path' => RealPath::of($this->api, $this->path($path))]);
        $permissions = $data['permissions'] ?? [];
        if (!\is_array($permissions)) {
            throw UnexpectedResponse::unknownValue('GET ' . self::AVAILABLE, 'permissions', get_debug_type($permissions));
        }

        $rights = array_values(array_filter($permissions, \is_string(...)));
        $extra = $data;
        unset($extra['permissions'], $extra['address_access_sharing'], $extra['use_sharing'], $extra['macro_sharing']);

        return new AvailablePublicSettings(
            permissions: array_map(PublicRight::fromApi(...), $rights),
            addressAccessSharing: JsonFields::optionalText($data['address_access_sharing'] ?? null),
            useSharing: \is_bool($data['use_sharing'] ?? null) ? $data['use_sharing'] : null,
            macroSharing: JsonFields::optionalText($data['macro_sharing'] ?? null),
            extra: array_filter($extra, \is_string(...), \ARRAY_FILTER_USE_KEY),
        );
    }

    /**
     * @param array<array-key, mixed>|null $accesses
     *
     * @return array<string, mixed>
     *
     * @throws InvalidValue
     */
    private function change(?int $availableUntil, #[\SensitiveParameter] ?string $password, ?array $accesses): array
    {
        if ($availableUntil === null && $password === null && $accesses === null) {
            throw new InvalidValue('Invalid change of public settings: nothing to change.');
        }

        if ($availableUntil !== null && $availableUntil < 0) {
            throw new InvalidValue('Invalid link lifetime: expected 0 or more.');
        }

        if ($password === '' || ($password !== null && !mb_check_encoding($password, 'UTF-8'))) {
            throw new InvalidValue('Invalid password: it is empty or not UTF-8 text.');
        }

        $body = ['available_until' => $availableUntil, 'password' => $password];
        if ($accesses !== null) {
            $body['accesses'] = [];
            foreach ($accesses as $access) {
                if (!$access instanceof PublicAccess) {
                    throw new InvalidValue('Invalid public access: expected PublicAccess objects (PublicAccess::everyone() and others).');
                }

                if ($access->right === PublicRight::Unknown || !\in_array($access->type, self::ACCESS_TYPES, true)) {
                    throw new InvalidValue(\sprintf('Invalid public access "%s" with the right "%s": it cannot be given through the API.', $access->type, $access->right->value));
                }

                if ($access->right->needsPassword() && $password === null) {
                    throw new InvalidValue(\sprintf('The right "%s" needs a password.', $access->right->value));
                }

                $body['accesses'][] = $access->toApi();
            }
        }

        return array_filter($body, static fn(mixed $value): bool => $value !== null);
    }

    /**
     * @throws UnexpectedResponse
     */
    private function access(mixed $data, string $operation): PublicAccess
    {
        if (!\is_array($data)) {
            throw UnexpectedResponse::unknownValue($operation, 'accesses', get_debug_type($data));
        }

        // An odd entry (no type, "rights": [] as in the PATCH example of the docs) reads as unknown, not as a failure.
        $rights = $data['rights'] ?? null;
        $right = \is_array($rights) && \is_string($rights[0] ?? null) ? $rights[0] : 'unknown';
        $id = $data['id'] ?? null;
        $macros = $data['macros'] ?? null;

        return PublicAccess::fromApi(
            type: JsonFields::optionalText($data['type'] ?? null) ?? 'unknown',
            right: PublicRight::fromApi($right),
            id: \is_int($id) || \is_string($id) ? (string) $id : null,
            macro: \is_array($macros) && \is_string($macros[0] ?? null) ? $macros[0] : null,
            orgId: JsonFields::optionalInt($data['org_id'] ?? null),
        );
    }

    /**
     * @return Generator<int, PublishedResource>
     */
    private function items(?ResourceType $type, int $pageSize): Generator
    {
        // The list has no "total": the echoed limit and offset tell a capped page from the last one.
        $fields = implode(',', ['limit', 'offset', ...array_map(static fn(string $field): string => 'items.' . $field, self::FIELDS)]);
        $page = fn(int $offset, int $limit): array => Pages::page(
            $this->api->getJson(self::LIST, ['limit' => $limit, 'offset' => $offset, 'type' => $type?->value, 'fields' => $fields]),
        );

        foreach (Pages::items($page, $pageSize, 'GET ' . self::LIST) as $item) {
            yield $this->resource($item, 'GET ' . self::LIST);
        }
    }

    /**
     * @throws UnexpectedResponse
     */
    private function resource(#[\SensitiveParameter] mixed $data, string $operation): PublishedResource
    {
        if (!\is_array($data)) {
            throw UnexpectedResponse::unknownValue($operation, 'items', get_debug_type($data));
        }

        $path = JsonFields::text($data, 'path', $operation);
        $type = JsonFields::text($data, 'type', $operation);
        $key = JsonFields::text($data, 'public_key', $operation);
        $url = JsonFields::optionalText($data['public_url'] ?? null);

        try {
            $publicKey = PublicKey::fromString($key);
            $publicUrl = $url === null ? null : PublicKey::fromString($url);
        } catch (InvalidValue) {
            throw UnexpectedResponse::unknownValue($operation, 'public_key', '(hidden)');
        }

        try {
            return new PublishedResource(
                path: Path::fromString($path),
                type: ResourceType::tryFrom($type) ?? throw UnexpectedResponse::unknownValue($operation, 'type', $type),
                name: JsonFields::text($data, 'name', $operation),
                publicKey: $publicKey,
                publicUrl: $publicUrl,
                modified: JsonFields::optionalTime($data['modified'] ?? null),
                size: JsonFields::size($data['size'] ?? null, $operation),
            );
        } catch (InvalidValue) {
            throw UnexpectedResponse::unknownValue($operation, 'path', $path);
        }
    }

    private function path(string|Path $path): Path
    {
        return $path instanceof Path ? $path : Path::fromString($path);
    }
}
