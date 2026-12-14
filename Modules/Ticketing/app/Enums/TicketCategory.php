<?php

declare(strict_types=1);

namespace Modules\Ticketing\Enums;

enum TicketCategory: string
{
    case Order = 'order';
    case Payment = 'payment';
    case Account = 'account';
    case Product = 'product';
    case Technical = 'technical';
    case Other = 'other';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $case): string => $case->value, self::cases());
    }
}
