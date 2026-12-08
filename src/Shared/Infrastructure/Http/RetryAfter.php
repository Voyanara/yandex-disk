<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Shared\Infrastructure\Http;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Reads Retry-After (RFC 9110 §10.2.3): delay-seconds or an HTTP date in IMF-fixdate, RFC 850 or asctime form.
 * Dates are checked strictly, so a wrong weekday or an overflowing field is refused instead of being shifted by days.
 *
 * @internal
 */
final readonly class RetryAfter
{
    private const int MAX_SECONDS = 999_999_999;

    public function __construct(private ClockInterface $clock) {}

    /**
     * Seconds to wait, or null when the header is absent or malformed. The first of several headers wins.
     */
    public function seconds(ResponseInterface $response): ?int
    {
        $value = trim($response->getHeader('Retry-After')[0] ?? '');

        if (preg_match('/\A\d+\z/', $value) === 1) {
            $digits = ltrim($value, '0');

            return \strlen($digits) > 9 ? self::MAX_SECONDS : (int) $digits;
        }

        $date = $this->httpDate($value);

        return $date instanceof \DateTimeImmutable ? max(0, $date->getTimestamp() - $this->clock->now()->getTimestamp()) : null;
    }

    private function httpDate(string $value): ?DateTimeImmutable
    {
        $utc = new DateTimeZone('UTC');

        foreach (['D, d M Y H:i:s \G\M\T', 'l, d-M-y H:i:s \G\M\T'] as $format) {
            $date = DateTimeImmutable::createFromFormat('!' . $format, $value, $utc);
            if ($date !== false && $date->format($format) === $value) {
                return $date;
            }
        }

        // asctime: "Wed Dec  9 10:02:00 2026", the day padded with a space.
        $date = DateTimeImmutable::createFromFormat('!D M j H:i:s Y', (string) preg_replace('/ +/', ' ', $value), $utc);
        if ($date === false) {
            return null;
        }

        $asctime = $date->format('D M ') . str_pad($date->format('j'), 2, ' ', \STR_PAD_LEFT) . $date->format(' H:i:s Y');

        return $asctime === $value ? $date : null;
    }
}
