<?php

declare(strict_types=1);

use Modules\Shared\Status\HostProbe;

it('reads usage_usec from cgroup v2 cpu.stat and nothing else', function (): void {
    $stat = "usage_usec 123456789\nuser_usec 100\nsystem_usec 200\nnr_periods 0\n";
    expect(HostProbe::parseCpuUsageUsec($stat))->toBe(123456789)
        ->and(HostProbe::parseCpuUsageUsec("user_usec 5\nsystem_usec 6\n"))->toBeNull()
        ->and(HostProbe::parseCpuUsageUsec('garbage'))->toBeNull()
        ->and(HostProbe::parseCpuUsageUsec(''))->toBeNull();
});

it('turns two cpu samples into the utilisation of the container cores', function (): void {
    $a = ['t' => 100.0, 'usec' => 5_000_000];

    // 2 cores, 10 s window, 10 s of CPU time used = 50 %: not the load of the host
    expect(HostProbe::cpuPercent($a, ['t' => 110.0, 'usec' => 15_000_000], 2.0))->toBe(50.0)
        ->and(HostProbe::cpuPercent($a, ['t' => 110.0, 'usec' => 5_000_000], 2.0))->toBe(0.0)
        ->and(HostProbe::cpuPercent($a, ['t' => 102.0, 'usec' => 5_500_000], 0.5))->toBe(50.0);
});

it('never reports more than 100 percent', function (): void {
    expect(HostProbe::cpuPercent(['t' => 0.0, 'usec' => 0], ['t' => 1.0, 'usec' => 9_000_000], 1.0))->toBe(100.0);
});

it('gives no percentage for a missing, too short, too old or reset window', function (): void {
    $a = ['t' => 100.0, 'usec' => 5_000_000];
    $b = ['t' => 110.0, 'usec' => 6_000_000];

    expect(HostProbe::cpuPercent(null, $b, 2.0))->toBeNull()
        ->and(HostProbe::cpuPercent($a, null, 2.0))->toBeNull()
        ->and(HostProbe::cpuPercent($a, $b, null))->toBeNull()
        ->and(HostProbe::cpuPercent($a, $b, 0.0))->toBeNull()
        ->and(HostProbe::cpuPercent($a, ['t' => 100.2, 'usec' => 5_100_000], 2.0))->toBeNull()
        ->and(HostProbe::cpuPercent($a, ['t' => 300.0, 'usec' => 6_000_000], 2.0))->toBeNull()
        ->and(HostProbe::cpuPercent($a, ['t' => 110.0, 'usec' => 1_000], 2.0))->toBeNull();
});
