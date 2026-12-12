<?php

declare(strict_types=1);

use Illuminate\Broadcasting\BroadcastEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Modules\Chat\Events\LobbyMessageSent;
use Modules\Shared\Queue\Queues;
use Tests\Support\ChatTesting;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    ChatTesting::configure();
    $this->customer = ChatTesting::user('customer');
    $this->agent = ChatTesting::user('support_agent');
});

function lobbyPost(object $test, array $user, string $body, ?string $key = null): TestResponse
{
    return $test->withToken($user['token'])->postJson('/api/v1/lobby/messages', ['body' => $body, 'client_message_id' => $key ?? ChatTesting::key()]);
}

it('requires a signed-in user', function (): void {
    $this->getJson('/api/v1/lobby/messages')->assertUnauthorized();
    $this->postJson('/api/v1/lobby/messages', ['body' => 'hi', 'client_message_id' => ChatTesting::key()])->assertUnauthorized();
});

it('posts with an anonymous stable handle and never exposes the user id', function (): void {
    $first = lobbyPost($this, $this->customer, 'سلام')->assertCreated()->assertJsonPath('data.seq', 1)->assertJsonPath('data.role', 'customer');
    $second = lobbyPost($this, $this->customer, 'دوباره')->assertCreated()->assertJsonPath('data.seq', 2);
    $agent = lobbyPost($this, $this->agent, 'hello')->assertCreated()->assertJsonPath('data.role', 'support_agent');

    expect($first->json('data.handle'))->toMatch('/^[0-9A-F]{4}$/')
        ->and($second->json('data.handle'))->toBe($first->json('data.handle'))
        ->and($agent->json('data.handle'))->not->toBe($first->json('data.handle'))
        ->and(json_encode($first->json()))->not->toContain($this->customer['id']);
});

it('lists the newest messages ascending, tells the caller their own handle and gap-fills with after_seq', function (): void {
    foreach (['a', 'b', 'c', 'd'] as $body) {
        lobbyPost($this, $this->customer, $body)->assertCreated();
    }
    $handle = lobbyPost($this, $this->agent, 'e')->assertCreated()->json('data.handle');

    $latest = $this->withToken($this->agent['token'])->getJson('/api/v1/lobby/messages?limit=3')->assertOk();
    expect(array_column($latest->json('data'), 'body'))->toBe(['c', 'd', 'e'])
        ->and($latest->json('meta.you'))->toBe(['handle' => $handle, 'role' => 'support_agent'])
        ->and($latest->json('meta.last_seq'))->toBe(5);

    $fill = $this->withToken($this->customer['token'])->getJson('/api/v1/lobby/messages?after_seq=1&limit=2')->assertOk();
    expect(array_column($fill->json('data'), 'seq'))->toBe([2, 3])->and($fill->json('meta.has_more'))->toBeTrue();
    $rest = $this->withToken($this->customer['token'])->getJson('/api/v1/lobby/messages?after_seq=3&limit=10')->assertOk();
    expect(array_column($rest->json('data'), 'seq'))->toBe([4, 5])->and($rest->json('meta.has_more'))->toBeFalse();
});

it('keeps only the newest chat.lobby.keep messages', function (): void {
    config(['chat.lobby.keep' => 10]);
    foreach (range(1, 14) as $i) {
        lobbyPost($this, $this->customer, "m{$i}")->assertCreated();
    }
    $all = $this->withToken($this->customer['token'])->getJson('/api/v1/lobby/messages?limit=200')->assertOk();
    expect(array_column($all->json('data'), 'seq'))->toBe(range(5, 14));
});

it('validates body and client_message_id', function (string $body, string $key): void {
    lobbyPost($this, $this->customer, $body, $key)->assertStatus(422);
})->with([
    'empty' => ['', 'abcdefghijklmnop'],
    'whitespace only' => ["  \n\t ", 'abcdefghijklmnop'],
    '501 characters' => [str_repeat('a', 501), 'abcdefghijklmnop'],
    'key too short' => ['hi', 'short'],
    'key with bad characters' => ['hi', 'abcdefghijklmno$'],
]);

it('accepts 500 Persian characters and stores them trimmed and unescaped', function (): void {
    $body = str_repeat('س', 500);
    lobbyPost($this, $this->customer, "  {$body} \n")->assertCreated()->assertJsonPath('data.body', $body);
});

it('broadcasts on private-lobby on the broadcasts queue after storing', function (): void {
    Queue::fake();
    lobbyPost($this, $this->customer, 'live')->assertCreated();
    $isLobby = fn (BroadcastEvent $job): bool => $job->event instanceof LobbyMessageSent;
    Queue::assertPushedOn(Queues::BROADCASTS, BroadcastEvent::class, $isLobby);
    /** @var LobbyMessageSent $event */
    $event = Queue::pushed(BroadcastEvent::class, $isLobby)->first()->event;
    expect($event->broadcastOn()[0]->name)->toBe('private-lobby')
        ->and($event->broadcastAs())->toBe('lobby.message')
        ->and($event->broadcastWith())->toMatchArray(['seq' => 1, 'body' => 'live', 'role' => 'customer']);
});

describe('POST /api/broadcasting/auth for private-lobby', function (): void {
    beforeEach(fn () => ChatTesting::useReverbBroadcaster());

    $auth = function (object $test, ?string $token, string $socket = '1234.5678'): TestResponse {
        app('auth')->forgetGuards();
        $token === null ? $test->withoutToken() : $test->withToken($token);

        return $test->postJson('/api/broadcasting/auth', ['socket_id' => $socket, 'channel_name' => 'private-lobby']);
    };

    it('authorizes every signed-in role and rejects anonymous callers', function () use ($auth): void {
        $auth($this, $this->customer['token'])->assertOk()->assertJsonStructure(['auth']);
        $auth($this, $this->agent['token'], '1234.9999')->assertOk();
        $auth($this, ChatTesting::user('admin')['token'], '1234.9998')->assertOk();
        $auth($this, null)->assertUnauthorized();
    });
});
