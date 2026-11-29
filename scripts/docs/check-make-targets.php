<?php

declare(strict_types=1);

/*
 | Task 12: every `make <target>` mentioned in the README and the docs must exist in the Makefile.
 |
 | Scans inline code spans and fenced code blocks (prose such as "make sure" is never read) of README.md, AGENTS.md,
 | CLAUDE.md, loadtests/README.md and docs/ (all .md files, recursively). A `make` at a command position (start of
 | the span or line, or after && || ; | ( or VAR=value prefixes such as REVERB_SCALE=2) contributes its goals: the
 | words that are not VAR=value assignments, not options and not placeholders (<scenario>, $(X), {a,b}, ...).
 | TARGET=<goal> (make k6-repeat TARGET=k6-catalog) is checked as a goal too. Fenced blocks in a non-shell language
 | (make, json, yaml, php, sql, mermaid, ...) are skipped.
 |
 | Usage: php scripts/docs/check-make-targets.php [--root=DIR] [file ...]    (make docs-make-targets, CI job docs)
 | Exit codes: 0 every goal exists, 1 at least one goal is missing, 2 input error.
 */

const SKIP_FENCE_LANGUAGES = ['make', 'makefile', 'mk', 'json', 'jsonc', 'yaml', 'yml', 'sql', 'php', 'js', 'javascript',
    'ts', 'typescript', 'mermaid', 'lua', 'ini', 'toml', 'dockerfile', 'xml', 'html', 'css', 'promql', 'diff'];

/**
 * @return array<string, true>
 */
function makefileTargets(string $makefile): array
{
    $targets = [];
    foreach (file($makefile, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        if (preg_match('/^([A-Za-z0-9_.%\/-][^:=#\t>]*?)\s*::?(?!=)/', $line, $m) !== 1) {
            continue;
        }
        foreach (preg_split('/\s+/', trim($m[1])) ?: [] as $target) {
            if ($target !== '' && ! str_starts_with($target, '.')) {
                $targets[$target] = true;
            }
        }
    }

    return $targets;
}

/**
 * Code spans and shell-like fenced lines of one Markdown document.
 *
 * @return list<array{int, string}> [line number, text]
 */
function codeFragments(string $markdown): array
{
    $out = [];
    $fence = null;
    $language = '';
    foreach (preg_split('/\R/', $markdown) ?: [] as $i => $line) {
        if (preg_match('/^\s*(`{3,}|~{3,})\s*([\w+-]*)/', $line, $m) === 1) {
            if ($fence === null) {
                $fence = $m[1][0];
                $language = strtolower($m[2]);
            } elseif ($m[1][0] === $fence && trim($m[2]) === '') {
                $fence = null;
            }

            continue;
        }
        if ($fence !== null) {
            if (! in_array($language, SKIP_FENCE_LANGUAGES, true)) {
                $out[] = [$i + 1, $line];
            }

            continue;
        }
        if (preg_match_all('/(`+)(.+?)\1/', $line, $spans) > 0) {
            foreach ($spans[2] as $span) {
                $out[] = [$i + 1, $span];
            }
        }
    }

    return $out;
}

function isGoal(string $word): bool
{
    return preg_match('/^[A-Za-z0-9][A-Za-z0-9_.\/-]*$/', $word) === 1;
}

/**
 * @return list<string> the make goals named in one fragment
 */
function makeGoals(string $fragment): array
{
    $goals = [];
    $fragment = (string) preg_replace('/(^|\s)#.*$/', '', $fragment);
    foreach (preg_split('/&&|\|\||;|\||\$\(|[()]/', $fragment) ?: [] as $segment) {
        $words = preg_split('/\s+/', trim($segment), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $i = 0;
        while (isset($words[$i]) && (preg_match('/^[A-Za-z_][A-Za-z0-9_]*=/', $words[$i]) === 1 || in_array($words[$i], ['sudo', 'time', 'env', 'then', 'do', 'else', '$'], true))) {
            $i++;
        }
        if (($words[$i] ?? null) !== 'make') {
            continue;
        }
        for ($j = $i + 1, $n = count($words); $j < $n; $j++) {
            $word = rtrim($words[$j], ',;:.');
            if ($word === '' || str_starts_with($word, '>') || str_starts_with($word, '2>')) {
                break;
            }
            if (str_starts_with($word, '-')) {
                if (in_array($word, ['-C', '-f', '-I', '-o', '-W', '--directory', '--file'], true)) {
                    $j++;
                }

                continue;
            }
            if (preg_match('/^([A-Za-z_][A-Za-z0-9_]*)=(.*)$/', $word, $m) === 1) {
                $value = trim($m[2], '"\'');
                if ($m[1] === 'TARGET' && isGoal($value)) {
                    $goals[] = $value;
                }

                continue;
            }
            if (isGoal($word)) {
                $goals[] = $word;
            }
        }
    }

    return $goals;
}

/**
 * @return list<string> repository-relative Markdown files, sorted
 */
function defaultDocuments(string $root): array
{
    $files = [];
    foreach (['README.md', 'AGENTS.md', 'CLAUDE.md', 'loadtests/README.md'] as $file) {
        if (is_file($root.'/'.$file)) {
            $files[] = $file;
        }
    }
    if (is_dir($root.'/docs')) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/docs', FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file instanceof SplFileInfo && $file->isFile() && str_ends_with($file->getFilename(), '.md')) {
                $files[] = substr(str_replace('\\', '/', $file->getPathname()), strlen($root) + 1);
            }
        }
    }
    sort($files, SORT_STRING);

    return array_values(array_unique($files));
}

/**
 * @param  list<string>  $argv
 */
function main(array $argv): int
{
    $root = dirname(__DIR__, 2);
    $documents = [];
    foreach (array_slice($argv, 1) as $arg) {
        if (str_starts_with($arg, '--root=')) {
            $root = rtrim(substr($arg, 7), '/');
        } elseif (str_starts_with($arg, '-')) {
            fwrite(STDERR, "check-make-targets: unknown option {$arg}\n");

            return 2;
        } else {
            $documents[] = $arg;
        }
    }
    if (! is_file($root.'/Makefile')) {
        fwrite(STDERR, "check-make-targets: no Makefile in {$root}\n");

        return 2;
    }
    $targets = makefileTargets($root.'/Makefile');
    $documents = $documents === [] ? defaultDocuments($root) : $documents;

    $missing = [];
    $references = 0;
    $seen = [];
    foreach ($documents as $document) {
        $path = $root.'/'.$document;
        if (! is_file($path)) {
            fwrite(STDERR, "check-make-targets: {$document} not found\n");

            return 2;
        }
        foreach (codeFragments((string) file_get_contents($path)) as [$line, $fragment]) {
            foreach (makeGoals($fragment) as $goal) {
                $references++;
                $seen[$goal] = true;
                if (! isset($targets[$goal])) {
                    $missing[] = sprintf('%s:%d: make %s -> no target "%s" in the Makefile', $document, $line, $goal, $goal);
                }
            }
        }
    }

    if ($missing !== []) {
        fwrite(STDERR, implode("\n", $missing)."\n");
        fwrite(STDERR, sprintf("check-make-targets: %d reference(s) to a missing target (add the target or fix the document)\n", count($missing)));

        return 1;
    }
    fwrite(STDOUT, sprintf("check-make-targets: %d make references to %d distinct targets in %d documents; all exist in the Makefile\n", $references, count($seen), count($documents)));

    return 0;
}

exit(main(array_values(array_map('strval', $argv))));
