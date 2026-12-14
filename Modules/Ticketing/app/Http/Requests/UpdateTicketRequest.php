<?php

declare(strict_types=1);

namespace Modules\Ticketing\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Ticketing\Enums\TicketCategory;
use Modules\Ticketing\Enums\TicketPriority;
use Modules\Ticketing\Enums\TicketStatus;

final class UpdateTicketRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'priority' => ['required_without_all:category,status', 'string', Rule::enum(TicketPriority::class)],
            'category' => ['required_without_all:priority,status', 'string', Rule::enum(TicketCategory::class)],
            'status' => ['required_without_all:priority,category', 'string', Rule::in([TicketStatus::Open->value, TicketStatus::Pending->value, TicketStatus::Resolved->value])],
        ];
    }

    public function field(string $key): ?string
    {
        $value = $this->validated($key);

        return is_string($value) ? $value : null;
    }
}
