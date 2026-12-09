<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Shared\Infrastructure\Http;

use Closure;
use Generator;
use Voyanara\YandexDisk\Shared\Application\Exception\UnexpectedResponse;
use Voyanara\YandexDisk\Shared\Domain\InvalidValue;

/**
 * Offset pagination of the API (limit and offset; "total" only in folder listings).
 *
 * With "total" reading stops once that many items were read or at an empty page; without it, at a short page.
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
     * @param Closure(int $offset, int $limit): ?array{mixed, mixed} $page items and total of one page, null when
     *                                                                     there is nothing to list
     *
     * @return Generator<int, mixed> raw items
     *
     * @throws UnexpectedResponse when the items are not a list
     */
    public static function items(Closure $page, int $pageSize, string $operation): Generator
    {
        $offset = 0;

        while (true) {
            $answer = $page($offset, $pageSize);
            if ($answer === null) {
                return;
            }

            [$items, $total] = $answer;
            if (!\is_array($items) || !array_is_list($items)) {
                throw UnexpectedResponse::unknownValue($operation, 'items', get_debug_type($items));
            }

            // yield one by one: "yield from" would repeat the keys 0..n of every page, and iterator_to_array()
            // would then keep only the last page.
            foreach ($items as $item) {
                yield $item;
            }

            $offset += \count($items);
            // With a total, a short page only means the server caps pages below the limit asked for.
            $done = \is_int($total) ? $items === [] || $offset >= $total : \count($items) < $pageSize;
            if ($done) {
                return;
            }
        }
    }
}
