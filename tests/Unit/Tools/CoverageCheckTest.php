<?php

declare(strict_types=1);

namespace Voyanara\YandexDisk\Tests\Unit\Tools;

use PHPUnit\Framework\TestCase;

/**
 * tools/coverage-check.php enforces the agreed thresholds in CI, so it must not be fooled.
 */
final class CoverageCheckTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/coverage-check-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/src/Disk/Domain', 0o777, true);
        mkdir($this->dir . '/src/Disk/Infrastructure', 0o777, true);
    }

    protected function tearDown(): void
    {
        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        ) as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }

        rmdir($this->dir);
    }

    public function test_passes_a_fully_covered_report(): void
    {
        $this->source('Disk/Domain/Path.php', 'final class Path {}');

        [$code, $output] = $this->run_check([['Disk/Domain/Path.php', [['stmt', 1], ['stmt', 2]]]]);

        self::assertSame(0, $code, $output);
        self::assertStringContainsString('Coverage OK', $output);
    }

    public function test_fails_when_a_domain_file_is_not_fully_covered(): void
    {
        $this->source('Disk/Domain/Path.php', 'final class Path {}');

        [$code, $output] = $this->run_check([['Disk/Domain/Path.php', [['stmt', 1], ['stmt', 0]]]]);

        self::assertSame(1, $code);
        self::assertStringContainsString('Disk/Domain/Path.php', $output);
    }

    public function test_fails_when_the_package_is_below_90_percent(): void
    {
        $this->source('Disk/Infrastructure/Client.php', 'final class Client {}');

        [$code, $output] = $this->run_check([['Disk/Infrastructure/Client.php', [['stmt', 1], ['stmt', 0]]]]);

        self::assertSame(1, $code);
        self::assertStringContainsString('50.000%', $output);
    }

    public function test_fails_on_an_empty_report(): void
    {
        [$code, $output] = $this->run_check([]);

        self::assertSame(1, $code);
        self::assertStringContainsString('no files', $output);
    }

    public function test_fails_when_a_class_is_missing_from_the_report(): void
    {
        $this->source('Disk/Domain/Path.php', 'final class Path {}');
        $this->source('Disk/Domain/TrashPath.php', 'final readonly class TrashPath {}');

        [$code, $output] = $this->run_check([['Disk/Domain/Path.php', [['stmt', 1]]]]);

        self::assertSame(1, $code);
        self::assertStringContainsString('TrashPath.php', $output);
    }

    public function test_an_interface_without_code_may_be_absent(): void
    {
        $this->source('Disk/Domain/Path.php', 'final class Path {}');
        $this->source('Disk/Domain/Resources.php', 'interface Resources {}');

        [$code, $output] = $this->run_check([['Disk/Domain/Path.php', [['stmt', 1]]]]);

        self::assertSame(0, $code, $output);
    }

    public function test_an_unexecuted_domain_method_without_statements_fails(): void
    {
        $this->source('Disk/Domain/Path.php', 'final class Path {}');

        [$code, $output] = $this->run_check([['Disk/Domain/Path.php', [['method', 0], ['stmt', 1]]]]);

        self::assertSame(1, $code);
        self::assertStringContainsString('Disk/Domain/Path.php', $output);
    }

    public function test_coverage_ignore_markers_are_not_allowed_in_the_domain(): void
    {
        $this->source('Disk/Domain/Path.php', "final class Path {\n    #[CodeCoverageIgnore]\n    public function a() {}\n}");

        [$code, $output] = $this->run_check([['Disk/Domain/Path.php', [['stmt', 1]]]]);

        self::assertSame(1, $code);
        self::assertStringContainsString('ignore', $output);
    }

    private function source(string $relative, string $code): void
    {
        file_put_contents($this->dir . '/src/' . $relative, "<?php\n" . $code . "\n");
    }

    /**
     * @param list<array{string, list<array{string, int}>}> $files
     *
     * @return array{int, string}
     */
    private function run_check(array $files): array
    {
        $xml = '<coverage><project>';
        foreach ($files as [$relative, $lines]) {
            $xml .= '<file name="' . $this->dir . '/src/' . $relative . '">';
            foreach ($lines as $number => [$type, $count]) {
                $xml .= \sprintf('<line num="%d" type="%s" count="%d"/>', $number + 1, $type, $count);
            }
            $xml .= '</file>';
        }
        $xml .= '</project></coverage>';
        file_put_contents($this->dir . '/clover.xml', $xml);

        $command = [\PHP_BINARY, \dirname(__DIR__, 3) . '/tools/coverage-check.php', $this->dir . '/clover.xml', $this->dir . '/src'];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        \assert(\is_resource($process));
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);

        return [proc_close($process), $output];
    }
}
