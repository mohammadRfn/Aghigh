<?php

declare(strict_types=1);

namespace Modules\Ticketing\Http\Controllers;

use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Modules\Identity\Contracts\CurrentUser;
use Modules\Identity\Contracts\StaffDirectory;
use Modules\Identity\Contracts\StaffMember;
use Modules\Ticketing\Exceptions\TicketProblem;
use Modules\Ticketing\Policies\TicketPolicy;

#[Group('Ticketing')]
final class StaffController
{
    /** The assignee picker: support agents and administrators. Staff only. */
    public function index(CurrentUser $actor, TicketPolicy $policy, StaffDirectory $staff): JsonResponse
    {
        if (! $policy->isStaff($actor)) {
            throw TicketProblem::forbidden('Only support staff can list assignees.');
        }

        return new JsonResponse(['data' => array_map(
            fn (StaffMember $member): array => ['id' => $member->id, 'name' => $member->name, 'email' => $member->email, 'role' => $member->role],
            $staff->list((int) config('ticketing.staff_list_max', 200)),
        )]);
    }
}
