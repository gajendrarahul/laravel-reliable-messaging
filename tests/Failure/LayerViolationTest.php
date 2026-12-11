<?php

declare(strict_types=1);

namespace Gajendrarahul\ReliableMessaging\Tests\Failure;

use Gajendrarahul\ReliableMessaging\Tests\Architecture\Support\ImportScanner;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Meta-test: the layer checks must fail on a known violation
 * (tests/Fixtures/LayerViolation imports Illuminate into the Domain layer).
 */
final class LayerViolationTest extends TestCase
{
    private static function root(): string
    {
        return dirname(__DIR__, 2);
    }

    public function test_the_import_scanner_reports_the_fixture_violation(): void
    {
        self::assertSame(
            ['ImportsIlluminate.php: Illuminate\\Support\\Str'],
            ImportScanner::violations(self::root().'/tests/Fixtures/LayerViolation/src/Domain', ['Illuminate\\']),
        );
    }

    public function test_deptrac_fails_on_the_fixture_violation(): void
    {
        // The formatter is explicit because deptrac switches to GitHub's
        // "::error" lines on its own when it detects GitHub Actions.
        $process = new Process(
            [PHP_BINARY, self::root().'/vendor/bin/deptrac', 'analyse', '--config-file=deptrac.yaml', '--no-progress', '--no-cache', '--formatter=table'],
            self::root().'/tests/Fixtures/LayerViolation',
        );
        $process->setTimeout(120);
        $process->run();

        $output = $process->getOutput().$process->getErrorOutput();

        self::assertNotSame(0, $process->getExitCode(), $output);
        self::assertStringContainsString('ImportsIlluminate', $output);
        self::assertStringContainsString('Illuminate\\Support\\Str', $output);
        self::assertMatchesRegularExpression('/Violations\s*\|?\s*[1-9]/i', $output);
    }

    public function test_deptrac_passes_on_the_package_source(): void
    {
        $process = new Process(
            [PHP_BINARY, self::root().'/vendor/bin/deptrac', 'analyse', '--config-file=deptrac.yaml', '--no-progress', '--no-cache'],
            self::root(),
        );
        $process->setTimeout(120);
        $process->run();

        self::assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
    }
}
