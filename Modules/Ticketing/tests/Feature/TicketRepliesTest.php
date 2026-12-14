<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\ChatTesting;
use Tests\Support\TicketingTesting;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    TicketingTesting::configure();
    $this->customer = TicketingTesting::user('customer');
    $this->agent = TicketingTesting::user('support_agent');
    $this->admin = TicketingTesting::user('admin');
    $this->ticket = TicketingTesting::open($this, $this->customer);
    $this->status = fn (): string => (string) DB::table('tickets')->where('id', $this->ticket)->value('status');
});

it('moves the ticket to pending on the first staff reply, stamps it and assigns the agent', function (): void {
    $response = TicketingTesting::reply($this, $this->agent, $this->ticket, 'سلام، بررسی می‌کنم')->assertCreated()
        ->assertJsonPath('data.seq', 2)->assertJsonPath('data.author_role', 'support_agent')
        ->assertJsonPath('meta.ticket.status', 'pending')->assertJsonPath('meta.ticket.awaiting', 'requester');
    $ticket = DB::table('tickets')->where('id', $this->ticket)->first();

    expect($ticket->first_responded_at)->not->toBeNull()
        ->and($ticket->assigned_agent_id)->toBe($this->agent['id'])
        ->and($response->json('meta.ticket.assigned_agent_id'))->toBe($this->agent['id']);
});

it('tells a requester which lines are their own without exposing ids', function (): void {
    TicketingTesting::reply($this, $this->agent, $this->ticket, 'from the team')->assertCreated()->assertJsonPath('data.from_requester', false);
    $entries = $this->withToken($this->customer['token'])->getJson("/api/v1/tickets/{$this->ticket}/entries")->assertOk()->json('data');

    expect(collect($entries)->pluck('from_requester')->all())->toBe([true, false])
        ->and($entries[1])->not->toHaveKey('author_id');
});

it('does not assign the ticket to a replying administrator', function (): void {
    TicketingTesting::reply($this, $this->admin, $this->ticket)->assertCreated();
    expect(DB::table('tickets')->where('id', $this->ticket)->value('assigned_agent_id'))->toBeNull()
        ->and(($this->status)())->toBe('pending');
});

it('reopens a pending ticket when the customer answers', function (): void {
    TicketingTesting::reply($this, $this->agent, $this->ticket)->assertCreated();
    TicketingTesting::reply($this, $this->customer, $this->ticket, 'ممنون، هنوز مشکل دارم')->assertCreated()->assertJsonPath('meta.ticket.status', 'open');
    expect(($this->status)())->toBe('open');
});

it('lets staff set the status with the reply and shows the change as a public event', function (): void {
    TicketingTesting::reply($this, $this->agent, $this->ticket, 'مشکل برطرف شد', ['status' => 'resolved'])->assertCreated()->assertJsonPath('meta.ticket.status', 'resolved');
    $entries = $this->withToken($this->customer['token'])->getJson("/api/v1/tickets/{$this->ticket}/entries")->assertOk()->json('data');

    expect(collect($entries)->pluck('kind')->all())->toBe(['message', 'message', 'event'])
        ->and($entries[2]['event'])->toBe('status_changed')->and($entries[2]['meta'])->toBe(['from' => 'open', 'to' => 'resolved'])
        ->and(DB::table('tickets')->where('id', $this->ticket)->value('resolved_at'))->not->toBeNull();
});

it('reopens a resolved ticket when the customer replies and clears resolved_at', function (): void {
    TicketingTesting::reply($this, $this->agent, $this->ticket, 'done', ['status' => 'resolved'])->assertCreated();
    TicketingTesting::reply($this, $this->customer, $this->ticket, 'نه، هنوز نشده')->assertCreated()->assertJsonPath('meta.ticket.status', 'open');
    expect(DB::table('tickets')->where('id', $this->ticket)->value('resolved_at'))->toBeNull();
    $events = collect($this->withToken($this->customer['token'])->getJson("/api/v1/tickets/{$this->ticket}/entries")->json('data'))->where('kind', 'event')->pluck('event')->all();
    expect($events)->toBe(['status_changed', 'reopened']);
});

it('keeps a resolved ticket resolved when staff add a plain reply, without moving resolved_at', function (): void {
    TicketingTesting::reply($this, $this->agent, $this->ticket, 'done', ['status' => 'resolved'])->assertCreated();
    $at = DB::table('tickets')->where('id', $this->ticket)->value('resolved_at');
    TicketingTesting::reply($this, $this->agent, $this->ticket, 'one more thing')->assertCreated()->assertJsonPath('meta.ticket.status', 'resolved');
    expect(DB::table('tickets')->where('id', $this->ticket)->value('resolved_at'))->toBe($at);
});

it('keeps internal notes away from the requester and never changes the status', function (): void {
    TicketingTesting::reply($this, $this->agent, $this->ticket, 'نکته داخلی', ['internal' => true])->assertCreated()
        ->assertJsonPath('data.kind', 'note')->assertJsonPath('data.internal', true)->assertJsonPath('meta.ticket.status', 'open');
    $customer = $this->withToken($this->customer['token'])->getJson("/api/v1/tickets/{$this->ticket}/entries")->assertOk();
    $staff = $this->withToken($this->agent['token'])->getJson("/api/v1/tickets/{$this->ticket}/entries")->assertOk();

    expect($customer->json('data'))->toHaveCount(1)->and($customer->json('data.0'))->not->toHaveKey('internal')->and($customer->json('data.0'))->not->toHaveKey('author_id')
        ->and($staff->json('data'))->toHaveCount(2);
    expect(DB::table('tickets')->where('id', $this->ticket)->value('first_responded_at'))->toBeNull();
    TicketingTesting::reply($this, $this->agent, $this->ticket, 'x', ['internal' => true, 'status' => 'resolved'])->assertStatus(422);
});

it('refuses internal notes and status changes from the requester', function (): void {
    TicketingTesting::reply($this, $this->customer, $this->ticket, 'note', ['internal' => true])->assertForbidden();
    TicketingTesting::reply($this, $this->customer, $this->ticket, 'x', ['status' => 'resolved'])->assertForbidden();
    expect(DB::table('ticket_entries')->count())->toBe(1);
});

it('replays the same client_message_id and rejects it with another body', function (): void {
    $key = TicketingTesting::key();
    $first = TicketingTesting::reply($this, $this->customer, $this->ticket, 'سلام', ['client_message_id' => $key])->assertCreated();
    TicketingTesting::reply($this, $this->customer, $this->ticket, 'سلام', ['client_message_id' => $key])->assertOk()->assertJsonPath('data.id', $first->json('data.id'));
    TicketingTesting::reply($this, $this->customer, $this->ticket, 'something else', ['client_message_id' => $key])->assertStatus(409)
        ->assertJsonPath('type', fn (string $type): bool => str_ends_with($type, 'client-message-id-reuse'));
    expect(DB::table('ticket_entries')->where('ticket_id', $this->ticket)->count())->toBe(2)
        ->and((int) DB::table('tickets')->where('id', $this->ticket)->value('last_seq'))->toBe(2);
});

it('validates the reply', function (array $override): void {
    TicketingTesting::reply($this, $this->customer, $this->ticket, $override['body'] ?? 'ok', $override)->assertStatus(422);
})->with([
    'empty' => [['body' => '']],
    'whitespace only' => [['body' => "  \n\t "]],
    'too long' => [['body' => str_repeat('a', 5001)]],
    'key too short' => [['client_message_id' => 'short']],
    'bad status' => [['status' => 'closed']],
]);

it('refuses replies on a closed ticket', function (): void {
    $this->withToken($this->customer['token'])->postJson("/api/v1/tickets/{$this->ticket}/close")->assertOk();
    TicketingTesting::reply($this, $this->customer, $this->ticket)->assertStatus(409)->assertJsonPath('type', fn (string $type): bool => str_ends_with($type, 'ticket-closed'));
    TicketingTesting::reply($this, $this->agent, $this->ticket)->assertStatus(409);
});

it('allocates gapless sequence numbers across replies and events', function (): void {
    TicketingTesting::reply($this, $this->agent, $this->ticket, 'a', ['status' => 'resolved'])->assertCreated();
    TicketingTesting::reply($this, $this->customer, $this->ticket, 'b')->assertCreated();
    $seqs = DB::table('ticket_entries')->where('ticket_id', $this->ticket)->orderBy('seq')->pluck('seq')->map(fn ($seq): int => (int) $seq)->all();
    expect($seqs)->toBe(range(1, count($seqs)))->and((int) DB::table('tickets')->where('id', $this->ticket)->value('last_seq'))->toBe(count($seqs));
});

it('pages the timeline with after_seq and rejects a limit above the maximum', function (): void {
    foreach (range(1, 4) as $ignored) {
        TicketingTesting::reply($this, $this->customer, $this->ticket)->assertCreated();
    }
    $first = $this->withToken($this->customer['token'])->getJson("/api/v1/tickets/{$this->ticket}/entries?limit=2")->assertOk();
    expect($first->json('data.*.seq'))->toBe([1, 2])->and($first->json('meta.has_more'))->toBeTrue()->and($first->json('meta.last_seq'))->toBe(2);
    $rest = $this->withToken($this->customer['token'])->getJson("/api/v1/tickets/{$this->ticket}/entries?after_seq=2")->assertOk();
    expect($rest->json('data.*.seq'))->toBe([3, 4, 5])->and($rest->json('meta.has_more'))->toBeFalse();
    $this->withToken($this->customer['token'])->getJson("/api/v1/tickets/{$this->ticket}/entries?limit=999")->assertStatus(422);
});

it('never writes ticket text or e-mail addresses to any log', function (): void {
    ChatTesting::captureLogs();
    $secret = 'راز-محرمانه-'.bin2hex(random_bytes(4));
    $id = TicketingTesting::open($this, $this->customer, ['subject' => $secret.' subject', 'body' => $secret.' body']);
    TicketingTesting::reply($this, $this->agent, $id, $secret.' reply')->assertCreated();
    TicketingTesting::reply($this, $this->agent, $id, $secret.' note', ['internal' => true])->assertCreated();
    $this->withToken($this->customer['token'])->postJson("/api/v1/tickets/{$id}/close", ['reason' => $secret.' reason'])->assertOk();

    $logged = json_encode(ChatTesting::records(), JSON_UNESCAPED_UNICODE);
    expect($logged)->not->toContain($secret)->and($logged)->not->toContain('@');
});
