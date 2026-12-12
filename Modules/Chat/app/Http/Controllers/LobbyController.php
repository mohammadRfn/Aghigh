<?php

declare(strict_types=1);

namespace Modules\Chat\Http\Controllers;

use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Modules\Chat\Http\Requests\ListLobbyMessagesRequest;
use Modules\Chat\Http\Requests\SendLobbyMessageRequest;
use Modules\Chat\Services\Lobby;
use Modules\Identity\Contracts\CurrentUser;

#[Group('Chat')]
final class LobbyController
{
    /** Newest messages (ascending), or ?after_seq=N gap-fill. meta.you is the caller's own anonymous handle. */
    public function index(ListLobbyMessagesRequest $request, CurrentUser $actor, Lobby $lobby): JsonResponse
    {
        $limit = $request->limit();
        $page = $lobby->messages($request->afterSeq(), $limit);

        return new JsonResponse([
            'data' => $page['messages'],
            'meta' => [
                'limit' => $limit,
                'has_more' => $page['has_more'],
                'last_seq' => $page['last_seq'],
                'you' => ['handle' => Lobby::handle($actor->id), 'role' => $actor->role],
            ],
        ]);
    }

    public function store(SendLobbyMessageRequest $request, CurrentUser $actor, Lobby $lobby): JsonResponse
    {
        return new JsonResponse(['data' => $lobby->post($actor, $request->body(), $request->clientMessageId())], 201);
    }
}
