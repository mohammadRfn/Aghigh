<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Modules\Shared\Http\Controllers\StatusController;
use Modules\Shared\Http\Middleware\NoStore;
use Modules\Shared\Support\UnsafeEnvironment;

// Served under /api/v1 (see this module's RouteServiceProvider).

Route::get('shared/ping', fn () => response()->json([
    'module' => 'Shared',
    'status' => 'ok',
]))->name('shared.ping');

// Public, aggregate-only live status for the UI panel (docs/lobby.md). Per-IP limiter, fails open: it is read-only.
Route::get('status/live', StatusController::class)
    ->middleware(['throttle.sliding:status-live', NoStore::class])->name('shared.status.live');

// Task 7: local/testing/loadtest only. Shows which client IP Laravel resolved (through TrustProxies) so the
// trusted-proxy setup can be verified against the real compose stack: scripts/verify-trusted-proxy.sh.
if (UnsafeEnvironment::allows(app()->environment())) {
    Route::get('_debug/client-ip', fn (Request $request) => response()->json([
        'ip' => $request->ip(),
        'remote_addr' => $request->server('REMOTE_ADDR'),
        'from_trusted_proxy' => $request->isFromTrustedProxy(),
    ]))->name('shared.debug.client-ip');
}
