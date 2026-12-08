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
}
