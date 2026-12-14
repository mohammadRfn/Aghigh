<?php

declare(strict_types=1);

namespace Modules\Ticketing\Actions;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Modules\Identity\Contracts\CurrentUser;
use Modules\Ticketing\Enums\TicketStatus;
use Modules\Ticketing\Exceptions\TicketProblem;
use Modules\Ticketing\Http\Requests\ListTicketsRequest;
use Modules\Ticketing\Policies\TicketPolicy;
use Modules\Ticketing\Support\Sql;
use Modules\Ticketing\Support\TicketTime;

/**
 * GET /tickets. Scopes: mine (tickets I opened: customers, administrators), assigned (to me), queue (unassigned and
 * active) and all (staff). Default: mine, or queue for a support agent. Keyset pagination, newest first.
 */
final class ListTickets
{
    public function __construct(private readonly TicketPolicy $policy) {}

    /** @return array{0: list<object>, 1: bool} [page rows, has more] */
    public function __invoke(CurrentUser $actor, ListTicketsRequest $request): array
    {
        $staff = $this->policy->isStaff($actor);
        $scope = $request->scope() ?? ($actor->role === TicketPolicy::AGENT ? 'queue' : 'mine');
        if (($scope === 'mine' && ! $this->policy->canCreate($actor)) || ($scope !== 'mine' && ! $staff)) {
            throw TicketProblem::forbidden('This list is not available for your role.');
        }
        $perPage = $request->perPage();

        $query = DB::table('tickets');
        match ($scope) {
            'mine' => $query->where('requester_id', $actor->id),
            'assigned' => $query->where('assigned_agent_id', $actor->id),
            'queue' => $query->whereNull('assigned_agent_id')->whereIn('status', [TicketStatus::Open->value, TicketStatus::Pending->value]),
            default => null,
        };
        foreach (['status' => $request->status(), 'priority' => $request->priority(), 'category' => $request->category()] as $column => $value) {
            if ($value !== null) {
                $query->where($column, $value);
            }
        }
        if ($staff && $request->overdue()) {
            $query->whereNull('first_responded_at')->where('first_response_due_at', '<', TicketTime::nowDb())
                ->whereIn('status', [TicketStatus::Open->value, TicketStatus::Pending->value]);
        }
        if (($text = $request->search()) !== null && $text !== '') {
            $this->search($query, $text, $staff && $scope !== 'mine');
        }
        if (($cursor = $request->cursor()) !== null) {
            $query->where('id', '<', $cursor);
        }

        $rows = $query->orderByDesc('id')->limit($perPage + 1)->get()->all();

        return [array_slice($rows, 0, $perPage), count($rows) > $perPage];
    }

    /** "#123" or "123" is a ticket number; anything else matches the subject (and, for staff, the requester e-mail) literally. */
    private function search(Builder $query, string $text, bool $staffView): void
    {
        if (preg_match('/^#?(\d{1,15})$/', $text, $match) === 1) {
            $query->where('number', (int) $match[1]);

            return;
        }
        $like = '%'.Sql::escapeLike(mb_strtolower($text)).'%';
        $query->where(function (Builder $inner) use ($like, $staffView): void {
            $inner->whereRaw("LOWER(subject) LIKE ? ESCAPE '\\'", [$like]);
            if ($staffView) {
                $inner->orWhereRaw("LOWER(requester_email) LIKE ? ESCAPE '\\'", [$like]);
            }
        });
    }
}
