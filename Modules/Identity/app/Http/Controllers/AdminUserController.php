<?php

declare(strict_types=1);

namespace Modules\Identity\Http\Controllers;

use Dedoc\Scramble\Attributes\Group;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Identity\Enums\Role;
use Modules\Identity\Exceptions\IdentityProblem;
use Modules\Identity\Models\User;

#[Group('Identity admin')]
final class AdminUserController
{
    private const DEFAULT_PER_PAGE = 20;

    private const MAX_PER_PAGE = 50;

    /**
     * Search accounts. Admin only (403 before the query is validated); private, no-store.
     *
     * Newest first (UUIDv7 keyset): `per_page` (max 50, more is 422), `cursor` (from `meta.next_cursor`),
     * `role`, and `q` (3-100 characters, literal substring of the e-mail or name, case-insensitive).
     */
    public function index(Request $request): JsonResponse
    {
        $actor = $request->user();
        if (! $actor instanceof User || $actor->role !== Role::Admin) {
            throw new IdentityProblem('forbidden', 403, 'Administrator access is required.');
        }

        /** @var array{q?: string|null, role?: string|null, per_page?: int|string|null, cursor?: string|null} $data */
        $data = $request->validate([
            'q' => ['nullable', 'string', 'min:3', 'max:100'],
            'role' => ['nullable', Rule::enum(Role::class)],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_PER_PAGE],
            'cursor' => ['nullable', 'string', 'max:64'],
        ]);
        $perPage = (int) ($data['per_page'] ?? self::DEFAULT_PER_PAGE);

        $query = DB::table('users')->select(['id', 'name', 'email', 'role', 'email_verified_at'])->orderByDesc('id')->limit($perPage + 1);
        if (($data['role'] ?? null) !== null) {
            $query->where('role', $data['role']);
        }
        if (($data['q'] ?? null) !== null) {
            $needle = '%'.strtr(mb_strtolower(trim($data['q']), 'UTF-8'), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(function (Builder $inner) use ($needle): void {
                $inner->whereRaw("lower(email) like ? escape '!'", [$needle])->orWhereRaw("lower(name) like ? escape '!'", [$needle]);
            });
        }
        if (($data['cursor'] ?? null) !== null) {
            $query->where('id', '<', self::decodeCursor($data['cursor']));
        }

        $rows = $query->get();
        $page = $rows->take($perPage)->values();
        $last = $page->last();

        return response()->json([
            'data' => $page->map(fn (object $row): array => [
                'id' => (string) $row->id,
                'name' => (string) $row->name,
                'email' => (string) $row->email,
                'role' => (string) $row->role,
                'email_verified' => $row->email_verified_at !== null,
            ])->all(),
            'meta' => [
                'per_page' => $perPage,
                'next_cursor' => $rows->count() > $perPage && $last !== null ? self::encodeCursor((string) $last->id) : null,
            ],
        ]);
    }

    private static function encodeCursor(string $id): string
    {
        return rtrim(strtr(base64_encode($id), '+/', '-_'), '=');
    }

    private static function decodeCursor(string $raw): string
    {
        $id = base64_decode(strtr($raw, '-_', '+/'), true);
        if ($id === false || ! Str::isUuid($id)) {
            throw ValidationException::withMessages(['cursor' => ['The cursor is invalid.']]);
        }

        return strtolower($id);
    }
}
