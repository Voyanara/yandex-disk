<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Flysystem;

use Psr\Http\Message\StreamInterface;

/**
 * A body with no PHP resource under it, like Guzzle's PumpStream or AppendStream: getMetadata() knows no stream,
 * detach() gives null and, as PSR-7 says, leaves the stream unusable (reads give nothing). Everything else goes to
 * the inner stream.
 */
final class UndetachableStream implements StreamInterface
{
    private bool $detached = false;

    public function __construct(private readonly StreamInterface $inner) {}

    public function __toString(): string
    {
        return $this->inner->__toString();
    }

    public function close(): void
    {
        $this->inner->close();
    }

    public function detach()
    {
        $this->detached = true;

        return null;
    }

    public function getSize(): ?int
    {
        return $this->inner->getSize();
    }

    public function tell(): int
    {
        return $this->inner->tell();
    }

    public function eof(): bool
    {
        return $this->detached || $this->inner->eof();
    }

    public function isSeekable(): bool
    {
        return $this->inner->isSeekable();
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
        return $this->inner->write($string);
    }

    public function isReadable(): bool
    {
        return true;
    }

    public function read(int $length): string
    {
        return $this->detached ? '' : $this->inner->read($length);
    }

    public function getContents(): string
    {
        return $this->inner->getContents();
    }

    public function getMetadata(?string $key = null): mixed
    {
        return $key === null ? [] : null;
    }
}
