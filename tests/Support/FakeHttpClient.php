<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Support;

use LogicException;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use Throwable;

/**
 * A PSR-18 client that answers from a queue and remembers what was sent.
 * Like a real client it reads the body from its current position to the end in chunks (never with __toString() or
 * getContents()), so a repetition without rewinding would send an empty body.
 */
final class FakeHttpClient implements ClientInterface
{
    /** @var list<ResponseInterface|Throwable> */
    private array $queue;

    /** @var list<array{request: RequestInterface, body: string}> */
    public array $sent = [];

    /** Rewinds a seekable body before reading it, as Guzzle and Symfony do. */
    private bool $rewindsBodies = false;

    public function __construct(ResponseInterface|Throwable ...$answers)
    {
        $this->queue = array_values($answers);
    }

    /**
     * A client that rewinds seekable bodies before sending them, like the real ones.
     */
    public static function rewinding(ResponseInterface|Throwable ...$answers): self
    {
        $client = new self(...$answers);
        $client->rewindsBodies = true;

        return $client;
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->sent[] = ['request' => $request, 'body' => $this->read($request->getBody())];

        $answer = array_shift($this->queue) ?? throw new LogicException('No more answers queued.');
        if ($answer instanceof Throwable) {
            throw $answer;
        }

        return $answer;
    }

    private function read(StreamInterface $body): string
    {
        if ($this->rewindsBodies && $body->isSeekable()) {
            $body->rewind();
        }

        $read = '';
        while (!$body->eof()) {
            $chunk = $body->read(8192);
            if ($chunk === '') {
                break;
            }

            $read .= $chunk;
        }

        return $read;
    }

    public function lastRequest(): RequestInterface
    {
        return ($this->sent[\count($this->sent) - 1] ?? throw new LogicException('Nothing was sent.'))['request'];
    }
}
