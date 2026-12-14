<?php

declare(strict_types=1);

namespace Modules\Ticketing\Http\Controllers;

use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Modules\Identity\Contracts\CurrentUser;
use Modules\Ticketing\Actions\ReplyToTicket;
use Modules\Ticketing\Exceptions\TicketProblem;
use Modules\Ticketing\Http\Requests\ListEntriesRequest;
use Modules\Ticketing\Http\Requests\ReplyRequest;
use Modules\Ticketing\Http\Resources\TicketPresenter;
use Modules\Ticketing\Policies\TicketPolicy;

#[Group('Ticketing')]
final class EntryController
{
    public function __construct(private readonly TicketPolicy $policy) {}

    /** The timeline in ascending order; ?after_seq=N pages forward. Requesters never receive notes or internal events. */
    public function index(ListEntriesRequest $request, string $ticket, CurrentUser $actor): JsonResponse
    {
        $row = $this->policy->find($actor, $ticket) ?? throw TicketProblem::notFound();
        $staffView = $this->policy->actsAsStaff($actor, $row);
        $limit = $request->limit();

        $query = DB::table('ticket_entries')->where('ticket_id', (string) $row->id)->where('seq', '>', $request->afterSeq());
        if (! $staffView) {
            $query->where('is_internal', false);
        }
        $rows = $query->orderBy('seq')->limit($limit + 1)->get()->all();
        $page = array_slice($rows, 0, $limit);
        $last = end($page);

        return new JsonResponse([
            'data' => array_map(fn (object $entry): array => TicketPresenter::entry($entry, $staffView, (string) $row->requester_id), $page),
            'meta' => [
                'limit' => $limit,
                'has_more' => count($rows) > $limit,
                'last_seq' => $last === false ? $request->afterSeq() : (int) $last->seq,
            ],
        ]);
    }

    public function store(ReplyRequest $request, string $ticket, CurrentUser $actor, ReplyToTicket $reply): JsonResponse
    {
        [$entry, $fresh, $created] = $reply($actor, $ticket, $request->body(), $request->clientMessageId(), $request->internal(), $request->status());
        $staffView = $this->policy->actsAsStaff($actor, $fresh);
        $ticketData = TicketPresenter::ticket($fresh, $staffView) + ['can' => $this->policy->abilities($actor, $fresh)];

        return new JsonResponse(['data' => TicketPresenter::entry($entry, $staffView, (string) $fresh->requester_id), 'meta' => ['ticket' => $ticketData]], $created ? 201 : 200);
    }
}
