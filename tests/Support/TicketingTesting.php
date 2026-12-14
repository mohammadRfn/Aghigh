<?php

declare(strict_types=1);

namespace Tests\Support;

/** Ticketing test helpers. Lives in tests/Support so Ticketing tests never touch Identity internals directly. */
final class TicketingTesting
{
    public static function configure(): void
    {
        IdentityTesting::configure();
        config(['ticketing.open_per_requester_max' => 20, 'ticketing.auto_close_resolved_after_days' => 7]);
    }

    /** @return array{id: string, token: string, role: string} */
    public static function user(string $role = 'customer'): array
    {
        return Actors::user($role) + ['role' => $role];
    }

    public static function key(): string
    {
        return 'tk_'.bin2hex(random_bytes(10));
    }

    /** @return array<string, string> */
    public static function payload(array $overrides = []): array
    {
        return $overrides + [
            'subject' => 'سفارش من نرسیده',
            'body' => 'سفارش هفته پیش را ثبت کردم و هنوز نرسیده است.',
            'category' => 'order',
            'client_request_id' => self::key(),
        ];
    }

    /** Opens a ticket as `$user` through the API and answers its id. @param array<string, string> $overrides */
    public static function open(object $test, array $user, array $overrides = []): string
    {
        return (string) $test->withToken($user['token'])->postJson('/api/v1/tickets', self::payload($overrides))->assertCreated()->json('data.id');
    }

    /** Posts a reply or note as `$user` and answers the response. */
    public static function reply(object $test, array $user, string $ticket, string $body = 'پاسخ', array $extra = []): mixed
    {
        return $test->withToken($user['token'])->postJson("/api/v1/tickets/{$ticket}/entries", $extra + ['body' => $body, 'client_message_id' => self::key()]);
    }
}
