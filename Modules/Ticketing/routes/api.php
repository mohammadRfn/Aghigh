<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Shared\Http\Middleware\NoStore;
use Modules\Ticketing\Http\Controllers\EntryController;
use Modules\Ticketing\Http\Controllers\StaffController;
use Modules\Ticketing\Http\Controllers\TicketController;

Route::get('ticketing/ping', fn () => response()->json([
    'module' => 'Ticketing',
    'status' => 'ok',
]))->name('ticketing.ping');

/*
 | Support tickets (docs/ticketing.md). NoStore wraps auth:api (private data, even on 401). Per-user limiters run
 | AFTER auth:api; names and values live in config/rate-limits.php. Unknown, malformed and foreign ticket ids all
 | answer the same 404 (no existence leak). Fixed paths come first and `{ticket}` is constrained to a UUID.
 */
Route::middleware([NoStore::class, 'auth:api'])->name('ticketing.')->group(function (): void {
    Route::get('tickets/summary', [TicketController::class, 'summary'])
        ->middleware('throttle.sliding:ticket-read')->name('tickets.summary');
    Route::get('tickets/staff-members', [StaffController::class, 'index'])
        ->middleware('throttle.sliding:ticket-read')->name('tickets.staff');

    Route::get('tickets', [TicketController::class, 'index'])
        ->middleware('throttle.sliding:ticket-read')->name('tickets.index');
    Route::post('tickets', [TicketController::class, 'store'])
        ->middleware('throttle.sliding:ticket-create')->name('tickets.store');

    Route::get('tickets/{ticket}', [TicketController::class, 'show'])
        ->middleware('throttle.sliding:ticket-read')->whereUuid('ticket')->name('tickets.show');
    Route::patch('tickets/{ticket}', [TicketController::class, 'update'])
        ->middleware('throttle.sliding:ticket-manage')->whereUuid('ticket')->name('tickets.update');
    Route::post('tickets/{ticket}/assign', [TicketController::class, 'assign'])
        ->middleware('throttle.sliding:ticket-manage')->whereUuid('ticket')->name('tickets.assign');
    Route::post('tickets/{ticket}/close', [TicketController::class, 'close'])
        ->middleware('throttle.sliding:ticket-manage')->whereUuid('ticket')->name('tickets.close');
    Route::post('tickets/{ticket}/reopen', [TicketController::class, 'reopen'])
        ->middleware('throttle.sliding:ticket-manage')->whereUuid('ticket')->name('tickets.reopen');
    Route::post('tickets/{ticket}/rating', [TicketController::class, 'rate'])
        ->middleware('throttle.sliding:ticket-manage')->whereUuid('ticket')->name('tickets.rate');

    Route::get('tickets/{ticket}/entries', [EntryController::class, 'index'])
        ->middleware('throttle.sliding:ticket-read')->whereUuid('ticket')->name('entries.index');
    Route::post('tickets/{ticket}/entries', [EntryController::class, 'store'])
        ->middleware('throttle.sliding:ticket-reply')->whereUuid('ticket')->name('entries.store');
});
