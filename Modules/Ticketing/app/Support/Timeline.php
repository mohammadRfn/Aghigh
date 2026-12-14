<?php

declare(strict_types=1);

namespace Modules\Ticketing\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Ticketing\Enums\EntryKind;
use Modules\Ticketing\Exceptions\TicketProblem;

/**
 * Appends to a ticket's timeline. Must run inside a transaction: the UPDATE ... RETURNING takes the ticket row
 * lock, which serializes writers per ticket and makes `seq` gapless (a rollback rolls the counter back too).
 */
final class Timeline
{
    /** @param array<string, mixed> $meta */
    public static function append(
        string $ticketId,
        EntryKind $kind,
        ?string $authorId,
        ?string $authorRole,
        ?string $body,
        bool $internal,
        ?string $event = null,
        array $meta = [],
        ?string $clientMessageId = null,
    ): object {
        $now = TicketTime::nowDb();
        $row = Sql::returning(
            'UPDATE tickets SET last_seq = last_seq + 1, last_activity_at = ?, updated_at = ? WHERE id = ? RETURNING last_seq',
            [$now, $now, $ticketId],
        );
        if ($row === null) {
            throw TicketProblem::notFound();
        }

        $entry = [
            'id' => (string) Str::uuid7(),
            'ticket_id' => $ticketId,
            'seq' => (int) $row->last_seq,
            'kind' => $kind->value,
            'is_internal' => $internal,
            'author_id' => $authorId,
            'author_role' => $authorRole ?? 'system',
            'body' => $body,
            'event' => $event,
            'meta' => $meta === [] ? null : json_encode($meta, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'client_message_id' => $clientMessageId,
            'created_at' => $now,
        ];
        DB::table('ticket_entries')->insert($entry);

        return (object) $entry;
    }

    /** First response target for a priority, counted from the ticket's creation time. */
    public static function firstResponseDue(string $createdAt, string $priority): string
    {
        $minutes = (int) config("ticketing.first_response_minutes.{$priority}", 1440);

        return TicketTime::db(CarbonImmutable::parse($createdAt)->addMinutes($minutes));
    }
}
