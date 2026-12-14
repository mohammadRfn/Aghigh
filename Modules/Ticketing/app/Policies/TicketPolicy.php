<?php

declare(strict_types=1);

namespace Modules\Ticketing\Policies;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Identity\Contracts\CurrentUser;
use Modules\Ticketing\Enums\TicketStatus;

/**
 * Who may see and act on a ticket. Fed only by Identity's CurrentUser contract (id, role, emailVerified).
 * - requester (customer or admin who opened it): their own tickets, as a requester, even when they are an admin
 * - support_agent and admin: every ticket they did not open themselves, as staff
 * A malformed, unknown or foreign id all resolve to null: callers answer the same 404 (no existence leak).
 */
final class TicketPolicy
{
    public const CUSTOMER = 'customer';

    public const AGENT = 'support_agent';

    public const ADMIN = 'admin';

    public function find(CurrentUser $actor, string $id): ?object
    {
        if (! Str::isUuid($id)) {
            return null;
        }
        $row = DB::table('tickets')->where('id', strtolower($id))->first();

        return is_object($row) && $this->canView($actor, $row) ? $row : null;
    }

    public function canView(CurrentUser $actor, object $ticket): bool
    {
        return $this->isRequester($actor, $ticket) || $this->isStaff($actor);
    }

    public function canCreate(CurrentUser $actor): bool
    {
        return in_array($actor->role, [self::CUSTOMER, self::ADMIN], true);
    }

    public function isStaff(CurrentUser $actor): bool
    {
        return in_array($actor->role, [self::AGENT, self::ADMIN], true);
    }

    public function isAdmin(CurrentUser $actor): bool
    {
        return $actor->role === self::ADMIN;
    }

    public function isRequester(CurrentUser $actor, object $ticket): bool
    {
        return (string) $ticket->requester_id === $actor->id;
    }

    /** Acting as staff on this ticket: staff, and not the person who opened it. */
    public function actsAsStaff(CurrentUser $actor, object $ticket): bool
    {
        return $this->isStaff($actor) && ! $this->isRequester($actor, $ticket);
    }

    public function isClosed(object $ticket): bool
    {
        return (string) $ticket->status === TicketStatus::Closed->value;
    }

    /**
     * What this actor may do with this ticket right now; the client renders buttons from it, the actions enforce it.
     *
     * @return array<string, bool>
     */
    public function abilities(CurrentUser $actor, object $ticket): array
    {
        $open = ! $this->isClosed($ticket);
        $requester = $this->isRequester($actor, $ticket);
        $staff = $this->actsAsStaff($actor, $ticket);
        $status = (string) $ticket->status;

        return [
            'reply' => $open && ($requester || $staff),
            'note' => $open && $staff,
            'set_status' => $open && $staff,
            'set_priority' => $open && $staff,
            'assign' => $open && $staff,
            'assign_others' => $open && $staff && $this->isAdmin($actor),
            'close' => $open && ($requester || $staff),
            'reopen' => $status === TicketStatus::Resolved->value && ($requester || $staff),
            'rate' => $requester && in_array($status, [TicketStatus::Resolved->value, TicketStatus::Closed->value], true) && $ticket->rating === null,
        ];
    }
}
