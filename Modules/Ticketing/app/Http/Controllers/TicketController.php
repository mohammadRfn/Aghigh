<?php

declare(strict_types=1);

namespace Modules\Ticketing\Http\Controllers;

use Dedoc\Scramble\Attributes\Group;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Modules\Identity\Contracts\CurrentUser;
use Modules\Ticketing\Actions\AssignTicket;
use Modules\Ticketing\Actions\CloseTicket;
use Modules\Ticketing\Actions\ListTickets;
use Modules\Ticketing\Actions\ManageTicket;
use Modules\Ticketing\Actions\OpenTicket;
use Modules\Ticketing\Actions\RateTicket;
use Modules\Ticketing\Actions\ReopenTicket;
use Modules\Ticketing\Enums\TicketStatus;
use Modules\Ticketing\Exceptions\TicketProblem;
use Modules\Ticketing\Http\Requests\AssignRequest;
use Modules\Ticketing\Http\Requests\CloseRequest;
use Modules\Ticketing\Http\Requests\ListTicketsRequest;
use Modules\Ticketing\Http\Requests\RateRequest;
use Modules\Ticketing\Http\Requests\StoreTicketRequest;
use Modules\Ticketing\Http\Requests\UpdateTicketRequest;
use Modules\Ticketing\Http\Resources\TicketPresenter;
use Modules\Ticketing\Policies\TicketPolicy;
use Modules\Ticketing\Support\TicketTime;

#[Group('Ticketing')]
final class TicketController
{
    public function __construct(private readonly TicketPolicy $policy) {}

    public function index(ListTicketsRequest $request, CurrentUser $actor, ListTickets $list): JsonResponse
    {
        [$page, $more] = $list($actor, $request);
        $last = end($page);

        return new JsonResponse([
            'data' => array_map(fn (object $row): array => $this->view($actor, $row, false), $page),
            'meta' => [
                'per_page' => $request->perPage(),
                'next_cursor' => $more && $last !== false ? ListTicketsRequest::encodeCursor((string) $last->id) : null,
            ],
        ]);
    }

    public function store(StoreTicketRequest $request, CurrentUser $actor, OpenTicket $open): JsonResponse
    {
        [$row, $created] = $open($actor, $request->subject(), $request->body(), $request->category(), $request->priority(), $request->clientRequestId());

        return new JsonResponse(['data' => $this->view($actor, $row)], $created ? 201 : 200, [
            'Location' => route('api.v1.ticketing.tickets.show', ['ticket' => $row->id], false),
        ]);
    }

    public function show(string $ticket, CurrentUser $actor): JsonResponse
    {
        $row = $this->policy->find($actor, $ticket) ?? throw TicketProblem::notFound();

        return new JsonResponse(['data' => $this->view($actor, $row)]);
    }

    public function update(UpdateTicketRequest $request, string $ticket, CurrentUser $actor, ManageTicket $manage): JsonResponse
    {
        $row = $manage($actor, $ticket, $request->field('priority'), $request->field('category'), $request->field('status'));

        return new JsonResponse(['data' => $this->view($actor, $row)]);
    }

    public function assign(AssignRequest $request, string $ticket, CurrentUser $actor, AssignTicket $assign): JsonResponse
    {
        return new JsonResponse(['data' => $this->view($actor, $assign($actor, $ticket, $request->agent()))]);
    }

    public function close(CloseRequest $request, string $ticket, CurrentUser $actor, CloseTicket $close): JsonResponse
    {
        return new JsonResponse(['data' => $this->view($actor, $close($actor, $ticket, $request->reason()))]);
    }

    public function reopen(string $ticket, CurrentUser $actor, ReopenTicket $reopen): JsonResponse
    {
        return new JsonResponse(['data' => $this->view($actor, $reopen($actor, $ticket))]);
    }

    public function rate(RateRequest $request, string $ticket, CurrentUser $actor, RateTicket $rate): JsonResponse
    {
        return new JsonResponse(['data' => $this->view($actor, $rate($actor, $ticket, $request->rating(), $request->comment()))]);
    }

    /** Counters for the desk header (staff) and "my tickets" tabs (everyone who can open tickets). */
    public function summary(CurrentUser $actor): JsonResponse
    {
        $staff = $this->policy->isStaff($actor);
        $data = ['mine' => $this->counts(DB::table('tickets')->where('requester_id', $actor->id)), 'desk' => null];

        if ($staff) {
            $active = [TicketStatus::Open->value, TicketStatus::Pending->value];
            $data['desk'] = $this->counts(DB::table('tickets')) + [
                'queue' => DB::table('tickets')->whereNull('assigned_agent_id')->whereIn('status', $active)->count(),
                'assigned_to_me' => DB::table('tickets')->where('assigned_agent_id', $actor->id)->whereIn('status', $active)->count(),
                'overdue' => DB::table('tickets')->whereNull('first_responded_at')->where('first_response_due_at', '<', TicketTime::nowDb())->whereIn('status', $active)->count(),
            ];
        }

        return new JsonResponse(['data' => $data]);
    }

    /** @return array<string, int> */
    private function counts(Builder $query): array
    {
        $rows = $query->selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status');
        $counts = [];
        foreach (TicketStatus::values() as $status) {
            $counts[$status] = (int) ($rows[$status] ?? 0);
        }

        return $counts;
    }

    /** @return array<string, mixed> */
    private function view(CurrentUser $actor, object $row, bool $withAbilities = true): array
    {
        $staffView = $this->policy->actsAsStaff($actor, $row);
        $data = TicketPresenter::ticket($row, $staffView);
        if ($withAbilities) {
            $data['can'] = $this->policy->abilities($actor, $row);
        }

        return $data;
    }
}
