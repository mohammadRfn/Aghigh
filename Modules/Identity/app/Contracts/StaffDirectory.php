<?php

declare(strict_types=1);

namespace Modules\Identity\Contracts;

/** Lookup of staff accounts (support_agent, admin) for modules that assign work to them, e.g. Ticketing. */
interface StaffDirectory
{
    /** The staff member with this id, or null when the user does not exist or is not staff. */
    public function find(string $userId): ?StaffMember;

    /**
     * Staff accounts ordered by name, newest accounts last; at most $limit.
     *
     * @return list<StaffMember>
     */
    public function list(int $limit): array;
}
