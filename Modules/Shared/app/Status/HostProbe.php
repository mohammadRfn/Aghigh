<?php

declare(strict_types=1);

namespace Modules\Shared\Status;

/**
 * CPU load and memory of THIS container (cgroup v2, then v1, then the host files). Everything the parsers do is pure;
 * the readers only fetch strings. Unreadable source = null, never 0.
 */
final class HostProbe
{
    /**
     * `cpu.pct` is not here: it needs two samples over time (see cpuSample() and cpuPercent(), used by LiveStatus).
     *
     * @return array{cpu: array{load1: float|null, cores: float|null}, memory: array{used_mb: int, limit_mb: int, pct: float}|null}
     */
    public static function snapshot(): array
    {
        $load = function_exists('sys_getloadavg') ? sys_getloadavg() : false;
        $load1 = is_array($load) ? round((float) $load[0], 2) : null;
        $cores = self::cores();

        return [
            'cpu' => [
                'load1' => $load1,
                'cores' => $cores,
            ],
            'memory' => self::memory(),
        ];
    }

    /** `usage_usec` (total CPU time of the cgroup, microseconds) from cgroup v2 cpu.stat. */
    public static function parseCpuUsageUsec(string $raw): ?int
    {
        return preg_match('/^usage_usec\s+(\d+)\s*$/m', $raw, $match) === 1 ? (int) $match[1] : null;
    }

    /**
     * One reading of this container's CPU time. Null when cgroup v2 cpu.stat is unreadable (v1, no cgroup): then there
     * is no honest number. /proc/loadavg would be the load of the whole host, not of this container.
     *
     * @return array{t: float, usec: int}|null
     */
    public static function cpuSample(): ?array
    {
        $raw = self::read('/sys/fs/cgroup/cpu.stat');
        $usec = $raw === null ? null : self::parseCpuUsageUsec($raw);

        return $usec === null ? null : ['t' => microtime(true), 'usec' => $usec];
    }

    /**
     * Pure: CPU utilisation of the container in percent of its cores between two samples (100 = every core busy).
     * Null without both samples, without cores, for a window < 0.5 s or > 120 s, or when the counter went backwards.
     *
     * @param  array{t: float, usec: int}|null  $previous
     * @param  array{t: float, usec: int}|null  $current
     */
    public static function cpuPercent(?array $previous, ?array $current, ?float $cores): ?float
    {
        if ($previous === null || $current === null || $cores === null || $cores <= 0.0) {
            return null;
        }
        $seconds = $current['t'] - $previous['t'];
        $used = $current['usec'] - $previous['usec'];
        if ($seconds < 0.5 || $seconds > 120.0 || $used < 0) {
            return null;
        }

        return round(min(100.0, $used / ($seconds * 1_000_000 * $cores) * 100), 1);
    }

    /** "max 100000" = no quota (null); "200000 100000" = 2 cores. */
    public static function parseCpuMax(string $raw): ?float
    {
        $parts = preg_split('/\s+/', trim($raw)) ?: [];
        if (count($parts) !== 2 || ! is_numeric($parts[0]) || ! is_numeric($parts[1]) || (float) $parts[1] <= 0.0) {
            return null;
        }

        return round((float) $parts[0] / (float) $parts[1], 2);
    }

    /** @return array{total: int, available: int}|null bytes */
    public static function parseMeminfo(string $raw): ?array
    {
        if (preg_match('/^MemTotal:\s+(\d+)\s+kB/m', $raw, $total) !== 1 || preg_match('/^MemAvailable:\s+(\d+)\s+kB/m', $raw, $available) !== 1) {
            return null;
        }

        return ['total' => (int) $total[1] * 1024, 'available' => (int) $available[1] * 1024];
    }

    /** `inactive_file` from cgroup v2 memory.stat (page cache that can be dropped). */
    public static function parseInactiveFile(string $raw): int
    {
        return preg_match('/^inactive_file\s+(\d+)/m', $raw, $match) === 1 ? (int) $match[1] : 0;
    }

    /**
     * Pure: used/limit bytes to the payload shape. A limit of 0 or below means unknown.
     *
     * @return array{used_mb: int, limit_mb: int, pct: float}|null
     */
    public static function usage(int $usedBytes, int $limitBytes): ?array
    {
        if ($limitBytes <= 0) {
            return null;
        }
        $used = max(0, min($usedBytes, $limitBytes));

        return [
            'used_mb' => (int) round($used / 1048576),
            'limit_mb' => (int) round($limitBytes / 1048576),
            'pct' => round($used / $limitBytes * 100, 1),
        ];
    }

    private static function cores(): ?float
    {
        $quota = self::read('/sys/fs/cgroup/cpu.max');
        if ($quota !== null && ($limited = self::parseCpuMax($quota)) !== null) {
            return $limited;
        }
        $info = self::read('/proc/cpuinfo');
        if ($info !== null && ($count = preg_match_all('/^processor\s*:/m', $info)) > 0) {
            return (float) $count;
        }

        return null;
    }

    /** @return array{used_mb: int, limit_mb: int, pct: float}|null */
    private static function memory(): ?array
    {
        $hostInfo = self::read('/proc/meminfo');
        $host = $hostInfo === null ? null : self::parseMeminfo($hostInfo);

        // cgroup v2, then v1; a missing or "unlimited" limit falls back to the host total.
        $current = self::read('/sys/fs/cgroup/memory.current');
        if ($current !== null && is_numeric(trim($current))) {
            $limitRaw = trim((string) self::read('/sys/fs/cgroup/memory.max'));
            $limit = is_numeric($limitRaw) ? (int) $limitRaw : ($host['total'] ?? 0);
            $used = (int) trim($current) - self::parseInactiveFile((string) self::read('/sys/fs/cgroup/memory.stat'));

            return self::usage($used, $limit);
        }
        $legacy = self::read('/sys/fs/cgroup/memory/memory.usage_in_bytes');
        if ($legacy !== null && is_numeric(trim($legacy))) {
            $limit = (int) trim((string) self::read('/sys/fs/cgroup/memory/memory.limit_in_bytes'));
            if ($limit <= 0 || $limit > 1 << 52) {
                $limit = $host['total'] ?? 0;
            }

            return self::usage((int) trim($legacy), $limit);
        }

        return $host === null ? null : self::usage($host['total'] - $host['available'], $host['total']);
    }

    private static function read(string $path): ?string
    {
        if (! is_readable($path)) {
            return null;
        }
        $content = @file_get_contents($path);

        return $content === false ? null : $content;
    }
}
