<?php

declare(strict_types=1);

namespace Modules\Chat\Services;

use Illuminate\Validation\ValidationException;
use Modules\Chat\Actions\SendMessage;
use Modules\Chat\Events\LobbyMessageSent;
use Modules\Chat\Exceptions\ChatProblem;
use Modules\Chat\State\ChatState;
use Modules\Chat\Support\ChatLog;
use Modules\Chat\Support\ChatTime;
use Modules\Identity\Contracts\CurrentUser;
use Throwable;

/**
 * The public lobby: one site-wide room for every signed-in user. Messages live ONLY in Redis (ChatState, capped
 * at chat.lobby.keep, newest win): the lobby is a live showcase, not a record. Senders are shown by an anonymous,
 * stable, non-reversible handle (HMAC of the user id), never by name, email or id.
 */
final class Lobby
{
    public function __construct(private readonly ChatState $state) {}

    /** Stable per user, not reversible without APP_KEY. Four hex characters are enough to tell people apart in a room. */
    public static function handle(string $userId): string
    {
        return strtoupper(substr(hash_hmac('sha256', $userId, (string) config('app.key')), 0, 4));
    }

    /** @return array{seq: int, handle: string, role: string, body: string, client_message_id: string, created_at: string} */
    public function post(CurrentUser $actor, string $body, string $clientMessageId): array
    {
        $body = SendMessage::normalize($body);
        $max = (int) config('chat.lobby.body_max_chars', 500);
        if ($body === '' || mb_strlen($body) > $max) {
            throw ValidationException::withMessages(['body' => ["The body must contain 1 to {$max} characters."]]);
        }

        try {
            $message = [
                'seq' => $this->state->lobbyNextSeq(),
                'handle' => self::handle($actor->id),
                'role' => $actor->role,
                'body' => $body,
                'client_message_id' => $clientMessageId,
                'created_at' => (string) ChatTime::wire(ChatTime::now()),
            ];
            $this->state->lobbyStore($message['seq'], json_encode($message, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), max(10, (int) config('chat.lobby.keep', 200)));
        } catch (Throwable $error) {
            ChatLog::warning('chat_state_unavailable', $error, ['op' => 'lobby_post']);

            throw ChatProblem::unavailable();
        }

        event(new LobbyMessageSent($message['seq']));

        return $message;
    }

    /**
     * Without $afterSeq: the newest $limit messages. With it: ascending gap-fill (repeat while has_more).
     *
     * @return array{messages: list<array<string, mixed>>, has_more: bool, last_seq: int}
     */
    public function messages(?int $afterSeq, int $limit): array
    {
        try {
            $raw = $afterSeq === null ? $this->state->lobbyTail($limit) : $this->state->lobbyAfter($afterSeq, $limit + 1);
        } catch (Throwable $error) {
            ChatLog::warning('chat_state_unavailable', $error, ['op' => 'lobby_read']);

            throw ChatProblem::unavailable();
        }

        $messages = [];
        foreach ($raw as $json) {
            $decoded = json_decode($json, true);
            if (is_array($decoded)) {
                /** @var array<string, mixed> $decoded */
                $messages[] = $decoded;
            }
        }
        $hasMore = $afterSeq !== null && count($messages) > $limit;
        $messages = array_slice($messages, 0, $limit);
        $last = $messages === [] ? null : end($messages);

        return ['messages' => $messages, 'has_more' => $hasMore, 'last_seq' => is_array($last) ? (int) ($last['seq'] ?? 0) : 0];
    }

    /** @return array<string, mixed>|null */
    public function find(int $seq): ?array
    {
        foreach ($this->state->lobbyAfter($seq - 1, 1) as $json) {
            $decoded = json_decode($json, true);
            if (is_array($decoded) && (int) ($decoded['seq'] ?? 0) === $seq) {
                /** @var array<string, mixed> $decoded */
                return $decoded;
            }
        }

        return null;
    }
}
