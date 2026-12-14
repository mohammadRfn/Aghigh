<?php

declare(strict_types=1);

namespace Modules\Ticketing\Enums;

enum TicketPriority: string
{
    case Low = 'low';
    case Normal = 'normal';
    case High = 'high';
    case Urgent = 'urgent';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $case): string => $case->value, self::cases());
    }

    /**
     * What a requester may pick when opening a ticket (urgent is for staff and administrators).
     *
     * @return list<string>
     */
    public static function requesterChoices(): array
    {
        return [self::Low->value, self::Normal->value, self::High->value];
    }
}
