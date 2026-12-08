<?php

declare(strict_types=1);

/*
 * Enforces the coverage thresholds agreed for the package:
 * every file in a Domain layer is fully covered, the whole package at least 90% of lines.
 * Usage: php tools/coverage-check.php build/clover.xml
 */

const PACKAGE_MINIMUM = 90.0;
const DOMAIN_MINIMUM = 100.0;

$cloverPath = $argv[1] ?? 'build/clover.xml';
if (!is_file($cloverPath)) {
    fwrite(STDERR, "Coverage report not found: {$cloverPath}\n");
    exit(2);
}

$clover = simplexml_load_file($cloverPath);
if ($clover === false) {
    fwrite(STDERR, "Cannot parse {$cloverPath}\n");
    exit(2);
}

$total = 0;
$covered = 0;
$failures = [];

foreach ($clover->xpath('//file') ?: [] as $file) {
    $lines = 0;
    $hit = 0;
    foreach ($file->line as $line) {
        if ((string) $line['type'] !== 'stmt') {
            continue;
        }
        ++$lines;
        $hit += (int) $line['count'] > 0 ? 1 : 0;
    }

    $total += $lines;
    $covered += $hit;

    $name = str_replace('\\', '/', (string) $file['name']);
    if ($lines > 0 && str_contains($name, '/Domain/') && $hit < $lines) {
        $failures[] = sprintf('%s: %d of %d lines covered, Domain needs %.0f%%', $name, $hit, $lines, DOMAIN_MINIMUM);
    }
}

$percent = $total === 0 ? 100.0 : $covered / $total * 100;
if ($percent < PACKAGE_MINIMUM) {
    $failures[] = sprintf('Package: %.2f%% of lines covered, needs %.0f%%', $percent, PACKAGE_MINIMUM);
}

if ($failures !== []) {
    fwrite(STDERR, "Coverage thresholds not met:\n  " . implode("\n  ", $failures) . "\n");
    exit(1);
}

printf("Coverage OK: %.2f%% of %d lines, every Domain file at 100%%.\n", $percent, $total);
