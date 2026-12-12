<?php

declare(strict_types=1);

namespace Modules\Shared\Http\Controllers;

use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Modules\Shared\Status\LiveStatus;

#[Group('Status')]
final class StatusController
{
    /** Public, aggregate-only server status for the live panel. Cached server-side for a few seconds. */
    public function __invoke(LiveStatus $status): JsonResponse
    {
        return new JsonResponse(['data' => $status->snapshot()]);
    }
}
