<?php

declare(strict_types=1);

namespace Modules\Ticketing\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class AssignRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        // "me" takes the ticket, a uuid assigns a staff member, null unassigns. The key itself must be present.
        return ['agent_id' => ['present', 'nullable', 'string', 'regex:/^(me|[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12})$/D']];
    }

    public function agent(): ?string
    {
        $value = $this->validated('agent_id');

        return is_string($value) ? $value : null;
    }
}
