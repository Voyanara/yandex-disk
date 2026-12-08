<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Support;

use LogicException;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * A PSR-18 client that answers from a queue and remembers what was sent.
 * Like a real client it reads the body from its current position to the end, so a repetition without rewinding
 * would send an empty body.
 */
final class FakeHttpClient implements ClientInterface
{
    /** @var list<ResponseInterface|Throwable> */
    private array $queue;

    /** @var list<array{request: RequestInterface, body: string}> */
    public array $sent = [];

    public function __construct(ResponseInterface|Throwable ...$answers)
    {
        $this->queue = array_values($answers);
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->sent[] = ['request' => $request, 'body' => $request->getBody()->getContents()];

        $answer = array_shift($this->queue) ?? throw new LogicException('No more answers queued.');
        if ($answer instanceof Throwable) {
            throw $answer;
        }

        return $answer;
    }

    public function lastRequest(): RequestInterface
    {
        return ($this->sent[\count($this->sent) - 1] ?? throw new LogicException('Nothing was sent.'))['request'];
    }
}
