<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Shared\Application\Exception;

/**
 * 429: too many requests. The documentation promises no Retry-After header; when the API sends one, its value is in
 * $retryAfter.
 */
final class RateLimitExceeded extends ApiRequestFailed {}
