<?php

declare(strict_types=1);

namespace Modules\Ticketing\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Modules\Shared\Queue\Middleware\WithoutOverlappingOnState;
use Modules\Ticketing\Actions\CloseTicket;
use Modules\Ticketing\Enums\TicketStatus;
use Modules\Ticketing\Support\TicketLog;
use Modules\Ticketing\Support\TicketTime;
use Throwable;

/**
 * Scheduled (routes/console.php: onOneServer + withoutOverlapping; the job also holds a mutex on the `state` store):
 * closes resolved tickets the requester never answered for ticketing.auto_close_resolved_after_days days.
 * Idempotent and chunked, so tries 1: the next run is the retry.
 */
final class CloseStaleResolvedTickets implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 90; // below the default supervisor timeout (100 s) and retry_after

    /** @return list<object> */
    public function middleware(): array
    {
        return [(new WithoutOverlappingOnState('ticketing-auto-close'))->expireAfter(180)->dontRelease()];
    }

    public function handle(CloseTicket $close): void
    {
        $days = (int) config('ticketing.auto_close_resolved_after_days', 7);
        if ($days <= 0) {
            return;
        }
        $cutoff = TicketTime::db(TicketTime::now()->subDays($days));
        $ids = DB::table('tickets')
            ->where('status', TicketStatus::Resolved->value)
            ->where('resolved_at', '<', $cutoff)
            ->orderBy('resolved_at')
            ->limit((int) config('ticketing.auto_close_chunk', 200))
            ->pluck('id');

        foreach ($ids as $id) {
            $close->closeAsSystem((string) $id, $cutoff);
        }
    }

    public function failed(?Throwable $error = null): void
    {
        TicketLog::warning('ticketing_auto_close_failed', $error);
    }
}
