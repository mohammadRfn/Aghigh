<?php

declare(strict_types=1);

namespace Modules\Ticketing\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Contracts\CurrentUser;
use Modules\Identity\Contracts\UserDirectory;
use Modules\Ticketing\Enums\EntryKind;
use Modules\Ticketing\Enums\TicketPriority;
use Modules\Ticketing\Enums\TicketStatus;
use Modules\Ticketing\Exceptions\TicketProblem;
use Modules\Ticketing\Policies\TicketPolicy;
use Modules\Ticketing\Support\Sql;
use Modules\Ticketing\Support\Text;
use Modules\Ticketing\Support\TicketLog;
use Modules\Ticketing\Support\TicketTime;
use Modules\Ticketing\Support\Timeline;
use RuntimeException;
use Throwable;

/**
 * POST /tickets. A customer or an administrator opens a ticket for the support team.
 * Idempotent on (requester, client_request_id): a retry with the same content answers the existing ticket (200);
 * the same id with other content is 409 client-request-id-reuse. The unique violation of a race is caught OUTSIDE
 * the transaction (it aborts the whole Postgres transaction), like Chat's SendMessage.
 */
final class OpenTicket
{
    public function __construct(
        private readonly TicketPolicy $policy,
        private readonly UserDirectory $users,
    ) {}

    /** @return array{0: object, 1: bool} [ticket row, created] */
    public function __invoke(CurrentUser $actor, string $subject, string $body, string $category, ?string $priority, string $clientRequestId): array
    {
        if (! $this->policy->canCreate($actor)) {
            throw TicketProblem::forbidden('Only customers and administrators can open tickets.');
        }
        $subject = Text::require('subject', Text::line($subject), (int) config('ticketing.subject_max_chars', 200));
        $body = Text::require('body', Text::body($body), (int) config('ticketing.body_max_chars', 5000));
        $priority ??= TicketPriority::Normal->value;
        if (! $this->policy->isAdmin($actor) && ! in_array($priority, TicketPriority::requesterChoices(), true)) {
            throw ValidationException::withMessages(['priority' => ['This priority is reserved for staff.']]);
        }

        if (($existing = $this->existing($actor->id, $clientRequestId)) !== null) {
            return [$this->replay($existing, $subject, $category, $body), false];
        }

        $max = (int) config('ticketing.open_per_requester_max', 20);
        if ($max > 0 && DB::table('tickets')->where('requester_id', $actor->id)->whereIn('status', TicketStatus::active())->count() >= $max) {
            throw TicketProblem::limitReached();
        }

        $email = $this->users->emailOf($actor->id); // outside the transaction: no remote work while a lock is held

        try {
            $ticket = DB::transaction(fn (): object => $this->persist($actor, $subject, $body, $category, $priority, $clientRequestId, $email));
        } catch (Throwable $error) {
            if (! Sql::isUniqueViolation($error) || ($existing = $this->existing($actor->id, $clientRequestId)) === null) {
                throw $error;
            }

            return [$this->replay($existing, $subject, $category, $body), false];
        }
        TicketLog::audit('ticket_opened', (string) $ticket->id, $actor->id, ['role' => $actor->role, 'priority' => $priority, 'category' => $category]);

        return [$ticket, true];
    }

    private function persist(CurrentUser $actor, string $subject, string $body, string $category, string $priority, string $clientRequestId, ?string $email): object
    {
        $counter = Sql::returning("UPDATE ticket_counters SET value = value + 1 WHERE name = 'tickets' RETURNING value", []);
        if ($counter === null) {
            throw new RuntimeException('ticket_counters has no tickets row.');
        }
        $now = TicketTime::nowDb();
        $id = (string) Str::uuid7();

        DB::table('tickets')->insert([
            'id' => $id,
            'number' => (int) $counter->value,
            'requester_id' => $actor->id,
            'requester_role' => $actor->role,
            'requester_email' => $email,
            'client_request_id' => $clientRequestId,
            'subject' => $subject,
            'category' => $category,
            'priority' => $priority,
            'status' => TicketStatus::Open->value,
            'last_seq' => 0,
            'first_response_due_at' => Timeline::firstResponseDue($now, $priority),
            'last_activity_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        Timeline::append($id, EntryKind::Message, $actor->id, $actor->role, $body, false);

        return DB::table('tickets')->where('id', $id)->first() ?? throw TicketProblem::notFound();
    }

    /** @phpstan-impure reads the current row: never reuse an earlier result */
    private function existing(string $requesterId, string $clientRequestId): ?object
    {
        $row = DB::table('tickets')->where('requester_id', $requesterId)->where('client_request_id', $clientRequestId)->first();

        return is_object($row) ? $row : null;
    }

    private function replay(object $existing, string $subject, string $category, string $body): object
    {
        $first = DB::table('ticket_entries')->where('ticket_id', (string) $existing->id)->where('seq', 1)->value('body');
        if ((string) $existing->subject !== $subject || (string) $existing->category !== $category || (string) $first !== $body) {
            throw TicketProblem::idReuse('client-request-id-reuse');
        }

        return $existing;
    }
}
