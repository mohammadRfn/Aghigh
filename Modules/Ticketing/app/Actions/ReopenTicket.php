<?php

declare(strict_types=1);

namespace Modules\Ticketing\Actions;

use Illuminate\Support\Facades\DB;
use Modules\Identity\Contracts\CurrentUser;
use Modules\Ticketing\Enums\TicketStatus;
use Modules\Ticketing\Exceptions\TicketProblem;
use Modules\Ticketing\Policies\TicketPolicy;
use Modules\Ticketing\Support\TicketLog;

/** POST /tickets/{id}/reopen: either side reopens a resolved ticket. A closed ticket stays closed (open a new one). */
final class ReopenTicket
{
    use ChangesStatus;

    public function __construct(private readonly TicketPolicy $policy) {}

    public function __invoke(CurrentUser $actor, string $ticketId): object
    {
        $ticket = $this->policy->find($actor, $ticketId) ?? throw TicketProblem::notFound();
        $id = (string) $ticket->id;

        $result = DB::transaction(function () use ($actor, $id): object {
            $ticket = DB::table('tickets')->where('id', $id)->lockForUpdate()->first();
            if (! is_object($ticket)) {
                throw TicketProblem::notFound();
            }
            if ($this->policy->isClosed($ticket)) {
                throw TicketProblem::closed();
            }
            if ((string) $ticket->status !== TicketStatus::Resolved->value) {
                throw TicketProblem::invalidTransition('Only a resolved ticket can be reopened.');
            }
            $this->moveTo($ticket, TicketStatus::Open->value, $actor, 'reopened');

            return DB::table('tickets')->where('id', $id)->first() ?? throw TicketProblem::notFound();
        });
        TicketLog::audit('ticket_reopened', $id, $actor->id, ['role' => $actor->role]);

        return $result;
    }
}
