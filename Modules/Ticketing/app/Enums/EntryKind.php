<?php

declare(strict_types=1);

namespace Modules\Ticketing\Enums;

/** message = visible to both sides, note = staff only, event = system timeline line (status, assignment, ...). */
enum EntryKind: string
{
    case Message = 'message';
    case Note = 'note';
    case Event = 'event';
}
