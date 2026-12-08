<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Support;

use SebastianBergmann\Exporter\Exporter;
use Symfony\Component\VarDumper\Cloner\VarCloner;
use Symfony\Component\VarDumper\Dumper\CliDumper;

/**
 * Checks every common way an object ends up in logs or on screen: var_dump, print_r, var_export, debug_zval_dump,
 * an array cast, json_encode, Symfony VarDumper (Laravel dd()/dump()) and the PHPUnit exporter (failure messages).
 */
trait AssertsNoSecretLeak
{
    private static function assertNoSecretLeak(object $object, string $secret): void
    {
        foreach (self::renderings($object) as $how => $output) {
            self::assertStringNotContainsString($secret, $output, 'The secret leaks through ' . $how);
        }
    }

    /**
     * Arguments of the package's own frames in the trace (what Sentry, Flare and similar tools collect).
     */
    private static function assertTraceHasNoSecret(\Throwable $e, string $secret): void
    {
        self::assertNotSame(
            [],
            array_filter($e->getTrace(), static fn(array $frame): bool => isset($frame['args'])),
            'The trace has no arguments: zend.exception_ignore_args is on, so this check would prove nothing.',
        );

        foreach ($e->getTrace() as $frame) {
            $class = $frame['class'] ?? '';
            if (!str_starts_with($class, 'Voyanara\YandexDisk\\') || str_starts_with($class, 'Voyanara\YandexDisk\Tests\\')) {
                continue;
            }

            self::assertStringNotContainsString($secret, print_r($frame['args'] ?? [], true), 'The secret leaks through the trace of ' . $class);
        }
    }

    /**
     * @return array<string, string>
     */
    private static function renderings(object $object): array
    {
        if ($object instanceof \Throwable) {
            return self::exceptionRenderings($object);
        }

        ob_start();
        var_dump($object);
        $varDump = (string) ob_get_clean();

        ob_start();
        debug_zval_dump($object);
        $zvalDump = (string) ob_get_clean();

        $dumper = new CliDumper();
        $dumper->setColors(false);

        return [
            'var_dump' => $varDump,
            'debug_zval_dump' => $zvalDump,
            'print_r' => print_r($object, true),
            'var_export' => var_export($object, true),
            'array cast' => print_r((array) $object, true),
            'json_encode' => (string) json_encode($object),
            'Symfony VarDumper' => (string) $dumper->dump(new VarCloner()->cloneVar($object), true),
            'PHPUnit exporter' => new Exporter()->export($object),
        ];
    }

    /**
     * An exception carries its whole trace (test objects included), so it is rendered without the trace frames:
     * their arguments are checked by assertTraceHasNoSecret(). The previous exception is rendered too.
     *
     * @return array<string, string>
     */
    private static function exceptionRenderings(\Throwable $e): array
    {
        $properties = array_filter(
            (array) $e,
            static fn(int|string $key): bool => !str_ends_with((string) $key, "\0trace") && !str_ends_with((string) $key, "\0previous"),
            \ARRAY_FILTER_USE_KEY,
        );

        $cloner = new VarCloner();
        $cloner->setMaxItems(300);
        $dumper = new CliDumper();
        $dumper->setColors(false);

        $renderings = [
            'getMessage' => $e->getMessage(),
            'getTraceAsString' => $e->getTraceAsString(),
            'properties' => print_r($properties, true),
            'json_encode of properties' => (string) json_encode($properties, \JSON_PARTIAL_OUTPUT_ON_ERROR),
            'Symfony VarDumper' => (string) $dumper->dump($cloner->cloneVar($e), true),
        ];

        $previous = $e->getPrevious();
        if ($previous instanceof \Throwable) {
            foreach (self::exceptionRenderings($previous) as $how => $output) {
                $renderings['previous: ' . $how] = $output;
            }
        }

        return $renderings;
    }
}
