<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Shared\Infrastructure\Http;

use Closure;
use Generator;
use Voyanara\YandexDisk\Shared\Application\Exception\UnexpectedResponse;
use Voyanara\YandexDisk\Shared\Domain\InvalidValue;

/**
 * Offset pagination of the API: limit and offset, with "total" only in folder listings.
 *
 * The API echoes the limit and offset it applied. A smaller limit than asked for means the server caps pages, so a page
 * of that size is not the last one; an offset other than the one asked for would repeat or skip items, so it is
 * refused. With "total", reading stops once that many items were read or at an empty page; without it, at a page
 * shorter than the applied limit.
 *
 * @internal
 */
final class Pages
{
    public const int MAX_PAGE_SIZE = 10_000;

    /**
     * @throws InvalidValue
     */
    public static function checkSize(int $pageSize): void
    {
        if ($pageSize < 1 || $pageSize > self::MAX_PAGE_SIZE) {
            throw new InvalidValue(\sprintf('Invalid page size %d: expected 1 to %d.', $pageSize, self::MAX_PAGE_SIZE));
        }
    }

    /**
     * "fields" for a folder-like answer: the list in "_embedded" with its counters.
     *
     * @param list<string> $itemFields
     */
    public static function embeddedFields(array $itemFields): string
    {
        return implode(',', [
            '_embedded.total',
            '_embedded.limit',
            '_embedded.offset',
            ...array_map(static fn(string $field): string => '_embedded.items.' . $field, $itemFields),
        ]);
    }

    /**
     * The page inside "_embedded", or null when there is none (a file, an empty folder).
     *
     * @param array<array-key, mixed> $data
     *
     * @return array{items: mixed, total: mixed, limit: mixed, offset: mixed}|null
     */
    public static function embedded(#[\SensitiveParameter] array $data): ?array
    {
        $embedded = $data['_embedded'] ?? null;

        return \is_array($embedded) ? self::page($embedded) : null;
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @return array{items: mixed, total: mixed, limit: mixed, offset: mixed}
     */
    public static function page(#[\SensitiveParameter] array $data): array
    {
        return [
            'items' => $data['items'] ?? [],
            'total' => $data['total'] ?? null,
            'limit' => $data['limit'] ?? null,
            'offset' => $data['offset'] ?? null,
        ];
    }

    /**
     * @param Closure(int $offset, int $limit): ?array{items: mixed, total: mixed, limit: mixed, offset: mixed} $page
     *                                                                                                             null when there is nothing to list
     *
     * @return Generator<int, mixed> raw items, with keys growing across pages
     *
     * @throws UnexpectedResponse when the items are not a list or the server applied another offset
     */
    public static function items(Closure $page, int $pageSize, string $operation): Generator
    {
        $offset = 0;

        while (true) {
            $answer = $page($offset, $pageSize);
            if ($answer === null) {
                return;
            }

            $items = $answer['items'];
            if (!\is_array($items) || !array_is_list($items)) {
                throw UnexpectedResponse::unknownValue($operation, 'items', get_debug_type($items));
            }

            if (\is_int($answer['offset']) && $answer['offset'] !== $offset) {
                throw UnexpectedResponse::unknownValue($operation, 'offset', (string) $answer['offset']);
            }

            // yield one by one: "yield from" would repeat the keys 0..n of every page, and iterator_to_array()
            // would then keep only the last page.
            foreach ($items as $item) {
                yield $item;
            }

            $offset += \count($items);
            $limit = \is_int($answer['limit']) && $answer['limit'] > 0 ? min($pageSize, $answer['limit']) : $pageSize;
            $total = $answer['total'];
            $done = \is_int($total) ? $items === [] || $offset >= $total : \count($items) < $limit || $items === [];
            if ($done) {
                return;
            }
        }
    }
}
