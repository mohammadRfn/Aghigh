<?php

declare(strict_types=1);

namespace Modules\Ticketing\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\Identity\Contracts\CurrentUser;
use Modules\Ticketing\Enums\EntryKind;
use Modules\Ticketing\Enums\TicketStatus;
use Modules\Ticketing\Exceptions\TicketProblem;
use Modules\Ticketing\Policies\TicketPolicy;
use Modules\Ticketing\Support\Text;
use Modules\Ticketing\Support\TicketLog;
use Modules\Ticketing\Support\TicketTime;
use Modules\Ticketing\Support\Timeline;

/**
 * POST /tickets/{id}/close: either side may close (the requester, or staff acting on the ticket). Closed is final.
 * The scheduler closes stale resolved tickets through closeAsSystem().
 */
final class CloseTicket
{
    public function __construct(private readonly TicketPolicy $policy) {}

    public function __invoke(CurrentUser $actor, string $ticketId, ?string $reason): object
    {
        $ticket = $this->policy->find($actor, $ticketId) ?? throw TicketProblem::notFound();
        if ($this->policy->isClosed($ticket)) {
            throw TicketProblem::closed();
        }
        $reason = $reason === null ? null : Text::require('reason', Text::body($reason), (int) config('ticketing.close_reason_max_chars', 500));
        $by = $this->policy->isRequester($actor, $ticket) ? 'requester' : 'staff';
        $id = (string) $ticket->id;

        $result = DB::transaction(fn (): object => $this->close($id, $actor->id, $actor->role, $by, $reason));
        TicketLog::audit('ticket_closed', $id, $actor->id, ['role' => $actor->role, 'by' => $by]);

        return $result;
    }

    /** Closes a resolved ticket that has been silent for `$cutoff` or longer; false when it no longer qualifies. */
    public function closeAsSystem(string $ticketId, string $cutoff): bool
    {
        $closed = DB::transaction(function () use ($ticketId, $cutoff): bool {
            $ticket = DB::table('tickets')->where('id', $ticketId)->lockForUpdate()->first();
            if (! is_object($ticket) || (string) $ticket->status !== TicketStatus::Resolved->value || $ticket->resolved_at === null || CarbonImmutable::parse((string) $ticket->resolved_at)->greaterThanOrEqualTo(CarbonImmutable::parse($cutoff))) {
                return false;
            }
            $this->close($ticketId, null, 'system', 'system', null);

            return true;
        });
        if ($closed) {
            TicketLog::audit('ticket_auto_closed', $ticketId, null);
        }

        return $closed;
    }

    private function close(string $id, ?string $actorId, string $role, string $by, ?string $reason): object
    {
        $ticket = DB::table('tickets')->where('id', $id)->lockForUpdate()->first();
        if (! is_object($ticket)) {
            throw TicketProblem::notFound();
        }
        if ($this->policy->isClosed($ticket)) {
            throw TicketProblem::closed();
        }
        $now = TicketTime::nowDb();
        DB::table('tickets')->where('id', $id)->update([
            'status' => TicketStatus::Closed->value,
            'closed_at' => $now,
            'closed_by_id' => $actorId,
            'closed_by_role' => $role,
            'updated_at' => $now,
        ]);
        Timeline::append($id, EntryKind::Event, $actorId, $role, null, false, 'closed', array_filter([
            'from' => (string) $ticket->status,
            'by' => $by,
            'reason' => $reason,
        ], fn (mixed $value): bool => $value !== null));

        return DB::table('tickets')->where('id', $id)->first() ?? throw TicketProblem::notFound();
    }
}
