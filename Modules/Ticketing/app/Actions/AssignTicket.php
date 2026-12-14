<?php

declare(strict_types=1);

namespace Modules\Ticketing\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Contracts\CurrentUser;
use Modules\Identity\Contracts\StaffDirectory;
use Modules\Ticketing\Enums\EntryKind;
use Modules\Ticketing\Exceptions\TicketProblem;
use Modules\Ticketing\Policies\TicketPolicy;
use Modules\Ticketing\Support\TicketLog;
use Modules\Ticketing\Support\TicketTime;
use Modules\Ticketing\Support\Timeline;

/**
 * POST /tickets/{id}/assign. `agent` is a staff user id, "me" (take it) or null (unassign).
 * Administrators may assign anyone and take over; a support agent may take an unassigned ticket or release their own.
 */
final class AssignTicket
{
    public function __construct(
        private readonly TicketPolicy $policy,
        private readonly StaffDirectory $staff,
    ) {}

    public function __invoke(CurrentUser $actor, string $ticketId, ?string $agent): object
    {
        $ticket = $this->policy->find($actor, $ticketId) ?? throw TicketProblem::notFound();
        if (! $this->policy->actsAsStaff($actor, $ticket)) {
            throw TicketProblem::forbidden('Only support staff can assign a ticket.');
        }
        $id = (string) $ticket->id;
        $target = $agent === 'me' ? $actor->id : $agent;
        $member = null;
        if ($target !== null) {
            $member = $this->staff->find(strtolower($target));
            if ($member === null) {
                throw ValidationException::withMessages(['agent_id' => ['The assignee must be a support agent or an administrator.']]);
            }
        }
        $admin = $this->policy->isAdmin($actor);

        $result = DB::transaction(function () use ($actor, $id, $member, $admin): object {
            $ticket = DB::table('tickets')->where('id', $id)->lockForUpdate()->first();
            if (! is_object($ticket)) {
                throw TicketProblem::notFound();
            }
            if ($this->policy->isClosed($ticket)) {
                throw TicketProblem::closed();
            }
            $current = $ticket->assigned_agent_id === null ? null : (string) $ticket->assigned_agent_id;
            $next = $member?->id;
            if ($current === $next) {
                return $ticket;
            }
            if (! $admin) {
                $takesFree = $current === null && $next === $actor->id;
                $releasesOwn = $current === $actor->id && $next === null;
                if (! $takesFree && ! $releasesOwn) {
                    throw TicketProblem::forbidden('You can only take an unassigned ticket or release your own.');
                }
            }
            $now = TicketTime::nowDb();
            DB::table('tickets')->where('id', $id)->update([
                'assigned_agent_id' => $next,
                'assigned_agent_email' => $member?->email,
                'updated_at' => $now,
            ]);
            Timeline::append($id, EntryKind::Event, $actor->id, $actor->role, null, true, $next === null ? 'unassigned' : 'assigned', ['from' => $current, 'to' => $next]);

            return DB::table('tickets')->where('id', $id)->first() ?? throw TicketProblem::notFound();
        });
        TicketLog::audit('ticket_assigned', $id, $actor->id, ['role' => $actor->role, 'assigned' => $member !== null]);

        return $result;
    }
}
