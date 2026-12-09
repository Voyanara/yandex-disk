<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Support;

use Psr\Http\Client\RequestExceptionInterface;
use Psr\Http\Message\RequestInterface;
use RuntimeException;

/**
 * What a PSR-18 client throws for a request it calls invalid. Guzzle throws it for a reset connection too.
 */
final class FakeRequestException extends RuntimeException implements RequestExceptionInterface
{
    public function __construct(private readonly RequestInterface $request, string $message = 'Bad request')
    {
        parent::__construct($message);
    }

    public function getRequest(): RequestInterface
    {
        return $this->request;
    }
}
