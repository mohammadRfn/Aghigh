<?php

declare(strict_types=1);

namespace Modules\Ticketing\Actions;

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

/** POST /tickets/{id}/rating: the requester rates the support once, after the ticket is resolved or closed. */
final class RateTicket
{
    public function __construct(private readonly TicketPolicy $policy) {}

    public function __invoke(CurrentUser $actor, string $ticketId, int $rating, ?string $comment): object
    {
        $ticket = $this->policy->find($actor, $ticketId) ?? throw TicketProblem::notFound();
        if (! $this->policy->isRequester($actor, $ticket)) {
            throw TicketProblem::forbidden('Only the person who opened the ticket can rate it.');
        }
        $comment = $comment === null ? null : Text::body($comment);
        $comment = $comment === '' ? null : $comment;
        if ($comment !== null) {
            Text::require('comment', $comment, (int) config('ticketing.rating_comment_max_chars', 500));
        }
        $id = (string) $ticket->id;

        $result = DB::transaction(function () use ($actor, $id, $rating, $comment): object {
            $ticket = DB::table('tickets')->where('id', $id)->lockForUpdate()->first();
            if (! is_object($ticket)) {
                throw TicketProblem::notFound();
            }
            if (! in_array((string) $ticket->status, [TicketStatus::Resolved->value, TicketStatus::Closed->value], true)) {
                throw TicketProblem::notRateable();
            }
            if ($ticket->rating !== null) {
                throw TicketProblem::alreadyRated();
            }
            $now = TicketTime::nowDb();
            DB::table('tickets')->where('id', $id)->update(['rating' => $rating, 'rating_comment' => $comment, 'rated_at' => $now, 'updated_at' => $now]);
            Timeline::append($id, EntryKind::Event, $actor->id, $actor->role, null, true, 'rated', ['rating' => $rating]);

            return DB::table('tickets')->where('id', $id)->first() ?? throw TicketProblem::notFound();
        });
        TicketLog::audit('ticket_rated', $id, $actor->id, ['rating' => $rating]);

        return $result;
    }
}
