<?php

declare(strict_types=1);

namespace Modules\Ticketing\Enums;

/**
 * open     = waiting for support, pending = waiting for the requester, resolved = answered (reopenable, auto-closed
 * later), closed = final.
 */
enum TicketStatus: string
{
    case Open = 'open';
    case Pending = 'pending';
    case Resolved = 'resolved';
    case Closed = 'closed';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $case): string => $case->value, self::cases());
    }

    /**
     * Statuses that count against the per-requester cap.
     *
     * @return list<string>
     */
    public static function active(): array
    {
        return [self::Open->value, self::Pending->value, self::Resolved->value];
    }
}
