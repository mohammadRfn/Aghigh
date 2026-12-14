<?php

declare(strict_types=1);

namespace Modules\Identity\Services;

use Modules\Identity\Contracts\StaffDirectory;
use Modules\Identity\Contracts\StaffMember;
use Modules\Identity\Enums\Role;
use Modules\Identity\Models\User;

final class StaffDirectoryService implements StaffDirectory
{
    private const ROLES = [Role::SupportAgent->value, Role::Admin->value];

    public function find(string $userId): ?StaffMember
    {
        $user = User::query()->whereKey($userId)->whereIn('role', self::ROLES)->first();

        return $user === null ? null : self::member($user);
    }

    public function list(int $limit): array
    {
        return User::query()
            ->whereIn('role', self::ROLES)
            ->orderBy('name')
            ->orderBy('id')
            ->limit(max(1, $limit))
            ->get()
            ->map(fn (User $user): StaffMember => self::member($user))
            ->all();
    }

    private static function member(User $user): StaffMember
    {
        return new StaffMember($user->id, $user->role->value, $user->name, $user->email);
    }
}
