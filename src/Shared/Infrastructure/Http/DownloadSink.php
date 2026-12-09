<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Shared\Infrastructure\Http;

use Closure;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Throwable;
use Voyanara\YandexDisk\Shared\Application\Exception\TransportFailed;
use Voyanara\YandexDisk\Shared\Domain\InvalidValue;

/**
 * Writes a download into a local file or an open resource in chunks of 64 KiB.
 *
 * A local file is written next to the target under a temporary name and renamed over it only when the download is
 * complete, so a failure never destroys an existing copy. When the stream reports a size (a streaming client knows
 * it from Content-Length), a shorter download is a failure; a buffering client reports what it received, so there only
 * the HTTP client itself can notice a cut body.
 *
 * @internal
 */
final class DownloadSink
{
    private const int CHUNK = 65536;

    /**
     * @param Closure(): StreamInterface $download opens the download; called only once the target is valid and open
     * @param mixed                      $target   a local file name or a writable stream resource
     *
     * @throws InvalidValue     for a malformed target
     * @throws RuntimeException when the local file cannot be opened, written or renamed
     * @throws TransportFailed  when reading the download fails or ends early
     */
    public static function write(Closure $download, mixed $target): int
    {
        if (\is_string($target)) {
            return self::toFile($download, $target);
        }

        if (!\is_resource($target) || get_resource_type($target) !== 'stream') {
            throw new InvalidValue(\sprintf('Invalid download target: expected a file name or a writable stream, got %s.', get_debug_type($target)));
        }

        return self::copy($download(), $target);
    }

    /**
     * @param Closure(): StreamInterface $download
     */
    private static function toFile(Closure $download, string $file): int
    {
        if ($file === '' || str_contains($file, "\0")) {
            throw new InvalidValue('Invalid download target: the file name is empty or contains a NUL byte.');
        }

        // The file comes first: a client that buffers the whole body must not fetch gigabytes for a folder that
        // cannot be written to.
        $partial = $file . '.part-' . bin2hex(random_bytes(4));
        $handle = @fopen($partial, 'xb');
        if ($handle === false) {
            throw new RuntimeException(\sprintf('Cannot create "%s" to download into.', $partial));
        }

        try {
            $written = self::copy($download(), $handle);
            fclose($handle);
            if (!@rename($partial, $file)) {
                throw new RuntimeException(\sprintf('Cannot move the finished download to "%s".', $file));
            }

            return $written;
        } catch (Throwable $e) {
            if (\is_resource($handle)) {
                fclose($handle);
            }

            @unlink($partial);

            throw $e;
        }
    }

    private static function ended(StreamInterface $body): bool
    {
        return $body->eof();
    }

    /**
     * @param resource $target
     *
     * @throws RuntimeException|TransportFailed
     */
    private static function copy(StreamInterface $body, mixed $target): int
    {
        $written = 0;

        while (true) {
            try {
                if ($body->eof()) {
                    break;
                }

                $chunk = $body->read(self::CHUNK);
                // eof() is asked again: the read itself moves the stream to its end.
                if ($chunk === '' && !self::ended($body)) {
                    throw new RuntimeException('The download stopped before its end.');
                }
            } catch (Throwable $e) {
                throw TransportFailed::duringTransfer($e, 'the download host', 'GET (reading the download)', false);
            }

            if ($chunk === '') {
                break;
            }

            for ($offset = 0, $length = \strlen($chunk); $offset < $length; $offset += $bytes) {
                $bytes = @fwrite($target, substr($chunk, $offset));
                if ($bytes === false || $bytes === 0) {
                    throw new RuntimeException('Cannot write the download to the target: the disk may be full or the stream closed.');
                }
            }

            $written += \strlen($chunk);
        }

        $expected = $body->getSize();
        if ($expected !== null && $written < $expected) {
            throw TransportFailed::duringTransfer(
                new RuntimeException(\sprintf('Got %d of %d bytes.', $written, $expected)),
                'the download host',
                'GET (reading the download)',
                false,
            );
        }

        return $written;
    }
}
