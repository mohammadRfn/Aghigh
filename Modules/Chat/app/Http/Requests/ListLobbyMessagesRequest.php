<?php

declare(strict_types=1);

namespace Modules\Chat\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class ListLobbyMessagesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'after_seq' => ['sometimes', 'integer', 'min:0'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.(int) config('chat.lobby.max_limit', 200)],
        ];
    }

    public function afterSeq(): ?int
    {
        return $this->has('after_seq') ? (int) $this->validated('after_seq') : null;
    }

    public function limit(): int
    {
        return (int) $this->validated('limit', config('chat.lobby.default_limit', 50));
    }
}
