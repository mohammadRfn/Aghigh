<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\TicketingTesting;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    TicketingTesting::configure();
    $this->customer = TicketingTesting::user('customer');
    $this->other = TicketingTesting::user('customer');
    $this->agent = TicketingTesting::user('support_agent');
    $this->admin = TicketingTesting::user('admin');
    $this->ticket = TicketingTesting::open($this, $this->customer);
});

it('hides a ticket from every non-owner customer with the same 404', function (string $method, string $path, array $body): void {
    $missing = '01900000-0000-7000-8000-0000000000aa';
    $foreign = $this->withToken($this->other['token'])->json($method, str_replace('{id}', $this->ticket, $path), $body);
    $unknown = $this->withToken($this->other['token'])->json($method, str_replace('{id}', $missing, $path), $body);
    $foreign->assertNotFound();
    expect($foreign->json('type'))->toBe($unknown->json('type'))->and($foreign->json('detail'))->toBe($unknown->json('detail'));
})->with([
    'show' => ['GET', '/api/v1/tickets/{id}', []],
    'entries' => ['GET', '/api/v1/tickets/{id}/entries', []],
    'reply' => ['POST', '/api/v1/tickets/{id}/entries', ['body' => 'hi', 'client_message_id' => 'abcdefghijklmnop']],
    'close' => ['POST', '/api/v1/tickets/{id}/close', []],
    'reopen' => ['POST', '/api/v1/tickets/{id}/reopen', []],
    'rate' => ['POST', '/api/v1/tickets/{id}/rating', ['rating' => 5]],
    'update' => ['PATCH', '/api/v1/tickets/{id}', ['priority' => 'high']],
    'assign' => ['POST', '/api/v1/tickets/{id}/assign', ['agent_id' => 'me']],
]);

it('answers 404 to malformed ticket ids', function (): void {
    $this->withToken($this->customer['token'])->getJson('/api/v1/tickets/not-a-uuid')->assertNotFound();
});

it('lists only the own tickets for customers and refuses staff scopes', function (): void {
    TicketingTesting::open($this, $this->other);
    $mine = $this->withToken($this->customer['token'])->getJson('/api/v1/tickets')->assertOk();
    expect($mine->json('data'))->toHaveCount(1)->and($mine->json('data.0.id'))->toBe($this->ticket);
    foreach (['all', 'queue', 'assigned'] as $scope) {
        $this->withToken($this->customer['token'])->getJson("/api/v1/tickets?scope={$scope}")->assertForbidden();
    }
});

it('gives support agents the queue by default and refuses their own mine scope', function (): void {
    TicketingTesting::open($this, $this->other);
    $queue = $this->withToken($this->agent['token'])->getJson('/api/v1/tickets')->assertOk();
    expect($queue->json('data'))->toHaveCount(2)
        ->and($queue->json('data.0'))->toHaveKeys(['requester_email', 'assigned_agent_id', 'overdue', 'first_response_due_at']);
    $this->withToken($this->agent['token'])->getJson('/api/v1/tickets?scope=mine')->assertForbidden();
    expect($this->withToken($this->agent['token'])->getJson('/api/v1/tickets?scope=all')->json('data'))->toHaveCount(2);
});

it('lets staff open and read any ticket, with staff fields', function (): void {
    $this->withToken($this->agent['token'])->getJson("/api/v1/tickets/{$this->ticket}")->assertOk()
        ->assertJsonPath('data.can.note', true)->assertJsonPath('data.can.assign', true)->assertJsonPath('data.can.assign_others', false);
    $this->withToken($this->admin['token'])->getJson("/api/v1/tickets/{$this->ticket}")->assertOk()
        ->assertJsonPath('data.can.assign_others', true);
});

it('treats an administrator as the requester on a ticket they opened', function (): void {
    $mine = TicketingTesting::open($this, $this->admin);
    TicketingTesting::reply($this, $this->agent, $mine, 'internal only', ['internal' => true])->assertCreated();
    $this->withToken($this->admin['token'])->getJson("/api/v1/tickets/{$mine}")->assertOk()
        ->assertJsonPath('data.can.note', false)->assertJsonPath('data.can.assign', false)
        ->assertJsonMissingPath('data.requester_email');
    $entries = $this->withToken($this->admin['token'])->getJson("/api/v1/tickets/{$mine}/entries")->assertOk();
    expect(collect($entries->json('data'))->pluck('kind')->all())->toBe(['message']);
    TicketingTesting::reply($this, $this->admin, $mine, 'a note', ['internal' => true])->assertForbidden();
    $this->withToken($this->admin['token'])->patchJson("/api/v1/tickets/{$mine}", ['priority' => 'low'])->assertForbidden();
    // the same administrator still works other people's tickets as staff
    $this->withToken($this->admin['token'])->patchJson("/api/v1/tickets/{$this->ticket}", ['priority' => 'high'])->assertOk();
});

it('keeps the staff summary away from customers and counts by status', function (): void {
    TicketingTesting::open($this, $this->other);
    $customer = $this->withToken($this->customer['token'])->getJson('/api/v1/tickets/summary')->assertOk();
    expect($customer->json('data.desk'))->toBeNull()->and($customer->json('data.mine.open'))->toBe(1);
    $staff = $this->withToken($this->agent['token'])->getJson('/api/v1/tickets/summary')->assertOk();
    expect($staff->json('data.desk.open'))->toBe(2)->and($staff->json('data.desk.queue'))->toBe(2)->and($staff->json('data.desk.assigned_to_me'))->toBe(0);
});

it('lists staff members only for staff', function (): void {
    $this->withToken($this->customer['token'])->getJson('/api/v1/tickets/staff-members')->assertForbidden();
    $members = $this->withToken($this->agent['token'])->getJson('/api/v1/tickets/staff-members')->assertOk()->json('data');
    expect(collect($members)->pluck('id')->all())->toContain($this->agent['id'], $this->admin['id'])
        ->and(collect($members)->pluck('id')->all())->not->toContain($this->customer['id'])
        ->and($members[0])->toHaveKeys(['id', 'name', 'email', 'role']);
});

it('filters and searches the list literally', function (): void {
    TicketingTesting::open($this, $this->customer, ['subject' => 'a_b payment', 'category' => 'payment', 'priority' => 'high']);
    TicketingTesting::open($this, $this->customer, ['subject' => 'axb other']);
    $ids = fn (string $query): array => collect($this->withToken($this->agent['token'])->getJson("/api/v1/tickets?scope=all&{$query}")->assertOk()->json('data'))->pluck('subject')->all();

    expect($ids('q=a_b'))->toBe(['a_b payment'])
        ->and($ids('category=payment'))->toBe(['a_b payment'])
        ->and($ids('priority=high'))->toBe(['a_b payment'])
        ->and($ids('q=%23'.$this->withToken($this->agent['token'])->getJson('/api/v1/tickets?scope=all&q=other')->json('data.0.number')))->toBe(['axb other'])
        ->and($ids('status=closed'))->toBe([]);
    $this->withToken($this->agent['token'])->getJson('/api/v1/tickets?scope=all&status=nope')->assertStatus(422);
});

it('pages with a keyset cursor without gaps or duplicates', function (): void {
    foreach (range(1, 4) as $ignored) {
        TicketingTesting::open($this, $this->customer);
    }
    $seen = [];
    $cursor = null;
    do {
        $page = $this->withToken($this->customer['token'])->getJson('/api/v1/tickets?per_page=2'.($cursor === null ? '' : "&cursor={$cursor}"))->assertOk();
        $seen = array_merge($seen, $page->json('data.*.id'));
        $cursor = $page->json('meta.next_cursor');
    } while ($cursor !== null);

    expect($seen)->toHaveCount(5)->and(array_unique($seen))->toHaveCount(5);
    $this->withToken($this->customer['token'])->getJson('/api/v1/tickets?cursor=garbage')->assertStatus(422);
    $this->withToken($this->customer['token'])->getJson('/api/v1/tickets?per_page=999')->assertStatus(422);
});

it('flags a ticket without a first answer as overdue', function (): void {
    DB::table('tickets')->where('id', $this->ticket)->update(['first_response_due_at' => now()->subHour()]);
    $overdue = $this->withToken($this->agent['token'])->getJson('/api/v1/tickets?scope=all&overdue=1')->assertOk();
    expect($overdue->json('data'))->toHaveCount(1)->and($overdue->json('data.0.overdue'))->toBeTrue();
    expect($this->withToken($this->agent['token'])->getJson('/api/v1/tickets/summary')->json('data.desk.overdue'))->toBe(1);
    TicketingTesting::reply($this, $this->agent, $this->ticket)->assertCreated();
    expect($this->withToken($this->agent['token'])->getJson('/api/v1/tickets?scope=all&overdue=1')->json('data'))->toBe([]);
});
