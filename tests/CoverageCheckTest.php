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
        'oauth2-server',
        'oidc',
        'webauthn',
        'two-factor',
        'redis',
        'database',
        'database-mysql',
        'database-postgres',
        'database-sqlite',
        'websocket',
        'webhooks',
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

        $invalidClassFloor = $this->runScript(['--min-class-line=101']);

        self::assertSame(1, $invalidClassFloor['exit_code']);
        self::assertStringContainsString('--min-class-line', $invalidClassFloor['stderr']);
    }

    #[Test]
    public function enforcesBranchFloorWhenBranchDataIsPresent(): void
    {
        $path = $this->writeClover($this->packagesWithLines([true, true]), [1, 2]);

        $ok = $this->runScript([
            '--coverage=' . $path,
            '--min-total=0',
            '--min-critical=0',
            '--min-branch=50',
        ]);

        self::assertSame(0, $ok['exit_code'], $ok['stderr']);
        self::assertStringContainsString('50.00%', $ok['stdout']);

        $failed = $this->runScript([
            '--coverage=' . $path,
            '--min-total=0',
            '--min-critical=0',
            '--min-branch=60',
        ]);

        self::assertSame(1, $failed['exit_code']);
        self::assertStringContainsString('покрытие ветвлений', $failed['stderr']);
    }

    #[Test]
    public function skipsBranchFloorWhenBranchDataIsAbsent(): void
    {
        $path = $this->writeClover($this->packagesWithLines([true, true]));

        $result = $this->runScript([
            '--coverage=' . $path,
            '--min-total=0',
            '--min-critical=0',
            '--min-branch=90',
        ]);

        self::assertSame(0, $result['exit_code'], $result['stderr']);
        self::assertStringContainsString('данные conditionals отсутствуют', $result['stdout']);
    }

    #[Test]
    public function enforcesFileFloorAndSkipsSmallFiles(): void
    {
        $path = $this->writeClover($this->packagesWithLines([true, true, true, true, false]));

        $ok = $this->runScript([
            '--coverage=' . $path,
            '--min-total=0',
            '--min-critical=0',
            '--min-file-line=80',
        ]);

        self::assertSame(0, $ok['exit_code'], $ok['stderr']);
        self::assertStringContainsString('Покрытие строк файлов ниже 80.00%: 0 файлов', $ok['stdout']);

        $failed = $this->runScript([
            '--coverage=' . $path,
            '--min-total=0',
            '--min-critical=0',
            '--min-file-line=81',
        ]);

        self::assertSame(1, $failed['exit_code']);
        self::assertStringContainsString('файлов ниже порога покрытия строк 81.00%', $failed['stderr']);

        $smallPath = $this->writeClover($this->packagesWithLines([true, false]));

        $small = $this->runScript([
            '--coverage=' . $smallPath,
            '--min-total=0',
            '--min-critical=0',
            '--min-file-line=100',
        ]);

        self::assertSame(0, $small['exit_code'], $small['stderr']);
        self::assertStringContainsString('0 файлов', $small['stdout']);
    }

    #[Test]
    public function enforcesClassFloorAndSkipsSmallClasses(): void
    {
        $path = $this->writeClover($this->packagesWithLines([true, true, true, false, false]));

        $ok = $this->runScript([
            '--coverage=' . $path,
            '--min-total=0',
            '--min-critical=0',
            '--min-class-line=60',
        ]);

        self::assertSame(0, $ok['exit_code'], $ok['stderr']);
        self::assertStringContainsString('Покрытие строк классов ниже 60.00%: 0 классов', $ok['stdout']);

        $failed = $this->runScript([
            '--coverage=' . $path,
            '--min-total=0',
            '--min-critical=0',
            '--min-class-line=61',
        ]);

        self::assertSame(1, $failed['exit_code']);
        self::assertStringContainsString('классов ниже порога покрытия строк 61.00%', $failed['stderr']);
        self::assertStringContainsString('Sample\\', $failed['stderr']);

        $smallPath = $this->writeClover($this->packagesWithLines([true, false]));

        $small = $this->runScript([
            '--coverage=' . $smallPath,
            '--min-total=0',
            '--min-critical=0',
            '--min-class-line=100',
        ]);

        self::assertSame(0, $small['exit_code'], $small['stderr']);
        self::assertStringContainsString('0 классов', $small['stdout']);
    }

    #[Test]
    public function excludesBootstrapAliasesAndSubprocessEntrypointsFromFloor(): void
    {
        $path = $this->writeClover(
            $this->packagesWithLines([true, true, true, true, true]),
            null,
            [
                '/app/packages/http-core/src/aliases.php' => [false, false, false, false, false, false],
                '/app/packages/runtime/src/Runtime.php' => [false, false, false, false, false, false],
                '/app/packages/runtime/src/WorkerProcess.php' => [false, false, false, false, false, false],
                '/app/packages/application/src/Runtime/HttpServerWorker.php' => [false, false, false, false, false, false],
                '/app/packages/database-sqlite/src/Worker/sqlite_worker.php' => [false, false, false, false, false, false],
            ],
        );

        $result = $this->runScript([
            '--coverage=' . $path,
            '--min-total=0',
            '--min-critical=0',
            '--min-file-line=100',
            '--min-class-line=100',
        ]);

        self::assertSame(0, $result['exit_code'], $result['stderr']);
        self::assertStringContainsString('0 файлов', $result['stdout']);
        self::assertStringContainsString('0 классов', $result['stdout']);
    }

    #[Test]
    public function printsHelpWithoutReadingReport(): void
    {
        $result = $this->runScript(['--help']);

        self::assertSame(0, $result['exit_code']);
        self::assertStringContainsString('Использование: php scripts/check-coverage.php', $result['stdout']);
        self::assertStringContainsString('(по умолчанию 80)', $result['stdout']);
        self::assertStringContainsString('(по умолчанию 70)', $result['stdout']);
        self::assertStringContainsString('--min-class-line=PERCENT', $result['stdout']);
        self::assertStringContainsString('не менее чем 5 stmt-строками', $result['stdout']);
        self::assertStringContainsString('bootstrap-алиасы', $result['stdout']);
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
     * @param array{0: int, 1: int}|null $branches
     * @param array<string, list<bool>> $extraFiles
     */
    private function writeClover(array $packages, ?array $branches = null, array $extraFiles = []): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?><coverage><project>';

        foreach ($packages as $package => $lines) {
            $name = '/app/packages/' . $package . '/src/Sample.php';
            $className = 'Sample\\' . \str_replace(' ', '', \ucwords(\str_replace(['-', '_'], ' ', $package))) . 'Class';
            $xml .= $this->fileXml($name, $className, $lines, $branches);
        }

        $index = 0;

        foreach ($extraFiles as $filePath => $lines) {
            $className = 'Sample\\ExtraClass' . (++$index);
            $xml .= $this->fileXml($filePath, $className, $lines);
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
     * @param list<bool> $lines
     * @param array{0: int, 1: int}|null $branches
     */
    private function fileXml(string $name, string $className, array $lines, ?array $branches = null): string
    {
        $xml = '<file name="' . \htmlspecialchars($name, \ENT_XML1) . '">';

        if ($branches !== null) {
            $xml .= '<metrics conditionals="' . $branches[1] . '" coveredconditionals="' . $branches[0] . '"/>';
        }

        $coveredCount = \count(\array_filter($lines));
        $xml .= '<class name="' . \htmlspecialchars($className, \ENT_XML1) . '" namespace="Sample">';
        $xml .= '<metrics statements="' . \count($lines) . '" coveredstatements="' . $coveredCount . '"/>';
        $xml .= '</class>';

        foreach ($lines as $index => $covered) {
            $xml .= '<line num="' . ($index + 1) . '" type="stmt" count="' . ($covered ? 1 : 0) . '"/>';
        }

        return $xml . '</file>';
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
