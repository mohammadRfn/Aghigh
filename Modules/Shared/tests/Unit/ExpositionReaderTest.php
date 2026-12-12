<?php

declare(strict_types=1);

use Modules\Shared\Status\ExpositionReader;
use Modules\Shared\Status\HostProbe;

$text = <<<'TXT'
# HELP aghigh_http_requests_total HTTP requests
# TYPE aghigh_http_requests_total counter
aghigh_http_requests_total{route="catalog.products.index",method="GET",status_class="2xx"} 90
aghigh_http_requests_total{route="orders.store",method="POST",status_class="5xx"} 4
aghigh_http_requests_total{route="shared.status.live",method="GET",status_class="2xx"} 500
# TYPE aghigh_http_request_duration_seconds histogram
aghigh_http_request_duration_seconds_bucket{route="a",method="GET",le="0.1"} 50
aghigh_http_request_duration_seconds_bucket{route="a",method="GET",le="0.5"} 90
aghigh_http_request_duration_seconds_bucket{route="a",method="GET",le="+Inf"} 100
aghigh_http_request_duration_seconds_bucket{route="shared.status.live",method="GET",le="+Inf"} 999
weird line without value
aghigh_nan_metric NaN
TXT;

it('parses samples, labels and skips comments and garbage', function () use ($text): void {
    $samples = ExpositionReader::samples($text);
    expect($samples)->toHaveCount(7)
        ->and($samples[0])->toBe(['name' => 'aghigh_http_requests_total', 'labels' => ['route' => 'catalog.products.index', 'method' => 'GET', 'status_class' => '2xx'], 'value' => 90.0]);
});

it('sums counters with where and exclude filters', function () use ($text): void {
    $samples = ExpositionReader::samples($text);
    $own = ['route' => 'shared.status.live'];
    expect(ExpositionReader::sum($samples, 'aghigh_http_requests_total'))->toBe(594.0)
        ->and(ExpositionReader::sum($samples, 'aghigh_http_requests_total', [], $own))->toBe(94.0)
        ->and(ExpositionReader::sum($samples, 'aghigh_http_requests_total', ['status_class' => '5xx'], $own))->toBe(4.0);
});

it('sums cumulative buckets over label sets and drops excluded routes', function () use ($text): void {
    $buckets = ExpositionReader::buckets(ExpositionReader::samples($text), 'aghigh_http_request_duration_seconds', ['route' => 'shared.status.live']);
    expect($buckets)->toBe(['0.1' => 50.0, '0.5' => 90.0, '+Inf' => 100.0]);
});

it('computes quantiles like histogram_quantile', function (): void {
    $buckets = ['0.1' => 50.0, '0.5' => 90.0, '+Inf' => 100.0];
    expect(ExpositionReader::quantile(0.5, $buckets))->toEqualWithDelta(0.1, 1e-9)
        ->and(ExpositionReader::quantile(0.7, $buckets))->toEqualWithDelta(0.1 + 0.4 * (20 / 40), 1e-9)
        ->and(ExpositionReader::quantile(0.95, $buckets))->toBe(0.5) // falls into +Inf: largest finite bound
        ->and(ExpositionReader::quantile(0.95, []))->toBeNull()
        ->and(ExpositionReader::quantile(0.95, ['+Inf' => 0.0]))->toBeNull();
});

it('turns two counter samples into rate, error share and p95', function (): void {
    $previous = ['t' => 100.0, 'total' => 100.0, 'errors' => 1.0, 'buckets' => ['0.1' => 40.0, '0.5' => 90.0, '+Inf' => 100.0]];
    $current = ['t' => 102.0, 'total' => 140.0, 'errors' => 3.0, 'buckets' => ['0.1' => 70.0, '0.5' => 130.0, '+Inf' => 140.0]];
    expect(ExpositionReader::window($previous, $current))->toBe(['rps' => 20.0, 'error_rate' => 0.05, 'p95_ms' => 420.0, 'window_seconds' => 2.0]);
});

it('gives no rates for a missing, too short, too old or reset window', function (): void {
    $none = ['rps' => null, 'error_rate' => null, 'p95_ms' => null, 'window_seconds' => null];
    $sample = ['t' => 100.0, 'total' => 10.0, 'errors' => 0.0, 'buckets' => ['+Inf' => 10.0]];
    expect(ExpositionReader::window(null, $sample))->toBe($none)
        ->and(ExpositionReader::window($sample, ['t' => 100.2] + $sample))->toBe($none)
        ->and(ExpositionReader::window($sample, ['t' => 400.0] + $sample))->toBe($none)
        ->and(ExpositionReader::window($sample, ['t' => 102.0, 'total' => 3.0] + $sample))->toBe($none)
        ->and(ExpositionReader::window($sample, ['t' => 102.0, 'buckets' => ['+Inf' => 4.0]] + $sample))->toBe($none);
});

it('reports 0 rps with no error rate when nothing was served in a valid window', function (): void {
    $sample = ['t' => 100.0, 'total' => 10.0, 'errors' => 0.0, 'buckets' => ['+Inf' => 10.0]];
    expect(ExpositionReader::window($sample, ['t' => 102.0] + $sample))->toBe(['rps' => 0.0, 'error_rate' => null, 'p95_ms' => null, 'window_seconds' => 2.0]);
});

it('parses cgroup and proc files', function (): void {
    expect(HostProbe::parseCpuMax('max 100000'))->toBeNull()
        ->and(HostProbe::parseCpuMax('200000 100000'))->toBe(2.0)
        ->and(HostProbe::parseCpuMax('garbage'))->toBeNull()
        ->and(HostProbe::parseMeminfo("MemTotal:       16000000 kB\nMemFree: 1 kB\nMemAvailable:    4000000 kB\n"))->toBe(['total' => 16000000 * 1024, 'available' => 4000000 * 1024])
        ->and(HostProbe::parseMeminfo('nothing'))->toBeNull()
        ->and(HostProbe::parseInactiveFile("anon 1\ninactive_file 4096\nactive_file 1\n"))->toBe(4096)
        ->and(HostProbe::usage(512 * 1048576, 1024 * 1048576))->toBe(['used_mb' => 512, 'limit_mb' => 1024, 'pct' => 50.0])
        ->and(HostProbe::usage(5, 0))->toBeNull();
});
