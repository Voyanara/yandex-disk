<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Shared\Infrastructure\Http;

use LogicException;
use Psr\Http\Message\StreamInterface;
use Throwable;

/**
 * The part of a seekable stream from a given position to its end, seen as a stream of its own.
 *
 * HTTP clients rewind a seekable body before sending it (Guzzle calls rewind(), Symfony seek(0)), so a body the caller
 * had already read up to some position would be sent whole. Wrapped in this, "the start" is that position.
 * Closing or detaching is left to the owner of the inner stream.
 *
 * @internal
 */
final readonly class OffsetStream implements StreamInterface
{
    public function __construct(
        private StreamInterface $inner,
        private int $start,
    ) {}

    public function __toString(): string
    {
        try {
            $this->rewind();

            return $this->getContents();
        } catch (Throwable) {
            return '';
        }
    }

    public function close(): void {}

    public function detach()
    {
        return null;
    }

    public function getSize(): ?int
    {
        $size = $this->inner->getSize();

        return $size === null ? null : max(0, $size - $this->start);
    }

    public function tell(): int
    {
        return $this->inner->tell() - $this->start;
    }

    public function eof(): bool
    {
        return $this->inner->eof();
    }

    public function isSeekable(): bool
    {
        return true;
    }

    public function seek(int $offset, int $whence = \SEEK_SET): void
    {
        if ($whence === \SEEK_SET) {
            $this->inner->seek($this->start + $offset);

            return;
        }

        $this->inner->seek($offset, $whence);
    }

    public function rewind(): void
    {
        $this->seek(0);
    }

    public function isWritable(): bool
    {
        return false;
    }

    public function write(string $string): int
    {
        throw new LogicException('An upload body is read-only.');
    }

    public function isReadable(): bool
    {
        return $this->inner->isReadable();
    }

    public function read(int $length): string
    {
        return $this->inner->read($length);
    }

    public function getContents(): string
    {
        return $this->inner->getContents();
    }

    public function getMetadata(?string $key = null)
    {
        return $this->inner->getMetadata($key);
    }
}
