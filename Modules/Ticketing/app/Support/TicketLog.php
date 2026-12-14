<?php

declare(strict_types=1);

namespace Modules\Ticketing\Support;

use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Fixed audit messages with hashed ids. Subjects, bodies, notes and e-mail addresses are NEVER passed here
 * (and `body` is a redacted key in RedactSensitiveData as a second line of defence).
 */
final class TicketLog
{
    public static function hash(string $value): string
    {
        return substr(hash_hmac('sha256', $value, (string) config('app.key')), 0, 16);
    }

    /** @param array<string, string|int|bool|null> $extra */
    public static function audit(string $message, string $ticketId, ?string $actorId, array $extra = []): void
    {
        self::safe(fn () => Log::channel('audit')->info($message, [
            'ticket' => self::hash($ticketId),
            'actor' => $actorId === null ? null : self::hash($actorId),
        ] + $extra));
    }

    /** @param array<string, mixed> $context */
    public static function warning(string $message, ?Throwable $error = null, array $context = []): void
    {
        self::safe(fn () => Log::channel('app')->warning($message, $context + ($error === null ? [] : ['exception' => $error::class])));
    }

    private static function safe(callable $write): void
    {
        try {
            $write();
        } catch (Throwable) {
            // logging must never break a ticket request
        }
    }
}
