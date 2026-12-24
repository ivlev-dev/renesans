<?php

declare(strict_types=1);

namespace Renesans\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class CoverageCheckTest extends TestCase
{
    /**
     * @var list<string>
     */
    private const array CRITICAL_PACKAGES = [
        'http-core',
        'http-server',
        'http2',
        'quic',
        'jwt',
        'auth',
        'security',
        'application-bindings',
        'auth-audit',
        'auth-storage',
        'auth-storage-auth',
        'auth-storage-oauth2-client',
        'auth-storage-oauth2-server',
        'auth-storage-oidc',
        'auth-storage-rate-limit',
        'auth-storage-two-factor',
        'auth-storage-webauthn',
        'testing-phpunit',
    ];

    /**
     * @var list<string>
     */
    private array $paths = [];

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) {
            if (\is_file($path)) {
                \unlink($path);
            }
        }

        $this->paths = [];

        parent::tearDown();
    }

    #[Test]
    public function passesWhenAllCriticalPackagesMeetThresholds(): void
    {
        $path = $this->writeClover($this->packagesWithLines([true, true]));

        $result = $this->runScript([
            '--coverage=' . $path,
            '--min-total=100',
            '--min-critical=100',
        ]);

        self::assertSame(0, $result['exit_code'], $result['stderr']);
        self::assertStringContainsString('Coverage OK', $result['stdout']);
        self::assertStringContainsString('application-bindings', $result['stdout']);
        self::assertStringContainsString('auth-audit', $result['stdout']);
        self::assertStringContainsString('testing-phpunit', $result['stdout']);
    }

    #[Test]
    public function acceptsCoverageExactlyAtThresholdBoundary(): void
    {
        $path = $this->writeClover($this->packagesWithLines([true, false]));

        $result = $this->runScript([
            '--coverage=' . $path,
            '--min-total=50',
            '--min-critical=50',
        ]);

        self::assertSame(0, $result['exit_code'], $result['stderr']);
        self::assertStringContainsString('50.00%', $result['stdout']);
    }

    #[Test]
    public function failsWhenCriticalPackageIsMissingFromReport(): void
    {
        $packages = $this->packagesWithLines([true, true]);
        unset($packages['application-bindings']);
        $path = $this->writeClover($packages);

        $result = $this->runScript([
            '--coverage=' . $path,
            '--min-total=0',
            '--min-critical=0',
        ]);

        self::assertSame(1, $result['exit_code']);
        self::assertStringContainsString('application-bindings', $result['stderr']);
        self::assertStringContainsString('отсутствует', $result['stderr']);
    }

    #[Test]
    public function failsWhenTotalOrCriticalCoverageIsBelowThreshold(): void
    {
        $path = $this->writeClover($this->packagesWithLines([true, false]));

        $totalFailure = $this->runScript([
            '--coverage=' . $path,
            '--min-total=60',
            '--min-critical=0',
        ]);

        self::assertSame(1, $totalFailure['exit_code']);
        self::assertStringContainsString('общее покрытие', $totalFailure['stderr']);

        $criticalFailure = $this->runScript([
            '--coverage=' . $path,
            '--min-total=0',
            '--min-critical=51',
        ]);

        self::assertSame(1, $criticalFailure['exit_code']);
        self::assertStringContainsString('auth-storage-webauthn', $criticalFailure['stderr']);
    }

    #[Test]
    public function rejectsInvalidOptionsAndEmptyReports(): void
    {
        $invalid = $this->runScript(['--min-total=101']);

        self::assertSame(1, $invalid['exit_code']);
        self::assertStringContainsString('Ошибка опций', $invalid['stderr']);

        $emptyPath = $this->writeClover([]);
        $empty = $this->runScript(['--coverage=' . $emptyPath]);

        self::assertSame(1, $empty['exit_code']);
        self::assertStringContainsString('нет stmt-строк', $empty['stderr']);
    }

    #[Test]
    public function printsHelpWithoutReadingReport(): void
    {
        $result = $this->runScript(['--help']);

        self::assertSame(0, $result['exit_code']);
        self::assertStringContainsString('Использование: php scripts/check-coverage.php', $result['stdout']);
        self::assertStringContainsString('(по умолчанию 80)', $result['stdout']);
        self::assertStringContainsString('(по умолчанию 70)', $result['stdout']);
        self::assertStringContainsString('application-bindings', $result['stdout']);
    }

    #[Test]
    public function usesDefaultThresholdsWhenOptionsAreOmitted(): void
    {
        $path = $this->writeClover($this->packagesWithLines([true, true, true, true, false]));

        $result = $this->runScript(['--coverage=' . $path]);

        self::assertSame(0, $result['exit_code'], $result['stderr']);
        self::assertStringContainsString('порог 80.00%', $result['stdout']);
        self::assertStringContainsString('порог 70.00%', $result['stdout']);
    }

    /**
     * @param list<bool> $lines
     * @return array<string, list<bool>>
     */
    private function packagesWithLines(array $lines): array
    {
        $packages = [];

        foreach (self::CRITICAL_PACKAGES as $package) {
            $packages[$package] = $lines;
        }

        return $packages;
    }

    /**
     * @param array<string, list<bool>> $packages
     */
    private function writeClover(array $packages): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?><coverage><project>';

        foreach ($packages as $package => $lines) {
            $name = \htmlspecialchars('/app/packages/' . $package . '/src/Sample.php', \ENT_XML1);
            $xml .= '<file name="' . $name . '">';

            foreach ($lines as $index => $covered) {
                $xml .= '<line num="' . ($index + 1) . '" type="stmt" count="' . ($covered ? 1 : 0) . '"/>';
            }

            $xml .= '</file>';
        }

        $xml .= '</project></coverage>';

        $path = \tempnam(\sys_get_temp_dir(), 'renesans-coverage-');

        if ($path === false) {
            self::fail('Не удалось создать временный файл Clover-отчёта');
        }

        \file_put_contents($path, $xml);
        $this->paths[] = $path;

        return $path;
    }

    /**
     * @param list<string> $arguments
     * @return array{exit_code:int, stdout:string, stderr:string}
     */
    private function runScript(array $arguments): array
    {
        $descriptors = [
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $pipes = [];
        $process = \proc_open(
            \array_merge([\PHP_BINARY, \dirname(__DIR__) . '/scripts/check-coverage.php'], $arguments),
            $descriptors,
            $pipes,
        );

        self::assertIsResource($process);
        $stdout = \stream_get_contents($pipes[1]);
        $stderr = \stream_get_contents($pipes[2]);
        self::assertIsString($stdout);
        self::assertIsString($stderr);
        \fclose($pipes[1]);
        \fclose($pipes[2]);
        $exitCode = \proc_close($process);

        return [
            'exit_code' => $exitCode,
            'stdout' => $stdout,
            'stderr' => $stderr,
        ];
    }
}
