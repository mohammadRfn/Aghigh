<?php

declare(strict_types=1);

namespace Modules\Ticketing\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Ticketing\Enums\TicketCategory;
use Modules\Ticketing\Enums\TicketPriority;

final class StoreTicketRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'subject' => ['required', 'string', 'max:'.(int) config('ticketing.subject_max_chars', 200)],
            'body' => ['required', 'string', 'max:'.(int) config('ticketing.body_max_chars', 5000)],
            'category' => ['required', 'string', Rule::enum(TicketCategory::class)],
            'priority' => ['sometimes', 'string', Rule::enum(TicketPriority::class)],
            // Same format as Idempotency-Key: 16 to 64 URL-safe characters.
            'client_request_id' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{16,64}$/D'],
        ];
    }

    public function subject(): string
    {
        return (string) $this->validated('subject');
    }

    public function body(): string
    {
        return (string) $this->validated('body');
    }

    public function category(): string
    {
        return (string) $this->validated('category');
    }

    public function priority(): ?string
    {
        $value = $this->validated('priority');

        return is_string($value) ? $value : null;
    }

    public function clientRequestId(): string
    {
        return (string) $this->validated('client_request_id');
    }
}
