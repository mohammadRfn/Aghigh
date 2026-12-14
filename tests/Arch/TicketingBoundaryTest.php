<?php

declare(strict_types=1);

/** ADR 0001: Ticketing reaches Identity only through its public contracts; no other module may use Ticketing. */
it('lets Ticketing reference Identity only through its public contracts', function (): void {
    $allowed = [
        'Modules\\Identity\\Contracts\\CurrentUser',
        'Modules\\Identity\\Contracts\\UserDirectory',
        'Modules\\Identity\\Contracts\\StaffDirectory',
        'Modules\\Identity\\Contracts\\StaffMember',
    ];
    $violations = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2).'/Modules/Ticketing', FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        preg_match_all('/Modules\\\\Identity(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*/', (string) file_get_contents($file->getPathname()), $matches);
        foreach ($matches[0] as $reference) {
            if (! in_array($reference, $allowed, true)) {
                $violations[] = $file->getPathname().' -> '.$reference;
            }
        }
    }
    expect($violations)->toBe([]);
});

it('lets Ticketing touch no other feature module', function (): void {
    $violations = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2).'/Modules/Ticketing', FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        preg_match_all('/Modules\\\\(Catalog|Inventory|Ordering|Payment|Chat|Notification)\\\\/', (string) file_get_contents($file->getPathname()), $matches);
        foreach ($matches[0] as $reference) {
            $violations[] = $file->getPathname().' -> '.$reference;
        }
    }
    expect($violations)->toBe([]);
});

it('is not used by any other module', function (): void {
    $violations = [];
    foreach (glob(dirname(__DIR__, 2).'/Modules/*', GLOB_ONLYDIR) ?: [] as $directory) {
        if (basename($directory) === 'Ticketing') {
            continue;
        }
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php' && str_contains((string) file_get_contents($file->getPathname()), 'Modules\\Ticketing')) {
                $violations[] = $file->getPathname();
            }
        }
    }
    expect($violations)->toBe([]);
});

it('creates no foreign key from Ticketing tables to another module', function (): void {
    $migration = (string) file_get_contents(dirname(__DIR__, 2).'/Modules/Ticketing/database/migrations/2026_12_13_000001_create_ticketing_tables.php');
    preg_match_all("/constrained\\('([a-z_]+)'\\)|references\\('[a-z_]+'\\)->on\\('([a-z_]+)'\\)/", $migration, $matches);
    $targets = array_filter(array_merge($matches[1], $matches[2]));

    expect($targets)->not->toBeEmpty()->and(array_unique($targets))->toBe(['tickets']);
});
