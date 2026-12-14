<?php

declare(strict_types=1);

namespace Modules\Ticketing\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Ticketing\Enums\TicketCategory;
use Modules\Ticketing\Enums\TicketPriority;
use Modules\Ticketing\Enums\TicketStatus;

/** Keyset pagination on the UUIDv7 id (newest first), cursor encoded like Chat's and Ordering's. */
final class ListTicketsRequest extends FormRequest
{
    public const SCOPES = ['mine', 'assigned', 'queue', 'all'];

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:'.(int) config('ticketing.per_page_max', 50)],
            'cursor' => ['sometimes', 'string', 'max:64'],
            'scope' => ['sometimes', 'string', Rule::in(self::SCOPES)],
            'status' => ['sometimes', 'string', Rule::enum(TicketStatus::class)],
            'priority' => ['sometimes', 'string', Rule::enum(TicketPriority::class)],
            'category' => ['sometimes', 'string', Rule::enum(TicketCategory::class)],
            'overdue' => ['sometimes', 'boolean'],
            'q' => ['sometimes', 'string', 'min:1', 'max:100'],
        ];
    }

    public function perPage(): int
    {
        return (int) $this->validated('per_page', config('ticketing.per_page', 20));
    }

    public function scope(): ?string
    {
        return $this->text('scope');
    }

    public function status(): ?string
    {
        return $this->text('status');
    }

    public function priority(): ?string
    {
        return $this->text('priority');
    }

    public function category(): ?string
    {
        return $this->text('category');
    }

    public function overdue(): bool
    {
        return $this->boolean('overdue');
    }

    public function search(): ?string
    {
        $q = $this->text('q');

        return $q === null ? null : trim($q);
    }

    public function cursor(): ?string
    {
        $raw = $this->validated('cursor');
        if ($raw === null) {
            return null;
        }
        $id = base64_decode(strtr((string) $raw, '-_', '+/'), true);
        if ($id === false || ! Str::isUuid($id)) {
            throw ValidationException::withMessages(['cursor' => ['The cursor is invalid.']]);
        }

        return strtolower($id);
    }

    public static function encodeCursor(string $id): string
    {
        return rtrim(strtr(base64_encode($id), '+/', '-_'), '=');
    }

    private function text(string $key): ?string
    {
        $value = $this->validated($key);

        return is_string($value) ? $value : null;
    }
}
