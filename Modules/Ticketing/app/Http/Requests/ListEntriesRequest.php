<?php

declare(strict_types=1);

namespace Modules\Ticketing\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class ListEntriesRequest extends FormRequest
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
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.(int) config('ticketing.entries.max_limit', 200)],
        ];
    }

    public function afterSeq(): int
    {
        return (int) $this->validated('after_seq', 0);
    }

    public function limit(): int
    {
        return (int) $this->validated('limit', config('ticketing.entries.default_limit', 50));
    }
}
