<?php

declare(strict_types=1);

namespace Modules\Shared\Status;

use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Modules\Shared\Metrics\Collectors\ReverbGauges;
use Modules\Shared\Metrics\MetricsStore;
use Modules\Shared\Metrics\Names;
use Modules\Shared\Metrics\ScrapeCache;
use Modules\Shared\Queue\QueueMetrics;
use Throwable;

/**
 * Public, read-only snapshot for the live status panel (GET /api/v1/status/live). Aggregates only: no ids, no paths,
 * no user data. Built from sources the app already has (host files, the metrics store, QueueMetrics, Reverb's
 * Pusher API) and cached for a few seconds on the `metrics` Redis db, so any number of open panels costs one
 * computation per window. A source that cannot be read yields null, never 0 (same rule as the Prometheus scrape).
 */
final class LiveStatus
{
    /** Route name of the endpoint: its own requests are left out of the HTTP numbers, so watching does not add load. */
    public const ROUTE = 'shared.status.live';

    private const CACHE_SECONDS = 2;

    private const PREVIOUS_KEY = 'status:http:previous';

    private const PREVIOUS_CPU_KEY = 'status:cpu:previous';

    public function __construct(
        private readonly MetricsStore $metrics,
        private readonly QueueMetrics $queues,
        private readonly ReverbGauges $reverb,
        private readonly ScrapeCache $cache,
        private readonly RedisFactory $redis,
    ) {}

    /** @return array<string, mixed> */
    public function snapshot(): array
    {
        return $this->cache->remember('live-status', self::CACHE_SECONDS, fn (): array => $this->collect());
    }

    /** @return array<string, mixed> */
    private function collect(): array
    {
        $host = HostProbe::snapshot();

        return [
            'collected_at' => now()->utc()->format('Y-m-d\TH:i:s.v\Z'),
            'cpu' => $host['cpu'] + ['pct' => $this->cpuPercent($host['cpu']['cores'])],
            'memory' => $host['memory'],
            'latency' => [
                'redis_ms' => $this->timed(fn () => $this->redis->connection('state')->command('ping')),
                'database_ms' => $this->timed(fn () => DB::select('select 1')),
            ],
            'http' => $this->http(),
            'queue' => $this->queue(),
            'websocket' => $this->websocket(),
        ];
    }

    /** Utilisation of this container between the previous and the current cpu.stat sample (same window rule as http). */
    private function cpuPercent(?float $cores): ?float
    {
        $current = HostProbe::cpuSample();
        if ($current === null) {
            return null;
        }
        $previous = null;
        try {
            $stored = Cache::store('state')->get(self::PREVIOUS_CPU_KEY);
            $previous = is_array($stored) && isset($stored['t'], $stored['usec']) ? $stored : null;
        } catch (Throwable) {
            // no previous sample: no percentage in this window
        }
        if ($previous === null || $current['t'] - (float) $previous['t'] >= 1.0) {
            try {
                Cache::store('state')->put(self::PREVIOUS_CPU_KEY, $current, 300);
            } catch (Throwable) {
                // best effort
            }
        }

        /** @var array{t: float, usec: int}|null $previous */
        return HostProbe::cpuPercent($previous, $current, $cores);
    }

    private function timed(callable $probe): ?float
    {
        $start = hrtime(true);
        try {
            $probe();
        } catch (Throwable) {
            return null;
        }

        return round((hrtime(true) - $start) / 1_000_000, 2);
    }

    /** @return array{rps: float|null, error_rate: float|null, p95_ms: float|null, window_seconds: float|null}|null */
    private function http(): ?array
    {
        $text = $this->metrics->render();
        if ($text === null) {
            return null;
        }
        $samples = ExpositionReader::samples($text);
        $exclude = ['route' => self::ROUTE];
        $current = [
            't' => microtime(true),
            'total' => ExpositionReader::sum($samples, Names::HTTP_REQUESTS, [], $exclude),
            'errors' => ExpositionReader::sum($samples, Names::HTTP_REQUESTS, ['status_class' => '5xx'], $exclude),
            'buckets' => ExpositionReader::buckets($samples, Names::HTTP_DURATION, $exclude),
        ];

        $previous = null;
        try {
            $stored = Cache::store('state')->get(self::PREVIOUS_KEY);
            $previous = is_array($stored) && isset($stored['t'], $stored['total'], $stored['errors'], $stored['buckets']) ? $stored : null;
        } catch (Throwable) {
            // no previous sample: this window has no rates
        }
        if ($previous === null || $current['t'] - (float) $previous['t'] >= 1.0) {
            try {
                Cache::store('state')->put(self::PREVIOUS_KEY, $current, 300);
            } catch (Throwable) {
                // best effort
            }
        }

        /** @var array{t: float, total: float, errors: float, buckets: array<string, float>}|null $previous */
        return ExpositionReader::window($previous, $current);
    }

    /** @return array{backlog: int|null, pending: int|null, by_queue: array<string, int|null>, oldest_age_seconds: int|null, estimated_wait_seconds: float|null, failed: int|null}|null */
    private function queue(): ?array
    {
        try {
            $snapshot = $this->queues->snapshot();
        } catch (Throwable) {
            return null;
        }
        $backlog = [];
        $pending = [];
        $ages = [];
        $waits = [];
        $byQueue = [];
        foreach ($snapshot['queues'] as $name => $queue) {
            $byQueue[$name] = $queue['pending'];
            if ($queue['total'] !== null) {
                $backlog[] = $queue['total'];
            }
            if ($queue['pending'] !== null) {
                $pending[] = $queue['pending'];
            }
            if ($queue['oldest_pending_age_seconds'] !== null) {
                $ages[] = $queue['oldest_pending_age_seconds'];
            }
            if ($queue['estimated_wait_seconds'] !== null) {
                $waits[] = (float) $queue['estimated_wait_seconds'];
            }
        }

        return [
            'backlog' => $backlog === [] ? null : array_sum($backlog),
            'pending' => $pending === [] ? null : array_sum($pending),
            'by_queue' => $byQueue,
            'oldest_age_seconds' => $ages === [] ? null : max($ages),
            'estimated_wait_seconds' => $waits === [] ? null : round(max($waits), 1),
            'failed' => $snapshot['failed']['stored'],
        ];
    }

    /** @return array{up: bool, connections: int|null}|null null = Reverb is not configured here */
    private function websocket(): ?array
    {
        try {
            $snapshot = $this->reverb->snapshot();
        } catch (Throwable) {
            return ['up' => false, 'connections' => null];
        }
        if ($snapshot === null) {
            return null;
        }

        return ['up' => $snapshot['up'], 'connections' => $snapshot['connections'] ?? null];
    }
}
