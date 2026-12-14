<?php

declare(strict_types=1);

namespace Modules\Ticketing\Support;

use Carbon\CarbonImmutable;
use DateTimeInterface;

/** Microsecond timestamps for timestamptz(6) columns and the wire format (same rules as Chat). */
final class TicketTime
{
    public static function now(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC');
    }

    public static function db(DateTimeInterface $time): string
    {
        return CarbonImmutable::instance($time)->utc()->format('Y-m-d H:i:s.uP');
    }

    public static function nowDb(): string
    {
        return self::db(self::now());
    }

    /** ISO 8601, UTC, milliseconds: 2026-06-01T10:00:00.123Z */
    public static function wire(DateTimeInterface|string|null $time): ?string
    {
        if ($time === null || $time === '') {
            return null;
        }
        $time = is_string($time) ? CarbonImmutable::parse($time) : CarbonImmutable::instance($time);

        return $time->utc()->format('Y-m-d\TH:i:s.v\Z');
    }
}
