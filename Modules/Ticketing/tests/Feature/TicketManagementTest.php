<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Ticketing\Jobs\CloseStaleResolvedTickets;
use Tests\Support\TicketingTesting;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    TicketingTesting::configure();
    $this->customer = TicketingTesting::user('customer');
    $this->agent = TicketingTesting::user('support_agent');
    $this->agent2 = TicketingTesting::user('support_agent');
    $this->admin = TicketingTesting::user('admin');
    $this->ticket = TicketingTesting::open($this, $this->customer);
    $this->row = fn (): object => DB::table('tickets')->where('id', $this->ticket)->first();
    $this->timeline = fn (array $user): array => $this->withToken($user['token'])->getJson("/api/v1/tickets/{$this->ticket}/entries")->json('data');
});

it('lets staff change priority, category and status, and records one event per change', function (): void {
    $this->withToken($this->agent['token'])->patchJson("/api/v1/tickets/{$this->ticket}", ['priority' => 'urgent', 'category' => 'payment', 'status' => 'pending'])
        ->assertOk()->assertJsonPath('data.priority', 'urgent')->assertJsonPath('data.category', 'payment')->assertJsonPath('data.status', 'pending');
    $events = collect(($this->timeline)($this->agent))->where('kind', 'event')->pluck('event')->all();
    expect($events)->toBe(['priority_changed', 'category_changed', 'status_changed']);
    // the requester only sees the public status line
    $public = collect(($this->timeline)($this->customer))->where('kind', 'event');
    expect($public->pluck('event')->all())->toBe(['status_changed']);
    // an unchanged value is not an event
    $this->withToken($this->agent['token'])->patchJson("/api/v1/tickets/{$this->ticket}", ['priority' => 'urgent'])->assertOk();
    expect(collect(($this->timeline)($this->agent))->where('kind', 'event'))->toHaveCount(3);
});

it('moves the first-response target with the priority until somebody answered', function (): void {
    $due = fn (): string => (string) ($this->row)()->first_response_due_at;
    $normal = $due();
    $this->withToken($this->agent['token'])->patchJson("/api/v1/tickets/{$this->ticket}", ['priority' => 'urgent'])->assertOk();
    expect($due())->not->toBe($normal)->and(strtotime($due()))->toBeLessThan(strtotime($normal));
    TicketingTesting::reply($this, $this->agent, $this->ticket)->assertCreated();
    $answered = $due();
    $this->withToken($this->agent['token'])->patchJson("/api/v1/tickets/{$this->ticket}", ['priority' => 'low'])->assertOk();
    expect($due())->toBe($answered);
});

it('refuses ticket changes for requesters and invalid payloads', function (): void {
    $this->withToken($this->customer['token'])->patchJson("/api/v1/tickets/{$this->ticket}", ['priority' => 'urgent'])->assertForbidden();
    foreach ([[], ['priority' => 'asap'], ['category' => 'nope'], ['status' => 'closed']] as $payload) {
        $this->withToken($this->agent['token'])->patchJson("/api/v1/tickets/{$this->ticket}", $payload)->assertStatus(422);
    }
});

it('lets an agent take a free ticket and release their own, but not take over', function (): void {
    $this->withToken($this->agent['token'])->postJson("/api/v1/tickets/{$this->ticket}/assign", ['agent_id' => 'me'])->assertOk()
        ->assertJsonPath('data.assigned_agent_id', $this->agent['id']);
    $this->withToken($this->agent2['token'])->postJson("/api/v1/tickets/{$this->ticket}/assign", ['agent_id' => 'me'])->assertForbidden();
    $this->withToken($this->agent2['token'])->postJson("/api/v1/tickets/{$this->ticket}/assign", ['agent_id' => null])->assertForbidden();
    $this->withToken($this->agent['token'])->postJson("/api/v1/tickets/{$this->ticket}/assign", ['agent_id' => $this->agent2['id']])->assertForbidden();
    $this->withToken($this->agent['token'])->postJson("/api/v1/tickets/{$this->ticket}/assign", ['agent_id' => null])->assertOk()->assertJsonPath('data.assigned_agent_id', null);
    $events = collect(($this->timeline)($this->agent))->where('kind', 'event')->pluck('event')->all();
    expect($events)->toBe(['assigned', 'unassigned'])->and(collect(($this->timeline)($this->customer))->where('kind', 'event'))->toHaveCount(0);
});

it('lets an administrator assign anybody on the staff and refuses everyone else', function (): void {
    $this->withToken($this->admin['token'])->postJson("/api/v1/tickets/{$this->ticket}/assign", ['agent_id' => $this->agent['id']])->assertOk()
        ->assertJsonPath('data.assigned_agent_id', $this->agent['id'])
        ->assertJsonPath('data.assigned_agent_email', DB::table('users')->where('id', $this->agent['id'])->value('email'));
    $this->withToken($this->admin['token'])->postJson("/api/v1/tickets/{$this->ticket}/assign", ['agent_id' => $this->agent2['id']])->assertOk()
        ->assertJsonPath('data.assigned_agent_id', $this->agent2['id']);
    $this->withToken($this->admin['token'])->postJson("/api/v1/tickets/{$this->ticket}/assign", ['agent_id' => $this->customer['id']])->assertStatus(422);
    $this->withToken($this->admin['token'])->postJson("/api/v1/tickets/{$this->ticket}/assign", ['agent_id' => '01900000-0000-7000-8000-0000000000aa'])->assertStatus(422);
    $this->withToken($this->admin['token'])->postJson("/api/v1/tickets/{$this->ticket}/assign", [])->assertStatus(422);
    $this->withToken($this->admin['token'])->postJson("/api/v1/tickets/{$this->ticket}/assign", ['agent_id' => 'someone'])->assertStatus(422);
    $this->withToken($this->customer['token'])->postJson("/api/v1/tickets/{$this->ticket}/assign", ['agent_id' => 'me'])->assertForbidden();
});

it('lets either side close, keeps the reason public and refuses a second close', function (string $who): void {
    $actor = $who === 'customer' ? $this->customer : $this->agent;
    $this->withToken($actor['token'])->postJson("/api/v1/tickets/{$this->ticket}/close", ['reason' => 'حل شد'])->assertOk()
        ->assertJsonPath('data.status', 'closed')->assertJsonPath('data.closed_by', $who === 'customer' ? 'customer' : 'support_agent')
        ->assertJsonPath('data.can.reply', false)->assertJsonPath('data.can.close', false);
    $closed = collect(($this->timeline)($this->customer))->firstWhere('event', 'closed');
    expect($closed['meta'])->toBe(['from' => 'open', 'by' => $who === 'customer' ? 'requester' : 'staff', 'reason' => 'حل شد']);
    $this->withToken($actor['token'])->postJson("/api/v1/tickets/{$this->ticket}/close")->assertStatus(409)
        ->assertJsonPath('type', fn (string $type): bool => str_ends_with($type, 'ticket-closed'));
    expect(($this->row)()->closed_at)->not->toBeNull();
})->with(['customer', 'support_agent']);

it('keeps a closed ticket final', function (): void {
    $this->withToken($this->customer['token'])->postJson("/api/v1/tickets/{$this->ticket}/close")->assertOk();
    $this->withToken($this->customer['token'])->postJson("/api/v1/tickets/{$this->ticket}/reopen")->assertStatus(409);
    $this->withToken($this->agent['token'])->patchJson("/api/v1/tickets/{$this->ticket}", ['status' => 'open'])->assertStatus(409);
    $this->withToken($this->agent['token'])->postJson("/api/v1/tickets/{$this->ticket}/assign", ['agent_id' => 'me'])->assertStatus(409);
});

it('lets either side reopen a resolved ticket only', function (): void {
    $this->withToken($this->customer['token'])->postJson("/api/v1/tickets/{$this->ticket}/reopen")->assertStatus(409)
        ->assertJsonPath('type', fn (string $type): bool => str_ends_with($type, 'invalid-ticket-transition'));
    $this->withToken($this->agent['token'])->patchJson("/api/v1/tickets/{$this->ticket}", ['status' => 'resolved'])->assertOk()->assertJsonPath('data.can.reopen', true);
    $this->withToken($this->customer['token'])->postJson("/api/v1/tickets/{$this->ticket}/reopen")->assertOk()->assertJsonPath('data.status', 'open');
    $this->withToken($this->agent['token'])->patchJson("/api/v1/tickets/{$this->ticket}", ['status' => 'resolved'])->assertOk();
    $this->withToken($this->agent['token'])->postJson("/api/v1/tickets/{$this->ticket}/reopen")->assertOk()->assertJsonPath('data.status', 'open');
    expect(($this->row)()->resolved_at)->toBeNull();
});

it('lets the requester rate a resolved or closed ticket exactly once', function (): void {
    $this->withToken($this->customer['token'])->postJson("/api/v1/tickets/{$this->ticket}/rating", ['rating' => 5])->assertStatus(409)
        ->assertJsonPath('type', fn (string $type): bool => str_ends_with($type, 'not-rateable'));
    $this->withToken($this->agent['token'])->patchJson("/api/v1/tickets/{$this->ticket}", ['status' => 'resolved'])->assertOk();
    $this->withToken($this->agent['token'])->postJson("/api/v1/tickets/{$this->ticket}/rating", ['rating' => 5])->assertForbidden();
    foreach ([0, 6, 'x', null] as $bad) {
        $this->withToken($this->customer['token'])->postJson("/api/v1/tickets/{$this->ticket}/rating", ['rating' => $bad])->assertStatus(422);
    }
    $this->withToken($this->customer['token'])->postJson("/api/v1/tickets/{$this->ticket}/rating", ['rating' => 4, 'comment' => 'سریع و مفید'])->assertOk()
        ->assertJsonPath('data.rating', 4)->assertJsonPath('data.rating_comment', 'سریع و مفید')->assertJsonPath('data.can.rate', false);
    $this->withToken($this->customer['token'])->postJson("/api/v1/tickets/{$this->ticket}/rating", ['rating' => 1])->assertStatus(409)
        ->assertJsonPath('type', fn (string $type): bool => str_ends_with($type, 'already-rated'));
    $this->withToken($this->customer['token'])->postJson("/api/v1/tickets/{$this->ticket}/close")->assertOk();
    expect(($this->row)()->rating)->toBe(4);
    // the rating is an internal event: the requester does not see it in the timeline
    expect(collect(($this->timeline)($this->customer))->pluck('event')->filter()->all())->not->toContain('rated')
        ->and(collect(($this->timeline)($this->agent))->pluck('event')->filter()->all())->toContain('rated');
});

it('rates a ticket after it was closed too', function (): void {
    $this->withToken($this->agent['token'])->postJson("/api/v1/tickets/{$this->ticket}/close")->assertOk();
    $this->withToken($this->customer['token'])->postJson("/api/v1/tickets/{$this->ticket}/rating", ['rating' => 3])->assertOk()->assertJsonPath('data.rating', 3);
});

it('closes stale resolved tickets as the system and leaves fresh ones alone', function (): void {
    $stale = $this->ticket;
    $fresh = TicketingTesting::open($this, $this->customer);
    $open = TicketingTesting::open($this, $this->customer);
    foreach ([$stale, $fresh] as $id) {
        $this->withToken($this->agent['token'])->patchJson("/api/v1/tickets/{$id}", ['status' => 'resolved'])->assertOk();
    }
    DB::table('tickets')->where('id', $stale)->update(['resolved_at' => now()->subDays(8)]);

    app()->call([new CloseStaleResolvedTickets, 'handle']);
    app()->call([new CloseStaleResolvedTickets, 'handle']); // idempotent

    $statuses = DB::table('tickets')->pluck('status', 'id')->all();
    expect($statuses[$stale])->toBe('closed')->and($statuses[$fresh])->toBe('resolved')->and($statuses[$open])->toBe('open');
    $row = DB::table('tickets')->where('id', $stale)->first();
    expect($row->closed_by_role)->toBe('system')->and($row->closed_by_id)->toBeNull();
    $closed = collect($this->withToken($this->customer['token'])->getJson("/api/v1/tickets/{$stale}/entries")->json('data'))->firstWhere('event', 'closed');
    expect($closed['author_role'])->toBe('system')->and($closed['meta']['by'])->toBe('system');
});

it('never auto-closes when the setting is zero', function (): void {
    config(['ticketing.auto_close_resolved_after_days' => 0]);
    $this->withToken($this->agent['token'])->patchJson("/api/v1/tickets/{$this->ticket}", ['status' => 'resolved'])->assertOk();
    DB::table('tickets')->where('id', $this->ticket)->update(['resolved_at' => now()->subDays(100)]);
    app()->call([new CloseStaleResolvedTickets, 'handle']);
    expect(($this->row)()->status)->toBe('resolved');
});

it('schedules the auto-close job once an hour on the default queue', function (): void {
    $event = collect(app(Schedule::class)->events())->first(fn ($event): bool => $event->description === 'ticketing:close-stale-resolved');
    expect($event)->not->toBeNull()->and($event->expression)->toBe('0 * * * *');
});
