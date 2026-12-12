<?php

declare(strict_types=1);

namespace Modules\Chat\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Modules\Chat\Services\Lobby;
use Modules\Chat\Support\ChatLog;
use Modules\Chat\Support\ChatTime;
use Modules\Shared\Queue\Queues;
use Throwable;

/**
 * Notifies `private-lobby` about a message that is ALREADY stored in Redis. Carries the seq only; broadcastWith()
 * loads the stored message in the broadcast worker. No database transaction is involved, so there is nothing to
 * wait for (no ShouldDispatchAfterCommit). Best effort: clients gap-fill with `GET lobby/messages?after_seq=N`
 * and order/dedupe by seq (and client_message_id for their own optimistic messages).
 */
final class LobbyMessageSent implements ShouldBroadcast
{
    public int $tries = 3;

    /** Below the broadcasts supervisor timeout (30 s), which is below retry_after (REDIS_QUEUE_RETRY_AFTER). */
    public int $timeout = 20;

    /** @var list<int> */
    public array $backoff = [1, 3, 10];

    public function __construct(public readonly int $seq) {}

    public function broadcastQueue(): string
    {
        return Queues::BROADCASTS;
    }

    /** @return list<PrivateChannel> */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('lobby')];
    }

    public function broadcastAs(): string
    {
        return 'lobby.message';
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        $message = app(Lobby::class)->find($this->seq);

        return ($message ?? ['seq' => $this->seq]) + ['server_time' => ChatTime::wire(ChatTime::now())];
    }

    public function failed(?Throwable $error = null): void
    {
        ChatLog::warning('chat_broadcast_failed', $error, ['event' => 'lobby.message']);
    }
}
