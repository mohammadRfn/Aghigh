<?php

declare(strict_types=1);

namespace Modules\Ticketing\Http\Resources;

use Carbon\CarbonImmutable;
use Modules\Ticketing\Enums\TicketStatus;
use Modules\Ticketing\Support\TicketTime;

/** Wire shapes (docs/ticketing.md). Staff see more than the requester; the requester never sees agent identities. */
final class TicketPresenter
{
    /** @return array<string, mixed> */
    public static function ticket(object $row, bool $staff): array
    {
        $status = (string) $row->status;
        $data = [
            'id' => (string) $row->id,
            'number' => (int) $row->number,
            'subject' => (string) $row->subject,
            'category' => (string) $row->category,
            'priority' => (string) $row->priority,
            'status' => $status,
            // who has to act next: "staff" (open), "requester" (pending) or null (resolved, closed)
            'awaiting' => match ($status) {
                TicketStatus::Open->value => 'staff',
                TicketStatus::Pending->value => 'requester',
                default => null,
            },
            'last_seq' => (int) $row->last_seq,
            'rating' => $row->rating === null ? null : (int) $row->rating,
            'rating_comment' => $row->rating_comment === null ? null : (string) $row->rating_comment,
            'created_at' => TicketTime::wire($row->created_at),
            'updated_at' => TicketTime::wire($row->updated_at),
            'last_activity_at' => TicketTime::wire($row->last_activity_at),
            'resolved_at' => TicketTime::wire($row->resolved_at),
            'closed_at' => TicketTime::wire($row->closed_at),
            'closed_by' => $row->closed_by_role === null ? null : (string) $row->closed_by_role,
        ];
        if (! $staff) {
            return $data;
        }

        return $data + [
            'requester_id' => (string) $row->requester_id,
            'requester_role' => (string) $row->requester_role,
            'requester_email' => $row->requester_email === null ? null : (string) $row->requester_email,
            'assigned_agent_id' => $row->assigned_agent_id === null ? null : (string) $row->assigned_agent_id,
            'assigned_agent_email' => $row->assigned_agent_email === null ? null : (string) $row->assigned_agent_email,
            'first_response_due_at' => TicketTime::wire($row->first_response_due_at),
            'first_responded_at' => TicketTime::wire($row->first_responded_at),
            'overdue' => self::overdue($row),
        ];
    }

    /** No staff answer yet, still active, and past the first-response target. */
    public static function overdue(object $row): bool
    {
        return $row->first_responded_at === null
            && $row->first_response_due_at !== null
            && in_array((string) $row->status, [TicketStatus::Open->value, TicketStatus::Pending->value], true)
            && CarbonImmutable::parse((string) $row->first_response_due_at)->isPast();
    }

    /**
     * Requesters get message and public event lines only (no notes, no internal events, no ids of staff).
     *
     * @return array<string, mixed>
     */
    public static function entry(object $row, bool $staff, string $requesterId): array
    {
        $data = [
            'id' => (string) $row->id,
            'ticket_id' => (string) $row->ticket_id,
            'seq' => (int) $row->seq,
            'kind' => (string) $row->kind,
            'author_role' => (string) $row->author_role,
            // lets a requester tell their own lines from the team's without learning anybody's id
            'from_requester' => $row->author_id !== null && (string) $row->author_id === $requesterId,
            'body' => $row->body === null ? null : (string) $row->body,
            'event' => $row->event === null ? null : (string) $row->event,
            'meta' => self::meta($row, $staff),
            'client_message_id' => $row->client_message_id === null ? null : (string) $row->client_message_id,
            'created_at' => TicketTime::wire($row->created_at),
        ];
        if ($staff) {
            $data['internal'] = (bool) $row->is_internal;
            $data['author_id'] = $row->author_id === null ? null : (string) $row->author_id;
        }

        return $data;
    }

    /** @return array<string, mixed>|null */
    private static function meta(object $row, bool $staff): ?array
    {
        if ($row->meta === null) {
            return null;
        }
        $meta = is_string($row->meta) ? json_decode($row->meta, true) : (array) $row->meta;
        if (! is_array($meta)) {
            return null;
        }

        // Public events carry status words and the close reason only; ids stay staff-side.
        return $staff ? $meta : array_intersect_key($meta, array_flip(['from', 'to', 'by', 'reason']));
    }
}
