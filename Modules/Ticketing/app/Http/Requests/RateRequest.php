<?php

declare(strict_types=1);

namespace Modules\Ticketing\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class RateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'rating' => ['required', 'integer', 'between:1,5'],
            'comment' => ['sometimes', 'nullable', 'string', 'max:'.(int) config('ticketing.rating_comment_max_chars', 500)],
        ];
    }

    public function rating(): int
    {
        return (int) $this->validated('rating');
    }

    public function comment(): ?string
    {
        $value = $this->validated('comment');

        return is_string($value) ? $value : null;
    }
}
