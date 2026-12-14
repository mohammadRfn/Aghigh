<?php

declare(strict_types=1);

namespace Modules\Ticketing\Actions;

use Illuminate\Support\Facades\DB;
use Modules\Identity\Contracts\CurrentUser;
use Modules\Ticketing\Enums\EntryKind;
use Modules\Ticketing\Enums\TicketStatus;
use Modules\Ticketing\Support\TicketTime;
use Modules\Ticketing\Support\Timeline;

/** Shared status transition for actions that already hold the ticket row lock (inside DB::transaction). */
trait ChangesStatus
{
    /** @return array<string, mixed> column values to merge into the ticket UPDATE */
    private function statusColumns(string $from, string $to, string $now): array
    {
        if ($from === $to) {
            return [];
        }
        $columns = ['status' => $to];
        if ($to === TicketStatus::Resolved->value) {
            $columns['resolved_at'] = $now;
        } elseif ($from === TicketStatus::Resolved->value) {
            $columns['resolved_at'] = null;
        }

        return $columns;
    }

    /** Updates the status and appends the public timeline event. */
    private function moveTo(object $ticket, string $to, CurrentUser $actor, string $event = 'status_changed'): void
    {
        $from = (string) $ticket->status;
        if ($from === $to) {
            return;
        }
        $now = TicketTime::nowDb();
        DB::table('tickets')->where('id', (string) $ticket->id)->update($this->statusColumns($from, $to, $now) + ['updated_at' => $now]);
        Timeline::append((string) $ticket->id, EntryKind::Event, $actor->id, $actor->role, null, false, $event, ['from' => $from, 'to' => $to]);
    }
}
