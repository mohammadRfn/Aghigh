#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 | Task 12: bench-report.
 |
 | Renders the GENERATED sections of README.md and docs/limitations.md from the curated result files in
 | docs/benchmarks/ (format: loadtests/results/SCHEMA.md, schema_version 1). It never measures and never guesses:
 | every number it prints is read from a result file, from loadtests/config/thresholds.json, or from compose.yaml /
 | .env.docker.example (configuration, labelled as such). Values the author stated by hand come from
 | scripts/bench-report.config.json and are printed with the source `user-stated`.
 |
 | Filter (docs/benchmarks/README.md): only OFFICIAL series reach the Results tables: >= min_runs runs of one
 | scenario+variant on ONE commit, every run with run.git_dirty=false, run.env.observability_stack=down and
 | invariants.verdict.passed=true. Runs with the observability stack up are shown as resource cost only (never their
 | latency), docs/benchmarks/experiments/* in a separate "not a baseline" section, everything else is listed as
 | excluded with the reason. A summary-*.json that disagrees with its run files is an input error.
 |
 | Usage (make bench-report runs --write; the CI job `docs` then fails on `git diff --exit-code`):
 |   php scripts/bench-report.php --write            rewrite the marked sections in place (default)
 |   php scripts/bench-report.php --check            exit 1 if a marked section is stale; nothing is written
 |   php scripts/bench-report.php --stdout=results   print one section: results | environment | debt | limitations
 |   --root=DIR  --config=FILE                       another checkout / fixtures (tests/Unit/BenchReportTest.php)
 |
 | Exit codes: 0 ok, 1 stale (--check), 2 input error (unknown schema_version, missing marker, summary mismatch,
 | a linked ADR/test/doc that does not exist, a file name that does not match scenario-variant-run.id, ...).
 |
 | Plain PHP >= 8.2: no Composer autoload, no Laravel boot. It runs in the app container (make bench-report) and on
 | the CI runner (make bench-report PHP_CLI=php). Output is deterministic: no clock, files sorted by name.
 */

namespace Aghigh\BenchReport;

use FilesystemIterator;
use JsonException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

final class InputError extends RuntimeException {}

final class Data
{
    public static function get(mixed $node, string $path): mixed
    {
        foreach (explode('.', $path) as $key) {
            if (! is_array($node) || ! array_key_exists($key, $node)) {
                return null;
            }
            $node = $node[$key];
        }

        return $node;
    }

    /**
     * @return array<mixed>
     */
    public static function json(string $path): array
    {
        $raw = is_file($path) ? file_get_contents($path) : false;
        if ($raw === false) {
            throw new InputError("cannot read {$path}");
        }
        try {
            $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InputError("{$path}: invalid JSON ({$e->getMessage()})");
        }
        if (! is_array($data)) {
            throw new InputError("{$path}: the top level is not an object");
        }

        return $data;
    }

    /**
     * @return list<string> absolute paths with forward slashes, sorted
     */
    public static function files(string $dir, string $suffix): array
    {
        $out = [];
        if (! is_dir($dir)) {
            return $out;
        }
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file instanceof SplFileInfo && $file->isFile() && str_ends_with($file->getFilename(), $suffix)) {
                $out[] = str_replace('\\', '/', $file->getPathname());
            }
        }
        sort($out, SORT_STRING);

        return $out;
    }

    /**
     * @param  array<mixed>  $list
     * @return list<string>
     */
    public static function strings(array $list): array
    {
        return array_values(array_map(static fn (mixed $v): string => is_scalar($v) ? (string) $v : '', $list));
    }
}

final class Stats
{
    public function __construct(
        public readonly float $median,
        public readonly float $min,
        public readonly float $max,
        public readonly int $n,
    ) {}

    /**
     * Same definition as loadtests/scripts/summarize.sh: even n = mean of the two middle values. Nulls are skipped.
     *
     * @param  list<mixed>  $values
     */
    public static function of(array $values): ?self
    {
        $nums = [];
        foreach ($values as $value) {
            if (is_int($value) || is_float($value)) {
                $nums[] = (float) $value;
            }
        }
        if ($nums === []) {
            return null;
        }
        sort($nums);
        $n = count($nums);
        $mid = intdiv($n, 2);
        $median = $n % 2 === 1 ? $nums[$mid] : ($nums[$mid - 1] + $nums[$mid]) / 2;

        return new self($median, $nums[0], $nums[$n - 1], $n);
    }

    public function overlaps(self $other): bool
    {
        return $this->min <= $other->max && $other->min <= $this->max;
    }
}

final class Fmt
{
    public static function number(float $value, int $decimals): string
    {
        $s = number_format($value, $decimals, '.', '');
        if (str_contains($s, '.')) {
            $s = rtrim(rtrim($s, '0'), '.');
        }

        return $s === '-0' ? '0' : $s;
    }

    public static function value(mixed $value, string $fmt): string
    {
        if ($value === null) {
            return 'n/a';
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_array($value)) {
            return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        if (! is_int($value) && ! is_float($value)) {
            return is_scalar($value) ? (string) $value : '';
        }
        $v = (float) $value;

        return match ($fmt) {
            'ms' => self::number($v, abs($v) >= 1000 ? 0 : (abs($v) >= 100 ? 1 : 2)),
            'rps', 'ratio' => self::number($v, 2),
            'pct' => self::number($v * 100, 2).' %',
            'int' => self::number($v, 0),
            'mib' => self::number($v / 1048576, 1),
            'mibh' => self::number($v / 1048576, 2),
            'gib' => self::number($v / 1073741824, 2).' GiB',
            's' => self::number($v, abs($v) < 1 ? 3 : 1),
            'min' => self::number($v / 60, 1),
            'cpu' => self::number($v, 1),
            default => self::number($v, 3),
        };
    }

    public static function stats(?Stats $s, string $fmt): string
    {
        if ($s === null) {
            return 'n/a';
        }
        $median = self::value($s->median, $fmt);
        if ($s->n === 1) {
            return $median;
        }
        $min = self::value($s->min, $fmt);
        $max = self::value($s->max, $fmt);

        return $min === $max ? "{$median} (all {$s->n})" : "{$median} ({$min}–{$max})";
    }

    /**
     * @param  list<mixed>  $values
     */
    public static function perRun(array $values, string $fmt): string
    {
        return implode(' / ', array_map(static fn (mixed $v): string => self::value($v, $fmt), $values));
    }

    public static function bytes(int $bytes): string
    {
        if ($bytes > 0 && $bytes % 1073741824 === 0) {
            return intdiv($bytes, 1073741824).' GiB';
        }

        return self::number($bytes / 1048576, 1).' MiB';
    }

    public static function memToBytes(string $s): ?int
    {
        if (preg_match('/^\s*(\d+(?:\.\d+)?)\s*([kmgt]?)i?b?\s*$/i', $s, $m) !== 1) {
            return null;
        }
        $mult = ['' => 1, 'k' => 1024, 'm' => 1048576, 'g' => 1073741824, 't' => 1099511627776][strtolower($m[2])];

        return (int) round((float) $m[1] * $mult);
    }
}

final class Md
{
    /**
     * @param  list<string>  $header
     * @param  list<list<string>>  $rows
     * @return list<string>
     */
    public static function table(array $header, array $rows): array
    {
        $lines = ['| '.implode(' | ', array_map(self::cell(...), $header)).' |'];
        $lines[] = '|'.str_repeat('---|', count($header));
        foreach ($rows as $row) {
            $lines[] = '| '.implode(' | ', array_map(self::cell(...), $row)).' |';
        }

        return $lines;
    }

    public static function cell(string $s): string
    {
        return str_replace(['|', "\r", "\n"], ['\|', ' ', ' '], $s);
    }

    public static function code(string $s): string
    {
        return '`'.str_replace('`', "'", $s).'`';
    }
}

final class Run
{
    /**
     * @param  array<mixed>  $data
     */
    public function __construct(
        public readonly string $file,
        public readonly ?string $experiment,
        public readonly array $data,
    ) {}

    public function get(string $path): mixed
    {
        return Data::get($this->data, $path);
    }

    public function scenario(): string
    {
        return $this->str('scenario');
    }

    public function variant(): string
    {
        return $this->str('variant');
    }

    public function id(): string
    {
        return $this->str('run.id');
    }

    public function sha(): ?string
    {
        $sha = $this->get('run.git_sha');

        return is_string($sha) && $sha !== '' ? $sha : null;
    }

    public function shortSha(): string
    {
        return $this->sha() === null ? 'unknown' : substr((string) $this->sha(), 0, 7);
    }

    public function obs(): string
    {
        $obs = $this->get('run.env.observability_stack');

        return is_string($obs) ? $obs : 'unknown';
    }

    public function verdictPassed(): ?bool
    {
        $passed = $this->get('invariants.verdict.passed');

        return is_bool($passed) ? $passed : null;
    }

    public function date(): string
    {
        return preg_match('/^(\d{4})(\d{2})(\d{2})T/', $this->id(), $m) === 1 ? "{$m[1]}-{$m[2]}-{$m[3]}" : 'unknown';
    }

    private function str(string $path): string
    {
        $value = $this->get($path);

        return is_scalar($value) ? (string) $value : '';
    }
}

final class Series
{
    /**
     * @param  list<Run>  $runs  sorted by run id
     */
    public function __construct(
        public readonly string $scenario,
        public readonly string $variant,
        public readonly array $runs,
    ) {}

    public function key(): string
    {
        return $this->scenario.'/'.$this->variant;
    }

    /**
     * @return list<string> empty = official
     */
    public function exclusionReasons(int $minRuns): array
    {
        $reasons = [];
        if (count($this->runs) < $minRuns) {
            $reasons[] = sprintf('%d run(s) on commit %s; an official series needs %d', count($this->runs), $this->shortSha(), $minRuns);
        }
        $checks = [
            'run.git_sha is null' => static fn (Run $r): bool => $r->sha() === null,
            'run.git_dirty is not false' => static fn (Run $r): bool => $r->get('run.git_dirty') !== false,
            'run.env.observability_stack is not down' => static fn (Run $r): bool => $r->obs() !== 'down',
            'invariants is null (after-run did not run)' => static fn (Run $r): bool => $r->get('invariants') === null,
            'invariants.verdict.passed is not true' => static fn (Run $r): bool => $r->verdictPassed() !== true,
        ];
        foreach ($checks as $reason => $bad) {
            $ids = array_map(static fn (Run $r): string => $r->id(), array_values(array_filter($this->runs, $bad)));
            if ($ids !== []) {
                $reasons[] = $reason.' in '.implode(', ', $ids);
            }
        }

        return $reasons;
    }

    public function sha(): ?string
    {
        $shas = array_values(array_unique(array_map(static fn (Run $r): string => (string) $r->sha(), $this->runs)));

        return count($shas) === 1 && $shas[0] !== '' ? $shas[0] : null;
    }

    public function shortSha(): string
    {
        return $this->runs === [] ? 'unknown' : $this->runs[0]->shortSha();
    }

    public function lastId(): string
    {
        return $this->runs === [] ? '' : $this->runs[count($this->runs) - 1]->id();
    }

    /**
     * @return list<string>
     */
    public function runIds(): array
    {
        return array_map(static fn (Run $r): string => $r->id(), $this->runs);
    }

    public function dates(): string
    {
        $dates = array_values(array_unique(array_map(static fn (Run $r): string => $r->date(), $this->runs)));
        sort($dates);

        return count($dates) === 1 ? $dates[0] : $dates[0].' to '.$dates[count($dates) - 1];
    }

    /**
     * @return list<mixed>
     */
    public function values(string $path): array
    {
        return array_map(static fn (Run $r): mixed => $r->get($path), $this->runs);
    }

    public function stats(string $path): ?Stats
    {
        return Stats::of($this->values($path));
    }
}

final class Dataset
{
    /** @var list<Run> */
    public array $rootRuns = [];

    /** @var array<string, list<Run>> experiment name => runs */
    public array $experimentRuns = [];

    /** @var array<string, array{experiment: ?string, groups: list<array<mixed>>}> file => summary */
    public array $summaries = [];

    public static function load(string $root, string $dir): self
    {
        $base = rtrim($root, '/').'/'.$dir;
        if (! is_dir($base)) {
            throw new InputError("{$dir} not found under {$root}");
        }
        $set = new self;
        foreach (Data::files($base, '.json') as $abs) {
            $inner = substr($abs, strlen($base) + 1);
            $rel = $dir.'/'.$inner;
            $sub = dirname($inner);
            $experiment = null;
            if ($sub !== '.') {
                $parts = explode('/', $sub);
                if ($parts[0] !== 'experiments' || count($parts) !== 2) {
                    throw new InputError("{$rel}: result files live in {$dir}/ or {$dir}/experiments/<name>/ only");
                }
                $experiment = $parts[1];
            }
            $data = Data::json($abs);
            if (array_key_exists('summary_schema_version', $data)) {
                if ($data['summary_schema_version'] !== 1) {
                    throw new InputError("{$rel}: summary_schema_version ".json_encode($data['summary_schema_version']).' is not supported');
                }
                $groups = is_array($data['groups'] ?? null) ? array_values(array_filter($data['groups'], 'is_array')) : [];
                $set->summaries[$rel] = ['experiment' => $experiment, 'groups' => $groups];

                continue;
            }
            if (! array_key_exists('schema_version', $data)) {
                throw new InputError("{$rel}: neither a result file (schema_version) nor a summary file (summary_schema_version)");
            }
            if ($data['schema_version'] !== 1) {
                throw new InputError("{$rel}: schema_version ".json_encode($data['schema_version']).' is not supported: teach bench-report.php the new version (loadtests/results/SCHEMA.md)');
            }
            $run = new Run($rel, $experiment, $data);
            $expected = $run->scenario().'-'.$run->variant().'-'.$run->id().'.json';
            if (basename($abs) !== $expected) {
                throw new InputError("{$rel}: the file name must stay <scenario>-<variant>-<run.id>.json ({$expected}); see docs/benchmarks/README.md");
            }
            if ($experiment === null) {
                $set->rootRuns[] = $run;
            } else {
                $set->experimentRuns[$experiment][] = $run;
            }
        }
        ksort($set->experimentRuns);

        return $set;
    }
}

final class Selection
{
    /** @var array<string, Series> "scenario/variant" => the official series */
    public array $official = [];

    /** @var list<array{series: Series, reasons: list<string>}> */
    public array $excluded = [];

    /** @var list<Series> qualifying but older than the official series of the same scenario/variant */
    public array $superseded = [];

    /** @var list<Run> runs with the observability stack up: resource cost only */
    public array $resourceOnly = [];

    /** @var array<string, string> series key => summary file */
    public array $summaryFile = [];

    public static function make(Dataset $data, int $minRuns): self
    {
        $sel = new self;
        $groups = [];
        foreach ($data->rootRuns as $run) {
            if ($run->obs() === 'up') {
                $sel->resourceOnly[] = $run;

                continue;
            }
            $groups[$run->scenario().'/'.$run->variant()][$run->sha() ?? 'unknown'][] = $run;
        }
        ksort($groups);
        foreach ($groups as $bySha) {
            ksort($bySha);
            $qualified = [];
            foreach ($bySha as $runs) {
                usort($runs, static fn (Run $a, Run $b): int => strcmp($a->id(), $b->id()));
                $series = new Series($runs[0]->scenario(), $runs[0]->variant(), $runs);
                $reasons = $series->exclusionReasons($minRuns);
                if ($reasons === []) {
                    $qualified[] = $series;
                } else {
                    $sel->excluded[] = ['series' => $series, 'reasons' => $reasons];
                }
            }
            usort($qualified, static fn (Series $a, Series $b): int => strcmp($b->lastId(), $a->lastId()));
            $newest = array_shift($qualified);
            if ($newest !== null) {
                $sel->official[$newest->key()] = $newest;
                array_push($sel->superseded, ...$qualified);
            }
        }
        $sel->attachSummaries($data);

        return $sel;
    }

    private function attachSummaries(Dataset $data): void
    {
        foreach ($this->official as $key => $series) {
            foreach ($data->summaries as $file => $summary) {
                if ($summary['experiment'] !== null) {
                    continue;
                }
                foreach ($summary['groups'] as $group) {
                    if (($group['scenario'] ?? null) !== $series->scenario || ($group['variant'] ?? null) !== $series->variant) {
                        continue;
                    }
                    $ids = Data::strings(is_array($group['run_ids'] ?? null) ? $group['run_ids'] : []);
                    sort($ids);
                    if ($ids !== $series->runIds()) {
                        continue;
                    }
                    foreach (['p50', 'p90', 'p95', 'p99', 'rps', 'error_rate'] as $metric) {
                        $ours = $series->stats('metrics.'.$metric)?->median;
                        $theirs = Data::get($group, $metric.'.median');
                        if (! self::same($ours, $theirs)) {
                            throw new InputError("{$file}: {$key} {$metric} median ".json_encode($theirs).' disagrees with the run files ('.json_encode($ours).')');
                        }
                    }
                    $this->summaryFile[$key] ??= $file;
                }
            }
        }
    }

    private static function same(?float $ours, mixed $theirs): bool
    {
        if ($ours === null || $theirs === null) {
            return $ours === null && $theirs === null;
        }
        if (! is_int($theirs) && ! is_float($theirs)) {
            return false;
        }

        return abs($ours - (float) $theirs) <= 1e-6 * max(1.0, abs($ours));
    }
}

/** Configuration values (not measurements): .env.docker.example first, then the ${VAR:-default} of compose.yaml. */
final class Configured
{
    /**
     * @param  array<string, string>  $env
     * @param  array<string, string>  $defaults
     */
    public function __construct(private array $env, private array $defaults) {}

    public static function load(string $root): self
    {
        $env = [];
        $envFile = $root.'/.env.docker.example';
        foreach (is_file($envFile) ? (file($envFile, FILE_IGNORE_NEW_LINES) ?: []) : [] as $line) {
            if (preg_match('/^([A-Z][A-Z0-9_]*)=(.*)$/', trim($line), $m) === 1) {
                $env[$m[1]] = trim($m[2], " \t\"'");
            }
        }
        $defaults = [];
        $compose = is_file($root.'/compose.yaml') ? (string) file_get_contents($root.'/compose.yaml') : '';
        if (preg_match_all('/\$\{([A-Z][A-Z0-9_]*):-([^}]*)\}/', $compose, $all, PREG_SET_ORDER) > 0) {
            foreach ($all as $m) {
                $defaults[$m[1]] ??= $m[2];
            }
        }

        return new self($env, $defaults);
    }

    /**
     * @return array{value: ?string, source: string}
     */
    public function resolve(string $var): array
    {
        if (($this->env[$var] ?? '') !== '') {
            return ['value' => $this->env[$var], 'source' => '`.env.docker.example`'];
        }
        if (array_key_exists($var, $this->defaults)) {
            return ['value' => $this->defaults[$var], 'source' => '`compose.yaml` default'];
        }

        return ['value' => null, 'source' => 'not set'];
    }
}

/** Open TODO(measure) lines in the docs, with the command that closes them. */
final class Debt
{
    /**
     * @param  array<string, mixed>  $cfg
     * @return array{open: list<array{file: string, heading: string, excerpt: string, commands: list<string>}>, legend: list<string>}
     */
    public static function scan(string $root, array $cfg): array
    {
        $marker = (string) ($cfg['marker'] ?? 'TODO(measure)');
        $exclude = Data::strings(is_array($cfg['exclude'] ?? null) ? $cfg['exclude'] : []);
        $legend = Data::strings(is_array($cfg['legend_patterns'] ?? null) ? $cfg['legend_patterns'] : []);
        $fallbacks = is_array($cfg['fallbacks'] ?? null) ? $cfg['fallbacks'] : [];
        $open = [];
        $legendLines = [];
        foreach (Data::strings(is_array($cfg['dirs'] ?? null) ? $cfg['dirs'] : ['docs']) as $dir) {
            foreach (Data::files($root.'/'.$dir, '.md') as $abs) {
                $rel = substr($abs, strlen($root) + 1);
                if (in_array($rel, $exclude, true)) {
                    continue;
                }
                $heading = '';
                $fence = false;
                foreach (preg_split('/\R/u', (string) file_get_contents($abs)) ?: [] as $i => $line) {
                    if (preg_match('/^\s*(```|~~~)/', $line) === 1) {
                        $fence = ! $fence;

                        continue;
                    }
                    if (! $fence && preg_match('/^#{1,6}\s+(.+?)\s*#*\s*$/', $line, $h) === 1) {
                        $heading = $h[1];
                    }
                    if (! str_contains($line, $marker)) {
                        continue;
                    }
                    $isLegend = false;
                    foreach ($legend as $pattern) {
                        if (preg_match($pattern, $line) === 1) {
                            $isLegend = true;
                            break;
                        }
                    }
                    if ($isLegend) {
                        $legendLines[] = $rel.':'.($i + 1);

                        continue;
                    }
                    $commands = self::commands($line);
                    if ($commands === []) {
                        foreach ($fallbacks as $fb) {
                            if (! is_array($fb) || ($fb['file'] ?? null) !== $rel) {
                                continue;
                            }
                            $headingOk = ($fb['heading'] ?? '') === '' || stripos($heading, (string) $fb['heading']) !== false;
                            $lineOk = ! isset($fb['match']) || preg_match((string) $fb['match'], $line) === 1;
                            if ($headingOk && $lineOk) {
                                $commands = Data::strings(is_array($fb['commands'] ?? null) ? $fb['commands'] : []);
                                break;
                            }
                        }
                    }
                    $open[] = ['file' => $rel, 'heading' => $heading, 'excerpt' => self::excerpt($line), 'commands' => $commands];
                }
            }
        }

        return ['open' => $open, 'legend' => $legendLines];
    }

    /**
     * @return list<string>
     */
    private static function commands(string $line): array
    {
        $out = [];
        if (preg_match_all('/`([^`]+)`/', $line, $m) > 0) {
            foreach ($m[1] as $span) {
                if (preg_match('/(^|[\s;&|(])make\s+[a-z]/', $span) === 1) {
                    $out[] = trim($span);
                }
            }
        }

        return array_values(array_unique($out));
    }

    private static function excerpt(string $line): string
    {
        $text = trim(str_replace(['`', '**'], '', $line));
        $text = trim(preg_replace('/^[|\-*\s]+|[|\s]+$/u', '', $text) ?? $text);
        $text = preg_replace('/\s*\|\s*/u', ' · ', $text) ?? $text;
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
        if (mb_strlen($text) > 190) {
            $cut = mb_substr($text, 0, 190);
            $space = mb_strrpos($cut, ' ');
            $text = ($space !== false && $space > 120 ? mb_substr($cut, 0, $space) : $cut).' …';
        }

        return $text;
    }
}

final class Report
{
    private Selection $sel;

    private Configured $configured;

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(private string $root, private array $config, private Dataset $data)
    {
        $this->sel = Selection::make($data, (int) ($config['min_runs'] ?? 3));
        $this->configured = Configured::load($root);
        $this->checkLinks();
    }

    public function results(): string
    {
        $o = [
            '_Generated by `make bench-report` (`scripts/bench-report.php`) from the result files in `docs/benchmarks/`. Do not edit this section by hand: change a result file or `scripts/bench-report.config.json` and regenerate. The CI job `docs` fails when it is out of date._',
            '',
            '### Which runs are in these tables',
            '',
            sprintf('Only **official series**: at least %d runs of one scenario and variant on a single commit, every run with `run.git_dirty=false`, `run.env.observability_stack=down` and `invariants.verdict.passed=true` (rules: [`docs/benchmarks/README.md`](docs/benchmarks/README.md), field names: [`loadtests/results/SCHEMA.md`](loadtests/results/SCHEMA.md)). A value is the median of the runs with the range (min–max) in brackets; `a / b / c` lists every run in run order; `n/a` is `null` in the result file (not measured). Absolute numbers belong to one laptop ([Test environment](#test-environment)); only comparisons inside one table, between variants run back to back, are meaningful.', (int) ($this->config['min_runs'] ?? 3)),
            '',
            '### Official series',
            '',
        ];
        $rows = [];
        foreach ($this->orderedOfficial() as $s) {
            $summary = $this->sel->summaryFile[$s->key()] ?? null;
            $rows[] = [
                Md::code($s->scenario), Md::code($s->variant), (string) count($s->runs), Md::code($s->shortSha()), $s->dates(),
                Fmt::stats($s->stats('metrics.p50'), 'ms'), Fmt::stats($s->stats('metrics.p95'), 'ms'),
                Fmt::stats($s->stats('metrics.p99'), 'ms'), Fmt::stats($s->stats('metrics.rps'), 'rps'),
                Fmt::stats($s->stats('metrics.error_rate'), 'pct'),
                $summary === null ? 'none' : $this->link($summary, '', basename($summary, '.json')),
            ];
        }
        array_push($o, ...($rows === [] ? ['No official series yet.'] : Md::table(['Scenario', 'Variant', 'Runs', 'Commit', 'Date', 'p50 (ms)', 'p95 (ms)', 'p99 (ms)', 'rps', 'Error rate', 'Summary file'], $rows)));
        $o[] = '';
        $o[] = 'p50 to p99 are the HTTP request durations of the main phase (`metrics.http.scope`); scenarios without an HTTP main phase (WebSocket ceiling and reconnect) have `n/a` there and are read from the tables below.';
        $o[] = '';

        $o[] = '### Before and after';
        $o[] = '';
        foreach ($this->cfgList('pairs') as $pair) {
            array_push($o, ...$this->block($pair, true));
        }

        $o[] = '### Other official series';
        $o[] = '';
        foreach ($this->cfgList('evidence') as $evidence) {
            array_push($o, ...$this->block($evidence, false));
        }

        $o[] = '### Topics without a benchmark pair';
        $o[] = '';
        foreach ($this->cfgList('topics_without_pair') as $topic) {
            array_push($o, ...$this->topic($topic));
        }

        array_push($o, ...$this->resourceOnly());
        array_push($o, ...$this->experiments());
        array_push($o, ...$this->excluded());

        return $this->finish($o);
    }

    public function environment(): string
    {
        $env = is_array($this->config['environment'] ?? null) ? $this->config['environment'] : [];
        $runs = $this->officialRuns();
        $o = [
            '_Generated by `make bench-report`. `user-stated` = given by the author, not read from any file; `recorded` = read from the `host`/`run` block of the official result files (`loadtests/scripts/host-info.sh`); `configured` = the value in the repository, which a local `.env.docker` can override._',
            '',
            '### Machine',
            '',
        ];
        $rows = [];
        foreach (is_array($env['user_stated'] ?? null) ? $env['user_stated'] : [] as $item) {
            if (is_array($item)) {
                $rows[] = [(string) ($item['item'] ?? ''), (string) ($item['value'] ?? ''), '`user-stated`'];
            }
        }
        foreach (is_array($env['recorded'] ?? null) ? $env['recorded'] : [] as $item) {
            if (! is_array($item)) {
                continue;
            }
            $path = (string) ($item['path'] ?? '');
            $rows[] = [(string) ($item['item'] ?? ''), $this->distinct($runs, $path, (string) ($item['fmt'] ?? 'raw')), 'recorded: '.Md::code($path).' ('.count($runs).' official runs)'];
        }
        array_push($o, ...Md::table(['Item', 'Value', 'Source'], $rows));
        foreach (Data::strings(is_array($env['notes'] ?? null) ? $env['notes'] : []) as $note) {
            $o[] = '';
            $o[] = $note;
        }
        $o[] = '';
        $o[] = '### Container budgets';
        $o[] = '';
        $rows = [];
        foreach (is_array($env['limits'] ?? null) ? $env['limits'] : [] as $limit) {
            if (is_array($limit)) {
                $rows[] = $this->limitRow($limit, $runs);
            }
        }
        array_push($o, ...Md::table(['Service', 'Configured CPU / memory', 'Source', 'In force during the official runs (`host.compose_limits`)', 'Same?'], $rows));
        $o[] = '';
        $o[] = '"no" means the official runs used a local `.env.docker` value instead of the repository default; the result files are the authority for what ran. `not recorded` = the service had no container when `host-info.sh` ran (k6 runs as a one-off container).';
        $o[] = '';
        $o[] = '### Other settings';
        $o[] = '';
        $rows = [];
        foreach (is_array($env['settings'] ?? null) ? $env['settings'] : [] as $setting) {
            if (! is_array($setting)) {
                continue;
            }
            $conf = $this->configured->resolve((string) ($setting['var'] ?? ''));
            $recordedPath = (string) ($setting['recorded'] ?? '');
            $rows[] = [
                (string) ($setting['item'] ?? ''), Md::code((string) ($setting['var'] ?? '')), $conf['value'] ?? 'not set', $conf['source'],
                $recordedPath === '' ? 'not recorded in the result files' : $this->distinct($runs, $recordedPath, 'raw').' (recorded: '.Md::code($recordedPath).')',
            ];
        }
        array_push($o, ...Md::table(['Setting', 'Variable', 'Configured', 'Source', 'During the official runs'], $rows));

        return $this->finish($o);
    }

    public function debt(): string
    {
        $cfg = is_array($this->config['debt'] ?? null) ? $this->config['debt'] : [];
        $scan = Debt::scan($this->root, $cfg);
        $byFile = [];
        foreach ($scan['open'] as $item) {
            $byFile[$item['file']] = ($byFile[$item['file']] ?? 0) + 1;
        }
        $o = [
            '_Generated by `make bench-report` from every line of `docs/` that still says `TODO(measure)`. A line leaves this list only when the document is updated from a result file copied to `docs/benchmarks/`; never type a number from memory._',
            '',
            sprintf('**%d open `TODO(measure)` lines in %d files.** %d more lines only define the marker or state a status and are not counted (patterns in `scripts/bench-report.config.json`).', count($scan['open']), count($byFile), count($scan['legend'])),
            '',
        ];
        $rows = [];
        foreach ($byFile as $file => $count) {
            $rows[] = [$this->link($file, ''), (string) $count];
        }
        array_push($o, ...Md::table(['Document', 'Open lines'], $rows));
        $o[] = '';
        $o[] = '<details><summary>Every open line with the command that produces the missing value</summary>';
        $o[] = '';
        $rows = [];
        foreach ($scan['open'] as $item) {
            $rows[] = [
                $this->link($item['file'], '', basename($item['file'])), $item['heading'], $item['excerpt'],
                $item['commands'] === [] ? 'no command on this line: see the document' : implode(' → ', array_map(Md::code(...), $item['commands'])),
            ];
        }
        array_push($o, ...Md::table(['File', 'Section', 'Open item (excerpt)', 'Command'], $rows));
        $o[] = '';
        $o[] = '</details>';

        return $this->finish($o);
    }

    public function limitations(): string
    {
        $runs = $this->officialRuns();
        $n = count($runs);
        $from = 'docs';
        $rows = [];

        $thresholdsFile = $this->root.'/loadtests/config/thresholds.json';
        if (is_file($thresholdsFile)) {
            $t = Data::json($thresholdsFile);
            $rule = 'not stated';
            foreach (Data::strings(is_array($t['_readme'] ?? null) ? $t['_readme'] : []) as $line) {
                if (str_starts_with($line, 'Baseline budgets:')) {
                    $rule = '"'.$line.'"';
                }
            }
            $statuses = [];
            foreach (is_array($t['scenarios'] ?? null) ? $t['scenarios'] : [] as $name => $scenario) {
                if (is_array($scenario)) {
                    $commit = (string) Data::get($scenario, 'baseline.commit');
                    $statuses[] = Md::code((string) $name).' '.(string) ($scenario['status'] ?? '?').($commit !== '' ? ' ('.(string) Data::get($scenario, 'baseline.date').', `'.substr($commit, 0, 7).'`)' : '');
                }
            }
            $rows[] = ['Verdict thresholds are baseline-derived, not SLOs', $rule.' Status per scenario: '.implode('; ', $statuses).'.', $this->link('loadtests/config/thresholds.json', $from)];
        }

        $rows[] = ['`SENTRY_LARAVEL_DSN` during the official series', $this->countValues($runs, 'run.env.SENTRY_DSN_SET').' (`run.env.SENTRY_DSN_SET`)', 'official result files'];
        $rows[] = ['Observability stack during the official series', $this->countValues($runs, 'run.env.observability_stack').' (`run.env.observability_stack`)', 'official result files'];

        $failure = $this->configured->resolve('PAYMENT_FAKE_FAILURE_RATE');
        $timeout = $this->configured->resolve('PAYMENT_FAKE_TIMEOUT_RATE');
        $failed = [];
        foreach ($this->orderedOfficial() as $s) {
            if (array_filter($s->values('invariants.queues.failed_jobs'), static fn (mixed $v): bool => $v !== null) !== []) {
                $failed[] = Md::code($s->key()).' '.Fmt::perRun($s->values('invariants.queues.failed_jobs'), 'int');
            }
        }
        $rows[] = ['Fake payment gateway declines and times out by design', sprintf('`PAYMENT_FAKE_FAILURE_RATE=%s`, `PAYMENT_FAKE_TIMEOUT_RATE=%s` (%s). Failed jobs after the runs (`invariants.queues.failed_jobs`): %s.', $failure['value'] ?? 'not set', $timeout['value'] ?? 'not set', strip_tags($failure['source']), $failed === [] ? 'none recorded' : implode('; ', $failed)), $this->link('docs/payments.md', $from)];

        $soak = [];
        foreach ($this->orderedOfficial() as $s) {
            if ($s->scenario === 'soak') {
                $soak[] = Md::code($s->key()).' '.Fmt::perRun($s->values('run.duration_seconds'), 's').' s (≈ '.Fmt::value($s->stats('run.duration_seconds')?->median, 'min').' min each)';
            }
        }
        foreach ($this->data->experimentRuns as $name => $expRuns) {
            foreach ($expRuns as $run) {
                if ($run->scenario() === 'soak') {
                    $soak[] = 'experiment `'.$name.'`: '.Fmt::value($run->get('run.duration_seconds'), 's').' s (≈ '.Fmt::value($run->get('run.duration_seconds'), 'min').' min, one run, `SENTRY_DSN_SET='.Fmt::value($run->get('run.env.SENTRY_DSN_SET'), 'raw').'`)';
                }
            }
        }
        $rows[] = ['Soak length (`run.duration_seconds`)', $soak === [] ? 'no soak run' : implode('; ', $soak), 'result files'];

        $up = array_map(fn (Run $r): string => $this->link($r->file, $from, basename($r->file)), $this->sel->resourceOnly);
        $rows[] = ['Runs with the observability stack up in `docs/benchmarks/`', count($up).($up === [] ? '' : ': '.implode(', ', $up)).'. Resource cost only; their latency is never quoted.', $this->link('docs/benchmarks/README.md', $from)];

        $exp = [];
        foreach ($this->data->experimentRuns as $name => $expRuns) {
            $exp[] = $this->link('docs/benchmarks/experiments/'.$name.'/README.md', $from, $name).' ('.count($expRuns).' run(s))';
        }
        $rows[] = ['Experiments (not baselines)', $exp === [] ? 'none' : implode(', ', $exp), '`docs/benchmarks/experiments/`'];

        $ceiling = [];
        foreach ($this->orderedOfficial() as $s) {
            if ($s->stats('metrics.derived.ceiling_approx_connections') !== null) {
                $ceiling[] = Md::code($s->key()).': first failed handshake at '.Fmt::stats($s->stats('metrics.derived.ceiling_approx_connections'), 'int').' sockets, `ceiling_is_approximate` '.Fmt::perRun($s->values('metrics.derived.ceiling_is_approximate'), 'raw');
            }
        }
        $rows[] = ['WebSocket connection ceiling (approximate by construction)', $ceiling === [] ? 'not measured' : implode('; ', $ceiling), '`metrics.derived.ceiling_approx_connections`'];
        $rows[] = ['Host of the official series', 'WSL2 '.$this->countValues($runs, 'host.wsl2').'; kernel '.$this->distinct($runs, 'host.kernel', 'raw').'; power '.$this->distinct($runs, 'host.power_source', 'raw'), '`host` block'];

        $o = [
            sprintf('_Generated by `make bench-report` from the %d runs of the official series and the files named in the last column; the prose around it is hand-written._', $n),
            '',
            ...Md::table(['Caveat', 'Value read from the repository', 'Source'], $rows),
        ];

        return $this->finish($o);
    }

    /**
     * @param  array<string, mixed>  $spec
     * @return list<string>
     */
    private function block(array $spec, bool $isPair): array
    {
        $scenario = (string) ($spec['scenario'] ?? '');
        $variants = Data::strings(is_array($spec['variants'] ?? null) ? $spec['variants'] : [(string) ($spec['variant'] ?? '')]);
        $series = [];
        foreach ($variants as $v) {
            $series[$v] = $this->sel->official[$scenario.'/'.$v] ?? null;
        }
        $present = array_values(array_filter($series));
        $o = ['#### '.(string) ($spec['title'] ?? $scenario), ''];
        if (isset($spec['text'])) {
            $o[] = (string) $spec['text'];
            $o[] = '';
        }
        $meta = 'Scenario '.Md::code($scenario).', command '.Md::code((string) ($spec['command'] ?? ''));
        if ($present === []) {
            return [...$o, $meta.'.', '', 'No official series for these variants yet: `TODO(measure)` '.Md::code((string) ($spec['command'] ?? '')).'.', ''];
        }
        $shas = array_values(array_unique(array_map(static fn (Series $s): string => $s->shortSha(), $present)));
        $dates = array_values(array_unique(array_map(static fn (Series $s): string => $s->dates(), $present)));
        $meta .= ', commit '.implode(', ', array_map(Md::code(...), $shas)).', '.implode(', ', $dates).', '.implode(' / ', array_map(static fn (Series $s): string => (string) count($s->runs), $present)).' runs.';
        $o[] = $meta;
        $params = $this->params($present, Data::strings(is_array($spec['params'] ?? null) ? $spec['params'] : []));
        if ($params !== '') {
            $o[] = 'Load (`run.params`): '.$params.'.';
        }
        if ($isPair && count($shas) > 1) {
            $o[] = '';
            $o[] = '**Warning:** the variants come from different commits, so this is not a back-to-back comparison.';
        }
        $o[] = '';
        $compare = Data::strings(is_array($spec['compare'] ?? null) ? $spec['compare'] : []);
        $header = ['Measurement (source)', ...array_map(Md::code(...), $variants)];
        if (count($compare) === 2) {
            $header[] = Md::code($compare[0]).' vs '.Md::code($compare[1]);
        }
        $rows = [];
        foreach (is_array($spec['rows'] ?? null) ? $spec['rows'] : [] as $row) {
            if (! is_array($row)) {
                continue;
            }
            $path = (string) ($row['path'] ?? '');
            $fmt = (string) ($row['fmt'] ?? 'raw');
            $perRun = ($row['agg'] ?? 'stats') === 'per_run';
            $cells = [(string) ($row['label'] ?? $path).' ('.Md::code($path).')'];
            foreach ($variants as $v) {
                $s = $series[$v];
                $cells[] = $s === null ? 'no official series' : ($perRun ? Fmt::perRun($s->values($path), $fmt) : Fmt::stats($s->stats($path), $fmt));
            }
            if (count($compare) === 2) {
                $a = ($series[$compare[0]] ?? null)?->stats($path);
                $b = ($series[$compare[1]] ?? null)?->stats($path);
                $cells[] = $perRun || $a === null || $b === null || $a->n < 2 || $b->n < 2 ? '' : ($a->overlaps($b) ? 'ranges overlap: no difference claimed' : 'ranges do not overlap');
            }
            $rows[] = $cells;
        }
        array_push($o, ...Md::table($header, $rows));
        foreach (is_array($spec['ratios'] ?? null) ? $spec['ratios'] : [] as $ratio) {
            if (! is_array($ratio)) {
                continue;
            }
            $num = ($series[(string) ($ratio['numerator'] ?? '')] ?? null)?->stats((string) ($ratio['path'] ?? ''));
            $den = ($series[(string) ($ratio['denominator'] ?? '')] ?? null)?->stats((string) ($ratio['path'] ?? ''));
            $value = $num === null || $den === null || $den->median == 0.0 ? 'n/a' : Fmt::number($num->median / $den->median, $num->median / $den->median >= 10 ? 0 : 2).'×';
            $o[] = '';
            $o[] = (string) ($ratio['label'] ?? 'Ratio').': **'.$value.'** (ratio of the medians of '.Md::code((string) ($ratio['path'] ?? '')).').';
        }
        foreach (Data::strings(is_array($spec['notes'] ?? null) ? $spec['notes'] : []) as $note) {
            $o[] = '';
            $o[] = $note;
        }
        array_push($o, ...$this->todo($spec));
        $o[] = '';

        return $o;
    }

    /**
     * @param  array<string, mixed>  $topic
     * @return list<string>
     */
    private function topic(array $topic): array
    {
        $o = ['#### '.(string) ($topic['title'] ?? ''), ''];
        if (isset($topic['why'])) {
            $o[] = (string) $topic['why'];
            $o[] = '';
        }
        foreach (['adrs' => 'Decision', 'docs' => 'Docs', 'tests' => 'Tests'] as $key => $label) {
            $paths = Data::strings(is_array($topic[$key] ?? null) ? $topic[$key] : []);
            if ($paths !== []) {
                $o[] = '- '.$label.': '.implode(', ', array_map(fn (string $p): string => $this->link($p, '', basename($p)), $paths));
            }
        }
        $commands = Data::strings(is_array($topic['test_commands'] ?? null) ? $topic['test_commands'] : []);
        if ($commands !== []) {
            $o[] = '- Run: '.implode(', ', array_map(Md::code(...), $commands));
        }
        $o[] = '';
        if (is_array($topic['evidence'] ?? null)) {
            array_push($o, ...$this->block($topic['evidence'], false));
        } else {
            array_push($o, ...$this->todo($topic));
            if (($topic['todo'] ?? []) !== []) {
                $o[] = '';
            }
        }

        return $o;
    }

    /**
     * @param  array<string, mixed>  $spec
     * @return list<string>
     */
    private function todo(array $spec): array
    {
        $o = [];
        foreach (is_array($spec['todo'] ?? null) ? $spec['todo'] : [] as $todo) {
            if (is_array($todo)) {
                $o[] = '';
                $o[] = '`TODO(measure)` '.(string) ($todo['what'] ?? '').': '.implode(' → ', array_map(Md::code(...), Data::strings(is_array($todo['commands'] ?? null) ? $todo['commands'] : []))).(isset($todo['note']) ? '. '.(string) $todo['note'] : '');
            }
        }

        return $o;
    }

    /**
     * @return list<string>
     */
    private function resourceOnly(): array
    {
        $o = ['### Resource cost only: observability stack up (not a baseline)', ''];
        if ($this->sel->resourceOnly === []) {
            return [...$o, 'No run with `run.env.observability_stack=up` is kept in `docs/benchmarks/`.', ''];
        }
        $services = Data::strings(is_array($this->config['observability_services'] ?? null) ? $this->config['observability_services'] : []);
        foreach ($this->sel->resourceOnly as $run) {
            $o[] = sprintf('%s (commit %s, %s s, %s) ran with the observability stack **up**. It is kept for the resource cost of the stack only: Prometheus, Loki, Alloy and cAdvisor share the CPU with the app, so **its latency is deliberately not shown** and must never be quoted. One run, no spread.', $this->link($run->file, '', basename($run->file)), Md::code($run->shortSha()), Fmt::value($run->get('run.duration_seconds'), 's'), Md::code($run->scenario().'/'.$run->variant()));
            $o[] = '';
            $containers = $run->get('invariants.resources.containers');
            $rows = [];
            $cpuSum = 0.0;
            $memSum = 0.0;
            foreach (is_array($containers) ? $containers : [] as $name => $series) {
                $service = preg_match('/^[a-z0-9]+-(.+)-\d+$/', (string) $name, $m) === 1 ? $m[1] : (string) $name;
                if (! in_array($service, $services, true)) {
                    continue;
                }
                $cpu = Data::get($series, 'cpu_pct.peak');
                $mem = Data::get($series, 'mem_bytes.peak');
                $cpuSum += is_int($cpu) || is_float($cpu) ? (float) $cpu : 0.0;
                $memSum += is_int($mem) || is_float($mem) ? (float) $mem : 0.0;
                $rows[] = [Md::code((string) $name), Fmt::value($cpu, 'cpu'), Fmt::value($mem, 'mib')];
            }
            if ($rows === []) {
                $o[] = 'The run has no per-container samples of the observability services.';
            } else {
                $rows[] = ['Sum of the peaks (an upper bound: the peaks are not simultaneous)', Fmt::number($cpuSum, 1), Fmt::number($memSum / 1048576, 1)];
                array_push($o, ...Md::table(['Container (observability profile)', 'CPU peak (% of one core)', 'Memory peak (MiB)'], $rows));
            }
            $o[] = '';
        }

        return $o;
    }

    /**
     * @return list<string>
     */
    private function experiments(): array
    {
        $o = ['### Experiments (not a baseline)', ''];
        if ($this->data->experimentRuns === []) {
            return [...$o, 'None.', ''];
        }
        $o[] = 'Kept in `docs/benchmarks/experiments/` on purpose and **never a baseline**: different loads, one-off runs or verdicts that fail by design. They are shown so nothing is hidden, not to be compared with the tables above. The reading of each experiment is in its README.';
        $o[] = '';
        foreach ($this->data->experimentRuns as $name => $runs) {
            $readme = 'docs/benchmarks/experiments/'.$name.'/README.md';
            $title = $name;
            if (is_file($this->root.'/'.$readme)) {
                foreach (file($this->root.'/'.$readme, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
                    if (str_starts_with($line, '# ')) {
                        $title = trim(substr($line, 2));
                        break;
                    }
                }
            }
            $o[] = '#### '.Md::code($name).': '.$title;
            $o[] = '';
            if (is_file($this->root.'/'.$readme)) {
                $o[] = 'Setup and reading: '.$this->link($readme, '').'.';
                $o[] = '';
            }
            $rows = [];
            foreach ($runs as $run) {
                $rows[] = [
                    Md::code($run->id()), Md::code($run->scenario().'/'.$run->variant()), Md::code($run->shortSha()),
                    Fmt::value($run->get('run.git_dirty'), 'raw'), $run->obs(), Fmt::value($run->verdictPassed(), 'raw'),
                    Fmt::value($run->get('run.env.SENTRY_DSN_SET'), 'raw'), Fmt::value($run->get('run.duration_seconds'), 's'),
                    Fmt::value($run->get('metrics.p50'), 'ms'), Fmt::value($run->get('metrics.p95'), 'ms'), Fmt::value($run->get('metrics.rps'), 'rps'),
                ];
            }
            array_push($o, ...Md::table(['Run', 'Scenario / variant', 'Commit', 'git_dirty', 'Obs stack', 'verdict.passed', 'SENTRY_DSN_SET', 'Duration (s)', 'p50 (ms)', 'p95 (ms)', 'rps'], $rows));
            $o[] = '';
        }

        return $o;
    }

    /**
     * @return list<string>
     */
    private function excluded(): array
    {
        $o = ['### Excluded from the tables', ''];
        if ($this->sel->excluded === [] && $this->sel->superseded === []) {
            return [...$o, 'None: every result file in `docs/benchmarks/` (outside `experiments/`) belongs to an official series or to the resource-cost run above.', ''];
        }
        $rows = [];
        foreach ($this->sel->excluded as $item) {
            $rows[] = [Md::code($item['series']->key()), Md::code($item['series']->shortSha()), implode(', ', array_map(Md::code(...), $item['series']->runIds())), implode('; ', $item['reasons'])];
        }
        foreach ($this->sel->superseded as $series) {
            $rows[] = [Md::code($series->key()), Md::code($series->shortSha()), implode(', ', array_map(Md::code(...), $series->runIds())), 'superseded by a newer official series of the same variant'];
        }

        return [...$o, ...Md::table(['Series', 'Commit', 'Runs', 'Why it is not in the tables'], $rows), ''];
    }

    /**
     * @param  array<string, mixed>  $limit
     * @param  list<Run>  $runs
     * @return list<string>
     */
    private function limitRow(array $limit, array $runs): array
    {
        $service = (string) ($limit['service'] ?? '');
        $cpus = $this->configured->resolve((string) ($limit['cpus'] ?? ''));
        $mem = $this->configured->resolve((string) ($limit['mem'] ?? ''));
        $configured = ($cpus['value'] ?? '?').' CPU / '.($mem['value'] ?? '?');
        $sources = array_values(array_unique([$cpus['source'], $mem['source']]));
        $seen = [];
        foreach ($runs as $run) {
            $c = $run->get('host.compose_limits.'.$service.'.cpus');
            $m = $run->get('host.compose_limits.'.$service.'.mem_limit');
            if ($c === null && $m === null) {
                continue;
            }
            $bytes = is_numeric($m) ? (int) $m : null;
            $label = Fmt::value($c, 'raw').' CPU / '.($bytes === null ? Fmt::value($m, 'raw') : Fmt::bytes($bytes));
            $seen[$label] = ['count' => ($seen[$label]['count'] ?? 0) + 1, 'cpus' => $c, 'bytes' => $bytes];
        }
        if ($seen === []) {
            return [Md::code($service), $configured, implode(' + ', $sources), 'not recorded', ''];
        }
        ksort($seen);
        $same = 'yes';
        foreach ($seen as $info) {
            $confBytes = $mem['value'] === null ? null : Fmt::memToBytes($mem['value']);
            $cpuSame = $cpus['value'] !== null && is_numeric($info['cpus']) && abs((float) $cpus['value'] - (float) $info['cpus']) < 1e-9;
            if (! $cpuSame || $confBytes === null || $confBytes !== $info['bytes']) {
                $same = '**no**';
            }
        }
        $inForce = count($seen) === 1 ? (string) array_key_first($seen) : implode('; ', array_map(static fn (string $l, array $i): string => $l.' ('.$i['count'].' runs)', array_keys($seen), $seen));

        return [Md::code($service), $configured, implode(' + ', $sources), $inForce, $same];
    }

    /**
     * @param  list<Series>  $series
     * @param  list<string>  $keys
     */
    private function params(array $series, array $keys): string
    {
        $out = [];
        foreach ($keys as $key) {
            $values = [];
            foreach ($series as $s) {
                foreach ($s->values('run.params.'.$key) as $v) {
                    $values[Fmt::value($v, 'raw')] = true;
                }
            }
            $list = array_keys($values);
            $out[] = count($list) === 1 ? Md::code($key.'='.$list[0]) : Md::code($key).' differs between runs ('.implode(', ', $list).')';
        }

        return implode(', ', $out);
    }

    /**
     * @param  list<Run>  $runs
     */
    private function distinct(array $runs, string $path, string $fmt): string
    {
        $counts = [];
        foreach ($runs as $run) {
            $label = Fmt::value($run->get($path), $fmt);
            $counts[$label] = ($counts[$label] ?? 0) + 1;
        }
        if ($counts === []) {
            return 'n/a';
        }
        ksort($counts);
        if (count($counts) === 1) {
            return (string) array_key_first($counts);
        }

        return implode('; ', array_map(static fn (string $v, int $c): string => "{$v} ({$c} runs)", array_keys($counts), $counts));
    }

    /**
     * @param  list<Run>  $runs
     */
    private function countValues(array $runs, string $path): string
    {
        $counts = [];
        foreach ($runs as $run) {
            $label = Fmt::value($run->get($path), 'raw');
            $counts[$label] = ($counts[$label] ?? 0) + 1;
        }
        ksort($counts);

        return implode(', ', array_map(static fn (string $v, int $c): string => Md::code($v).' in '.$c.' of '.count($runs), array_keys($counts), $counts));
    }

    /**
     * @return list<Series>
     */
    private function orderedOfficial(): array
    {
        $order = array_flip(Data::strings(is_array($this->config['series_order'] ?? null) ? $this->config['series_order'] : []));
        $list = array_values($this->sel->official);
        usort($list, static fn (Series $a, Series $b): int => [$order[$a->scenario] ?? PHP_INT_MAX, $a->scenario, $a->variant] <=> [$order[$b->scenario] ?? PHP_INT_MAX, $b->scenario, $b->variant]);

        return $list;
    }

    /**
     * @return list<Run>
     */
    private function officialRuns(): array
    {
        $runs = [];
        foreach ($this->orderedOfficial() as $s) {
            array_push($runs, ...$s->runs);
        }

        return $runs;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function cfgList(string $key): array
    {
        return array_values(array_filter(is_array($this->config[$key] ?? null) ? $this->config[$key] : [], 'is_array'));
    }

    private function link(string $path, string $from, ?string $label = null): string
    {
        $label ??= $path;
        if ($from === '') {
            $rel = $path;
        } elseif (str_starts_with($path, $from.'/')) {
            $rel = substr($path, strlen($from) + 1);
        } else {
            $rel = str_repeat('../', substr_count($from, '/') + 1).$path;
        }

        return '['.Md::code($label).']('.$rel.')';
    }

    private function checkLinks(): void
    {
        $missing = [];
        foreach ($this->cfgList('topics_without_pair') as $topic) {
            foreach (['adrs', 'docs', 'tests'] as $key) {
                foreach (Data::strings(is_array($topic[$key] ?? null) ? $topic[$key] : []) as $path) {
                    if (! is_file($this->root.'/'.$path)) {
                        $missing[] = $path;
                    }
                }
            }
        }
        if ($missing !== []) {
            throw new InputError('scripts/bench-report.config.json links files that do not exist: '.implode(', ', $missing));
        }
    }

    /**
     * @param  list<string>  $lines
     */
    private function finish(array $lines): string
    {
        while ($lines !== [] && end($lines) === '') {
            array_pop($lines);
        }

        return implode("\n", $lines)."\n";
    }
}

final class Markers
{
    public static function replace(string $content, string $section, string $body, string $file): string
    {
        $begin = "<!-- bench-report:{$section}:begin -->";
        $end = "<!-- bench-report:{$section}:end -->";
        $b = strpos($content, $begin);
        $e = strpos($content, $end);
        if ($b === false || $e === false || $e < $b || substr_count($content, $begin) !== 1 || substr_count($content, $end) !== 1) {
            throw new InputError("{$file}: expected exactly one {$begin} ... {$end} pair (it delimits the generated section)");
        }

        return substr($content, 0, $b + strlen($begin))."\n".$body.substr($content, $e);
    }
}

final class Cli
{
    /**
     * @param  list<string>  $argv
     */
    public static function main(array $argv): int
    {
        $mode = 'write';
        $section = null;
        $root = dirname(__DIR__);
        $configFile = __DIR__.'/bench-report.config.json';
        foreach (array_slice($argv, 1) as $arg) {
            if ($arg === '--write' || $arg === '--check') {
                $mode = substr($arg, 2);
            } elseif (str_starts_with($arg, '--stdout=')) {
                $mode = 'stdout';
                $section = substr($arg, 9);
            } elseif (str_starts_with($arg, '--root=')) {
                $root = rtrim(substr($arg, 7), '/');
            } elseif (str_starts_with($arg, '--config=')) {
                $configFile = substr($arg, 9);
            } else {
                fwrite(STDERR, "bench-report: unknown argument {$arg}\nusage: php scripts/bench-report.php [--write|--check|--stdout=SECTION] [--root=DIR] [--config=FILE]\n");

                return 2;
            }
        }

        try {
            $config = Data::json($configFile);
            $data = Dataset::load($root, (string) ($config['benchmarks_dir'] ?? 'docs/benchmarks'));
            $report = new Report($root, $config, $data);
            $render = static fn (string $name): string => match ($name) {
                'results' => $report->results(),
                'environment' => $report->environment(),
                'debt' => $report->debt(),
                'limitations' => $report->limitations(),
                default => throw new InputError("unknown section {$name}"),
            };
            if ($mode === 'stdout') {
                fwrite(STDOUT, $render((string) $section));

                return 0;
            }
            $outputs = is_array($config['outputs'] ?? null) ? $config['outputs'] : ['README.md' => ['results', 'environment', 'debt'], 'docs/limitations.md' => ['limitations']];
            $stale = [];
            foreach ($outputs as $file => $sections) {
                $path = $root.'/'.$file;
                if (! is_file($path)) {
                    throw new InputError("{$file} not found (it must contain the bench-report markers)");
                }
                $old = (string) file_get_contents($path);
                $new = $old;
                foreach (Data::strings(is_array($sections) ? $sections : []) as $name) {
                    $new = Markers::replace($new, $name, $render($name), (string) $file);
                }
                if ($new === $old) {
                    continue;
                }
                $stale[] = (string) $file;
                if ($mode === 'write') {
                    file_put_contents($path, $new);
                }
            }
        } catch (InputError $e) {
            fwrite(STDERR, 'bench-report: '.$e->getMessage()."\n");

            return 2;
        }

        if ($mode === 'check' && $stale !== []) {
            fwrite(STDERR, 'bench-report: out of date: '.implode(', ', $stale)." (run make bench-report and commit the result)\n");

            return 1;
        }
        fwrite(STDOUT, 'bench-report: '.($stale === [] ? 'up to date' : ($mode === 'write' ? 'updated '.implode(', ', $stale) : 'up to date'))."\n");

        return 0;
    }
}

exit(Cli::main(array_values(array_map('strval', $argv))));
