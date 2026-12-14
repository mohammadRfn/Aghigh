<?php

declare(strict_types=1);

namespace Modules\Ticketing\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Ticketing\Enums\TicketStatus;

final class ReplyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'body' => ['required', 'string', 'max:'.(int) config('ticketing.body_max_chars', 5000)],
            'client_message_id' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{16,64}$/D'],
            'internal' => ['sometimes', 'boolean'],
            // staff only (the action enforces it): the status the ticket moves to with this reply
            'status' => ['sometimes', 'string', Rule::in([TicketStatus::Open->value, TicketStatus::Pending->value, TicketStatus::Resolved->value])],
        ];
    }

    public function body(): string
    {
        return (string) $this->validated('body');
    }

    public function clientMessageId(): string
    {
        return (string) $this->validated('client_message_id');
    }

    public function internal(): bool
    {
        return $this->boolean('internal');
    }

    public function status(): ?string
    {
        $value = $this->validated('status');

        return is_string($value) ? $value : null;
    }
}
