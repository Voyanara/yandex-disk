<?php

declare(strict_types=1);

/*
 * Enforces the coverage thresholds agreed for the package:
 * every file in a Domain layer is fully covered (statements and methods, no ignore markers),
 * the whole package at least 90% of statements, and every class, enum or trait of src/ is in the report.
 *
 * Usage: php tools/coverage-check.php build/clover.xml [src]
 */

const PACKAGE_MINIMUM = 90.0;

$cloverPath = $argv[1] ?? 'build/clover.xml';
$sourceDir = rtrim(str_replace('\\', '/', $argv[2] ?? __DIR__ . '/../src'), '/');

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
$reported = [];
$failures = [];

foreach ($clover->xpath('//file') ?: [] as $file) {
    $name = str_replace('\\', '/', (string) $file['name']);
    $reported[basename($name) . '|' . substr($name, (int) strrpos($name, '/src/'))] = true;
    $isDomain = str_contains($name, '/Domain/');
    $statements = 0;
    $hit = 0;
    $unexecutedMethods = 0;

    foreach ($file->line as $line) {
        $count = (int) $line['count'];
        if ((string) $line['type'] === 'method' && $count === 0) {
            ++$unexecutedMethods;
        }

        if ((string) $line['type'] !== 'stmt') {
            continue;
        }

        ++$statements;
        $hit += $count > 0 ? 1 : 0;
    }

    $total += $statements;
    $covered += $hit;

    if ($isDomain && ($hit < $statements || $unexecutedMethods > 0)) {
        $failures[] = sprintf(
            '%s: %d of %d statements covered, %d methods never run; Domain needs 100%%',
            $name,
            $hit,
            $statements,
            $unexecutedMethods,
        );
    }
}

if ($reported === []) {
    $failures[] = 'The report has no files: check <source> in phpunit.xml.dist.';
}

$sources = is_dir($sourceDir)
    ? new RecursiveIteratorIterator(new RecursiveDirectoryIterator($sourceDir, FilesystemIterator::SKIP_DOTS))
    : [];

foreach ($sources as $source) {
    if (!$source instanceof SplFileInfo || $source->getExtension() !== 'php') {
        continue;
    }

    $path = str_replace('\\', '/', $source->getPathname());
    $code = (string) file_get_contents($path);
    $key = basename($path) . '|' . substr($path, (int) strrpos($path, '/src/'));

    if (!isset($reported[$key]) && preg_match('/^\s*(?:(?:final|abstract|readonly)\s+)*(?:class|enum|trait)\s/m', $code) === 1) {
        $failures[] = $path . ': missing from the coverage report (no test loads it)';
    }

    if (str_contains($path, '/Domain/') && preg_match('/codeCoverageIgnore|CodeCoverageIgnore/', $code) === 1) {
        $failures[] = $path . ': coverage ignore markers are not allowed in the Domain layer';
    }
}

$percent = $total === 0 ? 0.0 : $covered / $total * 100;
if ($total > 0 && $percent < PACKAGE_MINIMUM) {
    $failures[] = sprintf('Package: %.3f%% of statements covered, needs %.0f%%', $percent, PACKAGE_MINIMUM);
}

if ($failures !== []) {
    fwrite(STDERR, "Coverage thresholds not met:\n  " . implode("\n  ", $failures) . "\n");
    exit(1);
}

printf("Coverage OK: %.3f%% of %d statements, every Domain file at 100%%.\n", $percent, $total);
