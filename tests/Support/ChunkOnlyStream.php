<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Support;

use LogicException;
use Nyholm\Psr7\Stream;
use Psr\Http\Message\StreamInterface;

/**
 * A seekable body that refuses to be turned into a string: a large file must only ever be read in chunks.
 */
final readonly class ChunkOnlyStream implements StreamInterface
{
    private StreamInterface $inner;

    public function __construct(string $content, private bool $knownSize = true)
    {
        $this->inner = Stream::create($content);
    }

    public function __toString(): string
    {
        throw new LogicException('The body was turned into a string.');
    }

    public function getContents(): string
    {
        throw new LogicException('The body was read whole.');
    }

    public function close(): void
    {
        $this->inner->close();
    }

    public function detach()
    {
        return $this->inner->detach();
    }

    public function getSize(): ?int
    {
        return $this->knownSize ? $this->inner->getSize() : null;
    }

    public function tell(): int
    {
        return $this->inner->tell();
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
        $this->inner->seek($offset, $whence);
    }

    public function rewind(): void
    {
        $this->inner->rewind();
    }

    public function isWritable(): bool
    {
        return false;
    }

    public function write(string $string): int
    {
        throw new LogicException('Read-only.');
    }

    public function isReadable(): bool
    {
        return true;
    }

    public function read(int $length): string
    {
        return $this->inner->read($length);
    }

    public function getMetadata(?string $key = null)
    {
        return $key === null ? [] : null;
    }
}
