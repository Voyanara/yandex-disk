<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Shared\Application\Exception;

/**
 * Makes text from responses safe for an exception message: one line, no control, format (bidi overrides, zero-width
 * characters) or separator characters, bounded length.
 *
 * @internal
 */
final class MessageText
{
    public static function clean(string $text, int $maxLength): string
    {
        $text = mb_scrub($text, 'UTF-8');
        $text = (string) preg_replace('/[\p{Cc}\p{Cf}\p{Z}\s]+/u', ' ', $text);
        $text = trim($text);

        return mb_strlen($text) > $maxLength ? rtrim(mb_substr($text, 0, $maxLength)) . '…' : $text;
    }

    /**
     * Removes the query and the fragment of every URL in the text: they may carry public keys or signatures.
     */
    public static function withoutQueries(string $text): string
    {
        return (string) preg_replace('~(\bhttps?://[^\s?#"\'<>]*)[?#][^\s"\'<>]*~i', '$1', $text);
    }
}
