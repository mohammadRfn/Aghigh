<?php

declare(strict_types=1);

namespace Modules\Ticketing\Support;

use Illuminate\Validation\ValidationException;

final class Text
{
    /** Trims whitespace, BOM and zero-width spaces on both ends; the inner text is kept raw (clients escape it). */
    public static function body(string $text): string
    {
        return (string) preg_replace('/^[\s\x{FEFF}\x{200B}]+|[\s\x{FEFF}\x{200B}]+$/u', '', $text);
    }

    /** A single line: runs of whitespace become one space. */
    public static function line(string $text): string
    {
        return self::body((string) preg_replace('/[\s\x{200B}]+/u', ' ', $text));
    }

    public static function require(string $field, string $text, int $max): string
    {
        if ($text === '' || mb_strlen($text) > $max) {
            throw ValidationException::withMessages([$field => ["The {$field} must contain 1 to {$max} characters."]]);
        }

        return $text;
    }
}
