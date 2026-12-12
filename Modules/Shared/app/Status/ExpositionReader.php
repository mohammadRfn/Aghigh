<?php

declare(strict_types=1);

namespace Modules\Shared\Status;

/**
 * Pure helpers over the Prometheus text exposition (the same text /internal/metrics serves) plus the window
 * arithmetic of the live status panel. No I/O, no framework: everything here is unit-tested.
 */
final class ExpositionReader
{
    /** @return list<array{name: string, labels: array<string, string>, value: float}> */
    public static function samples(string $text): array
    {
        $samples = [];
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            if (preg_match('/^([A-Za-z_:][A-Za-z0-9_:]*)(?:\{(.*)\})?\s+(\S+)(?:\s+-?\d+)?$/', $line, $match) !== 1) {
                continue;
            }
            $value = self::number($match[3]);
            if ($value === null) {
                continue;
            }
            $samples[] = ['name' => $match[1], 'labels' => self::labels($match[2]), 'value' => $value];
        }

        return $samples;
    }

    /**
     * Sum of a metric over every label set that contains all of $where and none of $exclude.
     *
     * @param  list<array{name: string, labels: array<string, string>, value: float}>  $samples
     * @param  array<string, string>  $where
     * @param  array<string, string>  $exclude
     */
    public static function sum(array $samples, string $name, array $where = [], array $exclude = []): float
    {
        $total = 0.0;
        foreach ($samples as $sample) {
            if ($sample['name'] === $name && self::matches($sample['labels'], $where, $exclude)) {
                $total += $sample['value'];
            }
        }

        return $total;
    }

    /**
     * Cumulative histogram buckets summed over label sets: le => count ("+Inf" is the total).
     *
     * @param  list<array{name: string, labels: array<string, string>, value: float}>  $samples
     * @param  array<string, string>  $exclude
     * @return array<string, float>
     */
    public static function buckets(array $samples, string $histogram, array $exclude = []): array
    {
        $buckets = [];
        foreach ($samples as $sample) {
            if ($sample['name'] !== $histogram.'_bucket' || ! isset($sample['labels']['le']) || ! self::matches($sample['labels'], [], $exclude)) {
                continue;
            }
            $le = $sample['labels']['le'];
            $buckets[$le] = ($buckets[$le] ?? 0.0) + $sample['value'];
        }

        return $buckets;
    }

    /**
     * Like PromQL histogram_quantile over cumulative buckets (linear interpolation inside a bucket; a rank that
     * falls into +Inf answers the largest finite bound). null without observations.
     *
     * @param  array<string, float>  $buckets
     */
    public static function quantile(float $q, array $buckets): ?float
    {
        $points = [];
        foreach ($buckets as $le => $count) {
            $points[] = [$le === '+Inf' ? INF : (float) $le, $count];
        }
        if ($points === []) {
            return null;
        }
        usort($points, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $total = (float) $points[array_key_last($points)][1];
        if ($total <= 0.0) {
            return null;
        }
        $rank = max(0.0, min(1.0, $q)) * $total;
        $previousBound = 0.0;
        $previousCount = 0.0;
        foreach ($points as [$bound, $count]) {
            if ($count >= $rank) {
                if ($bound === INF) {
                    return $previousBound;
                }
                if ($count <= $previousCount) {
                    return $bound;
                }

                return $previousBound + ($bound - $previousBound) * (($rank - $previousCount) / ($count - $previousCount));
            }
            $previousBound = $bound;
            $previousCount = $count;
        }

        return $previousBound;
    }

    /**
     * Request rate, 5xx share and p95 between two samples of the cumulative counters. Every number is null when the
     * window is unusable (no previous sample, too short, too old, or a counter went backwards after a reset).
     *
     * @param  array{t: float, total: float, errors: float, buckets: array<string, float>}|null  $previous
     * @param  array{t: float, total: float, errors: float, buckets: array<string, float>}  $current
     * @return array{rps: float|null, error_rate: float|null, p95_ms: float|null, window_seconds: float|null}
     */
    public static function window(?array $previous, array $current): array
    {
        $none = ['rps' => null, 'error_rate' => null, 'p95_ms' => null, 'window_seconds' => null];
        if ($previous === null) {
            return $none;
        }
        $seconds = $current['t'] - $previous['t'];
        $requests = $current['total'] - $previous['total'];
        if ($seconds < 0.5 || $seconds > 120.0 || $requests < 0.0) {
            return $none;
        }
        $deltas = [];
        foreach ($current['buckets'] as $le => $count) {
            $delta = $count - ($previous['buckets'][$le] ?? 0.0);
            if ($delta < 0.0) {
                return $none;
            }
            $deltas[$le] = $delta;
        }
        $p95 = $requests > 0.0 ? self::quantile(0.95, $deltas) : null;

        return [
            'rps' => round($requests / $seconds, 2),
            'error_rate' => $requests > 0.0 ? round(max(0.0, $current['errors'] - $previous['errors']) / $requests, 4) : null,
            'p95_ms' => $p95 === null ? null : round($p95 * 1000, 1),
            'window_seconds' => round($seconds, 1),
        ];
    }

    /**
     * @param  array<string, string>  $labels
     * @param  array<string, string>  $where
     * @param  array<string, string>  $exclude
     */
    private static function matches(array $labels, array $where, array $exclude): bool
    {
        foreach ($where as $key => $value) {
            if (($labels[$key] ?? null) !== $value) {
                return false;
            }
        }
        foreach ($exclude as $key => $value) {
            if (($labels[$key] ?? null) === $value) {
                return false;
            }
        }

        return true;
    }

    /** @return array<string, string> */
    private static function labels(string $raw): array
    {
        $labels = [];
        if (preg_match_all('/([A-Za-z_][A-Za-z0-9_]*)="((?:[^"\\\\]|\\\\.)*)"/', $raw, $matches, PREG_SET_ORDER) > 0) {
            foreach ($matches as $match) {
                $labels[$match[1]] = strtr($match[2], ['\\\\' => '\\', '\\"' => '"', '\\n' => "\n"]);
            }
        }

        return $labels;
    }

    private static function number(string $raw): ?float
    {
        return match ($raw) {
            '+Inf', 'Inf' => INF,
            '-Inf' => -INF,
            'NaN' => null,
            default => is_numeric($raw) ? (float) $raw : null,
        };
    }
}
