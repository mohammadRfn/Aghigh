<?php

declare(strict_types=1);

/*
 | Task 12: scripts/bench-report.php and scripts/docs/check-make-targets.php against fixtures (plain PHP, no
 | application boot). The rules under test are the ones of docs/benchmarks/README.md: only official series reach the
 | tables, an obs-up run is resource cost only (its latency is never printed), experiments are never a baseline, a
 | hand-edited README fails --check, and an unknown schema_version is an input error.
 */

use Symfony\Component\Process\Process;

/** @var list<string> $benchReportTempDirs */
$benchReportTempDirs = [];

function benchReportTempDir(string $prefix): string
{
    global $benchReportTempDirs;
    $dir = sys_get_temp_dir().'/'.$prefix.'-'.bin2hex(random_bytes(6));
    mkdir($dir, 0777, true);
    $benchReportTempDirs[] = $dir;

    return $dir;
}

function benchReportRemove(string $dir): void
{
    if (! is_dir($dir)) {
        return;
    }
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($items as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($dir);
}

afterEach(function (): void {
    global $benchReportTempDirs;
    foreach ($benchReportTempDirs as $dir) {
        benchReportRemove($dir);
    }
    $benchReportTempDirs = [];
});

function benchReportFixtureRoot(): string
{
    $root = benchReportTempDir('bench-report');
    mkdir($root.'/docs/benchmarks/experiments/try-it', 0777, true);
    file_put_contents($root.'/README.md', "# Fixture\n\n<!-- bench-report:results:begin -->\n<!-- bench-report:results:end -->\n");
    file_put_contents($root.'/config.json', json_encode([
        'benchmarks_dir' => 'docs/benchmarks',
        'min_runs' => 3,
        'outputs' => ['README.md' => ['results']],
        'pairs' => [[
            'title' => 'Catalog pair',
            'scenario' => 'catalog',
            'variants' => ['naive', 'optimized-cold'],
            'command' => 'make k6-catalog',
            'compare' => ['naive', 'optimized-cold'],
            'rows' => [['label' => 'HTTP p95', 'path' => 'metrics.p95', 'agg' => 'stats', 'fmt' => 'ms']],
        ]],
    ], JSON_THROW_ON_ERROR));

    return $root;
}

/**
 * @param  array<string, mixed>  $overrides  dot path => value
 */
function benchReportRun(string $root, string $dir, string $scenario, string $variant, string $id, float $p95, array $overrides = []): void
{
    $data = [
        'schema_version' => 1,
        'scenario' => $scenario,
        'variant' => $variant,
        'run' => [
            'id' => $id, 'git_sha' => 'aaaaaaa11111', 'git_dirty' => false, 'duration_seconds' => 60.0, 'params' => [],
            'env' => ['observability_stack' => 'down', 'SENTRY_DSN_SET' => 'true'],
        ],
        'host' => null,
        'metrics' => ['p50' => $p95 / 2, 'p90' => $p95, 'p95' => $p95, 'p99' => $p95, 'rps' => 40.0, 'error_rate' => 0],
        'thresholds' => [],
        'checks' => [],
        'invariants' => ['verdict' => ['passed' => true, 'expected_violations' => false, 'failures' => [], 'k6_exit_code' => 0]],
        'notes' => [],
    ];
    foreach ($overrides as $path => $value) {
        $ref = &$data;
        foreach (explode('.', $path) as $key) {
            $ref = &$ref[$key];
        }
        $ref = $value;
        unset($ref);
    }
    file_put_contents("{$root}/{$dir}/{$scenario}-{$variant}-{$id}.json", json_encode($data, JSON_THROW_ON_ERROR));
}

function benchReport(string $root, string ...$args): Process
{
    $process = new Process([PHP_BINARY, dirname(__DIR__, 2).'/scripts/bench-report.php', '--root='.$root, '--config='.$root.'/config.json', ...$args]);
    $process->run();

    return $process;
}

it('puts only official series in the tables and says why the rest is excluded', function (): void {
    $root = benchReportFixtureRoot();
    $dir = 'docs/benchmarks';
    foreach ([1, 2, 3] as $i) {
        benchReportRun($root, $dir, 'catalog', 'naive', "20260101T00000{$i}Z", 6999.0 + $i);
        benchReportRun($root, $dir, 'catalog', 'optimized-cold', "20260101T00001{$i}Z", 10.0 + $i);
        benchReportRun($root, $dir, 'spike', 'default', "20260102T00000{$i}Z", 30.0, ['run.git_dirty' => $i === 2]);
        benchReportRun($root, $dir, 'soak', 'default', "20260103T00000{$i}Z", 32.0, ['invariants.verdict.passed' => $i !== 3]);
    }
    benchReportRun($root, $dir, 'metrics-overhead', 'obs-up', '20260104T000001Z', 99999.0, ['run.env.observability_stack' => 'up']);
    benchReportRun($root, $dir.'/experiments/try-it', 'catalog', 'naive', '20260105T000001Z', 55555.0);

    $process = benchReport($root, '--stdout=results');
    $out = $process->getOutput();

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and($out)->toContain('| `catalog` | `naive` | 3 | `aaaaaaa` |')
        ->and($out)->toContain('7001 (7000–7002)')
        ->and($out)->toContain('ranges do not overlap')
        ->and($out)->toContain('run.git_dirty is not false in 20260102T000002Z')
        ->and($out)->toContain('invariants.verdict.passed is not true in 20260103T000003Z')
        ->and($out)->toContain('metrics-overhead-obs-up-20260104T000001Z.json')
        ->and($out)->not->toContain('99999')
        ->and($out)->toContain('`try-it`')
        ->and(strpos($out, '55555'))->toBeGreaterThan(strpos($out, '### Experiments (not a baseline)'));
});

it('fails --check while the README is stale and passes after --write', function (): void {
    $root = benchReportFixtureRoot();
    foreach ([1, 2, 3] as $i) {
        benchReportRun($root, 'docs/benchmarks', 'catalog', 'naive', "20260101T00000{$i}Z", 10.0 * $i);
    }

    expect(benchReport($root, '--check')->getExitCode())->toBe(1)
        ->and(benchReport($root, '--write')->getExitCode())->toBe(0)
        ->and(benchReport($root, '--check')->getExitCode())->toBe(0);

    $readme = (string) file_get_contents($root.'/README.md');
    expect($readme)->toContain('20 (10–30)');
    file_put_contents($root.'/README.md', str_replace('20 (10–30)', '15 (10–30)', $readme));

    expect(benchReport($root, '--check')->getExitCode())->toBe(1);
});

it('refuses a schema_version it does not know', function (): void {
    $root = benchReportFixtureRoot();
    benchReportRun($root, 'docs/benchmarks', 'catalog', 'naive', '20260101T000001Z', 10.0, ['schema_version' => 2]);

    $process = benchReport($root, '--check');

    expect($process->getExitCode())->toBe(2)
        ->and($process->getErrorOutput())->toContain('schema_version 2 is not supported');
});

it('keeps the committed README and docs/limitations.md in sync with docs/benchmarks', function (): void {
    $process = new Process([PHP_BINARY, dirname(__DIR__, 2).'/scripts/bench-report.php', '--check']);
    $process->run();

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput().' Run make bench-report.');
});

it('reports make targets that the Makefile does not define and ignores prose and placeholders', function (): void {
    $root = benchReportTempDir('make-targets');
    mkdir($root.'/docs');
    file_put_contents($root.'/Makefile', ".RECIPEPREFIX := >\nup: ## start\n> true\nk6-repeat:\n> true\nk6-catalog:\n> true\n");
    file_put_contents($root.'/README.md', "Run `make up`, then `make k6-repeat TARGET=k6-catalog RUNS=3`. Prose is ignored: make nothing.\n```bash\nREVERB_SCALE=2 make up missing-one # make ignored-comment\n```\n");
    file_put_contents($root.'/docs/a.md', "`make k6-<scenario>` is a placeholder, `make k6-repeat TARGET=k6-nope` is not.\n");

    $process = new Process([PHP_BINARY, dirname(__DIR__, 2).'/scripts/docs/check-make-targets.php', '--root='.$root]);
    $process->run();
    $errors = $process->getErrorOutput();

    expect($process->getExitCode())->toBe(1)
        ->and($errors)->toContain('README.md:3: make missing-one')
        ->and($errors)->toContain('docs/a.md:1: make k6-nope')
        ->and($errors)->not->toContain('nothing')
        ->and($errors)->not->toContain('ignored-comment')
        ->and($errors)->not->toContain('k6-<scenario>');
});

it('accepts every make target mentioned in the repository documents', function (): void {
    $process = new Process([PHP_BINARY, dirname(__DIR__, 2).'/scripts/docs/check-make-targets.php']);
    $process->run();

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput());
});
