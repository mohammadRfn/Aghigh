<?php

declare(strict_types=1);

namespace Modules\Ticketing\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class CloseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return ['reason' => ['sometimes', 'nullable', 'string', 'max:'.(int) config('ticketing.close_reason_max_chars', 500)]];
    }

    public function reason(): ?string
    {
        $value = $this->validated('reason');

        return is_string($value) && trim($value) !== '' ? $value : null;
    }
}
