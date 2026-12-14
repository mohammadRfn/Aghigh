<?php

declare(strict_types=1);

namespace Modules\Ticketing\Actions;

use Illuminate\Support\Facades\DB;
use Modules\Identity\Contracts\CurrentUser;
use Modules\Ticketing\Enums\EntryKind;
use Modules\Ticketing\Enums\TicketStatus;
use Modules\Ticketing\Exceptions\TicketProblem;
use Modules\Ticketing\Policies\TicketPolicy;
use Modules\Ticketing\Support\TicketLog;
use Modules\Ticketing\Support\TicketTime;
use Modules\Ticketing\Support\Timeline;

/**
 * PATCH /tickets/{id}: staff change priority, category or status (open|pending|resolved; closing has its own
 * endpoint). Every real change is one timeline event: priority and category are internal, status is public.
 * A priority change moves the first-response target while nobody has answered yet.
 */
final class ManageTicket
{
    use ChangesStatus;

    public function __construct(private readonly TicketPolicy $policy) {}

    public function __invoke(CurrentUser $actor, string $ticketId, ?string $priority, ?string $category, ?string $status): object
    {
        $ticket = $this->policy->find($actor, $ticketId) ?? throw TicketProblem::notFound();
        if (! $this->policy->actsAsStaff($actor, $ticket)) {
            throw TicketProblem::forbidden('Only support staff can change a ticket.');
        }
        $id = (string) $ticket->id;

        $result = DB::transaction(function () use ($actor, $id, $priority, $category, $status): object {
            $ticket = DB::table('tickets')->where('id', $id)->lockForUpdate()->first();
            if (! is_object($ticket)) {
                throw TicketProblem::notFound();
            }
            if ($this->policy->isClosed($ticket)) {
                throw TicketProblem::closed();
            }
            $now = TicketTime::nowDb();
            $updates = [];

            if ($priority !== null && $priority !== (string) $ticket->priority) {
                $updates['priority'] = $priority;
                if ($ticket->first_responded_at === null) {
                    $updates['first_response_due_at'] = Timeline::firstResponseDue((string) $ticket->created_at, $priority);
                }
                Timeline::append($id, EntryKind::Event, $actor->id, $actor->role, null, true, 'priority_changed', ['from' => (string) $ticket->priority, 'to' => $priority]);
            }
            if ($category !== null && $category !== (string) $ticket->category) {
                $updates['category'] = $category;
                Timeline::append($id, EntryKind::Event, $actor->id, $actor->role, null, true, 'category_changed', ['from' => (string) $ticket->category, 'to' => $category]);
            }
            if ($updates !== []) {
                DB::table('tickets')->where('id', $id)->update($updates + ['updated_at' => $now]);
            }
            if ($status !== null && $status !== (string) $ticket->status) {
                if ($status === TicketStatus::Closed->value) {
                    throw TicketProblem::invalidTransition('Use the close action to close a ticket.');
                }
                $this->moveTo($ticket, $status, $actor);
            }

            return DB::table('tickets')->where('id', $id)->first() ?? throw TicketProblem::notFound();
        });
        TicketLog::audit('ticket_updated', $id, $actor->id, ['role' => $actor->role]);

        return $result;
    }
}
