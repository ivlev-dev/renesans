<?php

declare(strict_types=1);

namespace Renesans\Observability\Tests\Health;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Http\Message\ServerRequest;
use Renesans\Observability\Health\HealthCheckInterface;
use Renesans\Observability\Health\HealthCheckResult;
use Renesans\Observability\Health\HealthRegistry;
use Renesans\Observability\Health\HealthStatus;
use Renesans\Observability\Health\LivenessHandler;
use Renesans\Observability\Health\ReadinessHandler;
use RuntimeException;
use Throwable;

final class HealthTest extends TestCase
{
    private function request(): ServerRequest
    {
        return new ServerRequest('GET', '/health/ready');
    }

    private function check(string $name, HealthCheckResult|Throwable $result): HealthCheckInterface
    {
        return new class ($name, $result) implements HealthCheckInterface {
            public function __construct(
                private readonly string $name,
                private readonly HealthCheckResult|Throwable $result,
            ) {
            }

            public function name(): string
            {
                return $this->name;
            }

            public function check(): HealthCheckResult
            {
                if ($this->result instanceof Throwable) {
                    throw $this->result;
                }

                return $this->result;
            }
        };
    }

    #[Test]
    public function livenessReturnsJsonOk(): void
    {
        $response = new LivenessHandler()($this->request());

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame('{"status":"ok"}', (string) $response->getBody());
    }

    #[Test]
    public function readinessReturnsOkWithChecks(): void
    {
        $registry = new HealthRegistry();
        $registry->register($this->check('database', HealthCheckResult::ok('connected')));
        $registry->register($this->check('cache', HealthCheckResult::ok()));

        $response = new ReadinessHandler($registry)->handle($this->request());

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame([
            'status' => 'ok',
            'checks' => [
                'database' => ['status' => 'ok'],
                'cache' => ['status' => 'ok'],
            ],
        ], json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function readinessReturnsDegradedWith200(): void
    {
        $registry = new HealthRegistry();
        $registry->register($this->check('database', HealthCheckResult::ok()));
        $registry->register($this->check('queue', HealthCheckResult::degraded('lagging')));

        $response = new ReadinessHandler($registry)->handle($this->request());

        self::assertSame(200, $response->getStatusCode());
        $body = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('degraded', $body['status']);
        self::assertSame(['status' => 'degraded'], $body['checks']['queue']);
    }

    #[Test]
    public function readinessReturns503OnFailure(): void
    {
        $registry = new HealthRegistry();
        $registry->register($this->check('database', HealthCheckResult::ok()));
        $registry->register($this->check('redis', HealthCheckResult::fail('unreachable')));

        $response = new ReadinessHandler($registry)->handle($this->request());

        self::assertSame(503, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        $body = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('fail', $body['status']);
        self::assertSame(['status' => 'fail'], $body['checks']['redis']);
    }

    #[Test]
    public function readinessHidesSensitiveDetailsByDefault(): void
    {
        $registry = new HealthRegistry();
        $registry->register($this->check(
            'database',
            HealthCheckResult::fail('password authentication failed', ['dsn' => 'postgres://user:secret@db'], 0.25),
        ));

        $response = new ReadinessHandler($registry)->handle($this->request());
        $raw = (string) $response->getBody();

        self::assertStringNotContainsString('password', $raw);
        self::assertStringNotContainsString('secret', $raw);
        self::assertStringNotContainsString('postgres://', $raw);
        self::assertSame([
            'status' => 'fail',
            'checks' => ['database' => ['status' => 'fail']],
        ], json_decode($raw, true, 512, JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function readinessCanIncludeMessagesAndDetails(): void
    {
        $registry = new HealthRegistry();
        $registry->register($this->check(
            'database',
            HealthCheckResult::ok('connected', ['host' => 'db'], 0.125),
        ));

        $response = new ReadinessHandler($registry, true, true)->handle($this->request());
        $body = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame([
            'status' => 'ok',
            'checks' => [
                'database' => [
                    'status' => 'ok',
                    'message' => 'connected',
                    'details' => ['host' => 'db'],
                    'duration' => 0.125,
                ],
            ],
        ], $body);
    }

    #[Test]
    public function readinessCatchesExceptionsWithoutLeakingMessage(): void
    {
        $registry = new HealthRegistry();
        $registry->register($this->check('database', new RuntimeException('secret connection string')));

        $response = new ReadinessHandler($registry, true, true)->handle($this->request());
        $raw = (string) $response->getBody();
        $body = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(503, $response->getStatusCode());
        self::assertStringNotContainsString('secret connection string', $raw);
        self::assertSame('fail', $body['checks']['database']['status']);
        self::assertSame('Health check failed', $body['checks']['database']['message']);
    }

    #[Test]
    public function registryRunsAllChecksAndReportsOverallStatus(): void
    {
        $registry = new HealthRegistry();
        $ok = $this->check('a', HealthCheckResult::ok());
        $degraded = $this->check('b', HealthCheckResult::degraded());
        $registry->register($ok)->register($degraded);

        self::assertSame([$ok, $degraded], $registry->checks());

        $report = $registry->runAll();
        self::assertSame(HealthStatus::Degraded, $report->status);
        self::assertTrue($report->isDegraded());
        self::assertFalse($report->isFail());
        self::assertFalse($report->isOk());
        self::assertSame(['a', 'b'], array_keys($report->checks));

        $registry->register($this->check('c', HealthCheckResult::fail()));
        self::assertSame(HealthStatus::Fail, $registry->runAll()->status);
    }

    #[Test]
    public function emptyRegistryIsOk(): void
    {
        $report = new HealthRegistry()->runAll();

        self::assertTrue($report->isOk());
        self::assertSame(['status' => 'ok', 'checks' => []], $report->toArray());
    }

    #[Test]
    public function duplicateAndEmptyCheckNamesAreRejected(): void
    {
        $registry = new HealthRegistry();
        $registry->register($this->check('db', HealthCheckResult::ok()));

        $this->expectException(InvalidArgumentException::class);
        $registry->register($this->check('db', HealthCheckResult::ok()));
    }

    #[Test]
    public function emptyCheckNameIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new HealthRegistry()->register($this->check('   ', HealthCheckResult::ok()));
    }

    #[Test]
    public function resultFactoriesAndFlags(): void
    {
        $ok = HealthCheckResult::ok('fine');
        self::assertTrue($ok->isOk());
        self::assertFalse($ok->isDegraded());
        self::assertFalse($ok->isFail());
        self::assertSame(HealthStatus::Ok, $ok->status);

        $degraded = HealthCheckResult::degraded();
        self::assertTrue($degraded->isDegraded());

        $fail = HealthCheckResult::fail();
        self::assertTrue($fail->isFail());
        self::assertSame(['status' => 'fail'], $fail->toArray());
        self::assertSame(['status' => 'fail', 'message' => 'fail'], $fail->toArray(true));
    }

    #[Test]
    public function reportToArraySupportsPartialFields(): void
    {
        $report = new \Renesans\Observability\Health\HealthReport(
            HealthStatus::Degraded,
            ['cache' => HealthCheckResult::degraded('slow', ['lag' => 2], 0.5)],
        );

        self::assertSame([
            'status' => 'degraded',
            'checks' => ['cache' => ['status' => 'degraded', 'message' => 'slow']],
        ], $report->toArray(true, false));

        self::assertSame([
            'status' => 'degraded',
            'checks' => ['cache' => ['status' => 'degraded', 'details' => ['lag' => 2], 'duration' => 0.5]],
        ], $report->toArray(false, true));
    }
}
