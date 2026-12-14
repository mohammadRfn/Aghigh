<?php

declare(strict_types=1);

namespace Modules\Ticketing\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Contracts\CurrentUser;
use Modules\Identity\Contracts\UserDirectory;
use Modules\Ticketing\Enums\EntryKind;
use Modules\Ticketing\Enums\TicketStatus;
use Modules\Ticketing\Exceptions\TicketProblem;
use Modules\Ticketing\Policies\TicketPolicy;
use Modules\Ticketing\Support\Sql;
use Modules\Ticketing\Support\Text;
use Modules\Ticketing\Support\TicketLog;
use Modules\Ticketing\Support\TicketTime;
use Modules\Ticketing\Support\Timeline;
use Throwable;

/**
 * POST /tickets/{id}/entries: a reply (both sides) or an internal note (staff only).
 *  - requester reply: pending -> open, resolved -> open (reopened)
 *  - staff public reply: status becomes `status` when given (open|pending|resolved), else pending (a resolved ticket
 *    stays resolved); the first staff reply stamps first_responded_at; an unassigned ticket is taken by a replying
 *    support agent
 *  - internal note: never changes the status
 * Idempotent on (ticket, client_message_id) like Chat messages: replay answers 200, other content is 409.
 */
final class ReplyToTicket
{
    use ChangesStatus;

    public function __construct(
        private readonly TicketPolicy $policy,
        private readonly UserDirectory $users,
    ) {}

    /** @return array{0: object, 1: object, 2: bool} [entry, ticket row, created] */
    public function __invoke(CurrentUser $actor, string $ticketId, string $body, string $clientMessageId, bool $internal, ?string $status): array
    {
        $ticket = $this->policy->find($actor, $ticketId) ?? throw TicketProblem::notFound();
        if ($this->policy->isClosed($ticket)) {
            throw TicketProblem::closed();
        }
        $staff = $this->policy->actsAsStaff($actor, $ticket);
        if (($internal || $status !== null) && ! $staff) {
            throw TicketProblem::forbidden('Only support staff can post internal notes or set the status.');
        }
        if ($internal && $status !== null) {
            throw ValidationException::withMessages(['status' => ['An internal note cannot change the status.']]);
        }
        $max = (int) config($internal ? 'ticketing.note_max_chars' : 'ticketing.body_max_chars', 5000);
        $body = Text::require('body', Text::body($body), $max);
        $id = (string) $ticket->id;

        if (($existing = $this->existing($id, $clientMessageId)) !== null) {
            return [$this->replay($existing, $actor, $body, $internal), $ticket, false];
        }

        $agentEmail = $staff && ! $internal && $actor->role === TicketPolicy::AGENT && $ticket->assigned_agent_id === null
            ? $this->users->emailOf($actor->id)
            : null;

        try {
            [$entry, $fresh] = DB::transaction(fn (): array => $this->persist($actor, $id, $body, $clientMessageId, $internal, $status, $staff, $agentEmail));
        } catch (Throwable $error) {
            if (! Sql::isUniqueViolation($error) || ($existing = $this->existing($id, $clientMessageId)) === null) {
                throw $error;
            }

            return [$this->replay($existing, $actor, $body, $internal), $ticket, false];
        }
        TicketLog::audit($internal ? 'ticket_note_added' : 'ticket_reply_added', $id, $actor->id, ['role' => $actor->role, 'status' => (string) $fresh->status]);

        return [$entry, $fresh, true];
    }

    /** @return array{0: object, 1: object} */
    private function persist(CurrentUser $actor, string $id, string $body, string $clientMessageId, bool $internal, ?string $status, bool $staff, ?string $agentEmail): array
    {
        $ticket = DB::table('tickets')->where('id', $id)->lockForUpdate()->first();
        if (! is_object($ticket)) {
            throw TicketProblem::notFound();
        }
        if ((string) $ticket->status === TicketStatus::Closed->value) {
            throw TicketProblem::closed();
        }

        $entry = Timeline::append($id, $internal ? EntryKind::Note : EntryKind::Message, $actor->id, $actor->role, $body, $internal, null, [], $clientMessageId);

        if (! $internal) {
            $from = (string) $ticket->status;
            $now = TicketTime::nowDb();
            $updates = [];
            if (! $staff) {
                if ($from === TicketStatus::Resolved->value) {
                    $this->moveTo($ticket, TicketStatus::Open->value, $actor, 'reopened');
                } elseif ($from === TicketStatus::Pending->value) {
                    $updates = ['status' => TicketStatus::Open->value];
                }
            } else {
                $target = $status ?? ($from === TicketStatus::Resolved->value ? $from : TicketStatus::Pending->value);
                if ($status !== null) {
                    $this->moveTo($ticket, $target, $actor);
                } else {
                    $updates = $this->statusColumns($from, $target, $now);
                }
                if ($ticket->first_responded_at === null) {
                    $updates['first_responded_at'] = $now;
                }
                if ($ticket->assigned_agent_id === null && $actor->role === TicketPolicy::AGENT) {
                    $updates += ['assigned_agent_id' => $actor->id, 'assigned_agent_email' => $agentEmail];
                    Timeline::append($id, EntryKind::Event, $actor->id, $actor->role, null, true, 'assigned', ['to' => $actor->id]);
                }
            }
            if ($updates !== []) {
                DB::table('tickets')->where('id', $id)->update($updates + ['updated_at' => $now]);
            }
        }

        $fresh = DB::table('tickets')->where('id', $id)->first();

        return [$entry, is_object($fresh) ? $fresh : $ticket];
    }

    /** @phpstan-impure reads the current row: never reuse an earlier result */
    private function existing(string $ticketId, string $clientMessageId): ?object
    {
        $row = DB::table('ticket_entries')->where('ticket_id', $ticketId)->where('client_message_id', $clientMessageId)->first();

        return is_object($row) ? $row : null;
    }

    private function replay(object $existing, CurrentUser $actor, string $body, bool $internal): object
    {
        if ((string) $existing->author_id !== $actor->id || (string) $existing->body !== $body || (bool) $existing->is_internal !== $internal) {
            throw TicketProblem::idReuse('client-message-id-reuse');
        }

        return $existing;
    }
}
