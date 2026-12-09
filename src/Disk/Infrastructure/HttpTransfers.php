<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Disk\Infrastructure;

use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;
use Voyanara\YandexDisk\Disk\Application\Transfers;
use Voyanara\YandexDisk\Disk\Domain\Path;
use Voyanara\YandexDisk\Disk\Domain\SourceUrl;
use Voyanara\YandexDisk\Disk\Domain\UploadStatus;
use Voyanara\YandexDisk\Shared\Application\Exception\UnexpectedResponse;
use Voyanara\YandexDisk\Shared\Domain\InvalidValue;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\ApiClient;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\DownloadSink;
use Voyanara\YandexDisk\Shared\Infrastructure\Http\TransferClient;

/**
 * GET /v1/disk/resources/upload and /download for a link, then the transfer itself without the token
 * (https://yandex.ru/dev/disk-api/doc/ru/reference/upload, https://yandex.ru/dev/disk-api/doc/ru/reference/content).
 *
 * @internal
 */
final readonly class HttpTransfers implements Transfers
{
    private const string UPLOAD = '/v1/disk/resources/upload';
    private const string DOWNLOAD = '/v1/disk/resources/download';

    public function __construct(
        private ApiClient $api,
        private TransferClient $transfers,
        private StreamFactoryInterface $streams,
        private HttpOperations $operations,
    ) {}

    public function uploadFromUrl(string|Path $path, #[\SensitiveParameter] string $url, bool $followRedirects = true): void
    {
        $path = $this->path($path);
        $source = SourceUrl::fromString($url);
        $answer = $this->api->send('POST', self::UPLOAD, [
            'url' => $source->value(),
            'path' => $path->value,
            'disable_redirects' => $followRedirects ? null : true,
        ]);
        $this->operations->settle($answer, 'POST ' . self::UPLOAD);
    }

    public function upload(string|Path $path, mixed $contents, bool $overwrite = false): UploadStatus
    {
        $query = ['path' => $this->path($path)->value, 'overwrite' => $overwrite];
        $wrapped = !$contents instanceof StreamInterface;
        $body = $this->stream($contents);

        try {
            $status = $this->transfers->upload(fn(): string => $this->link(self::UPLOAD, $query), $body, $overwrite);
        } finally {
            if ($wrapped) {
                // The resource belongs to the caller: the stream must not close it when it is destroyed.
                $body->detach();
            }
        }

        return $status === 202 ? UploadStatus::Accepted : UploadStatus::Stored;
    }

    public function download(string|Path $path): StreamInterface
    {
        $query = ['path' => $this->path($path)->value];

        return $this->transfers->download(fn(): string => $this->link(self::DOWNLOAD, $query));
    }

    public function downloadTo(string|Path $path, mixed $target): int
    {
        $path = $this->path($path);

        return DownloadSink::write(fn(): StreamInterface => $this->download($path), $target);
    }

    /**
     * @param array<string, string|bool> $query
     *
     * @throws UnexpectedResponse for an answer without a link or with a link outside the transfer hosts
     */
    private function link(string $endpoint, array $query): string
    {
        return TransferClient::href($this->api->getJson($endpoint, $query), 'GET ' . $endpoint);
    }

    /**
     * @throws InvalidValue
     */
    private function stream(mixed $contents): StreamInterface
    {
        if ($contents instanceof StreamInterface) {
            return $contents;
        }

        if (!\is_resource($contents) || get_resource_type($contents) !== 'stream') {
            throw new InvalidValue(\sprintf('Invalid upload contents: expected a PSR-7 stream or a readable stream resource, got %s.', get_debug_type($contents)));
        }

        $mode = stream_get_meta_data($contents)['mode'];
        if (!str_contains($mode, 'r') && !str_contains($mode, '+')) {
            throw new InvalidValue('Invalid upload contents: the stream resource is not readable.');
        }

        return $this->streams->createStreamFromResource($contents);
    }

    private function path(string|Path $path): Path
    {
        return $path instanceof Path ? $path : Path::fromString($path);
    }
}
