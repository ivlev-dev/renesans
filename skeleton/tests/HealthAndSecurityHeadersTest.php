<?php

declare(strict_types=1);

namespace Skeleton\Tests;

use App\Health\StorageHealthCheck;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Config\Config;
use Renesans\Config\Env;
use Renesans\Database\ConnectionInterface;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\Observability\Health\HealthStatus;
use Renesans\Security\SecurityHeadersMiddleware;
use Skeleton\Tests\Support\ApiTestClient;
use Skeleton\Tests\Support\InteractsWithApp;

final class HealthAndSecurityHeadersTest extends TestCase
{
    use InteractsWithApp;

    protected function tearDown(): void
    {
        $this->tearDownApp();
    }

    #[Test]
    public function configDefaultsAreSecureWhenEnvironmentIsMissing(): void
    {
        $configDir = dirname(__DIR__) . '/config';
        $app = Config::fromFile($configDir . '/app.php', new Env([]))->get('');
        self::assertIsArray($app);
        self::assertSame('production', $app['env'] ?? null);
        self::assertFalse($app['debug'] ?? true);

        $mail = Config::fromFile($configDir . '/mail.php', new Env([]))->get('');
        self::assertIsArray($mail);
        self::assertSame('smtp', $mail['mailer'] ?? null);

        $devMail = Config::fromFile($configDir . '/mail.php', new Env(['APP_ENV' => 'development']))->get('');
        self::assertIsArray($devMail);
        self::assertSame('memory', $devMail['mailer'] ?? null);

        $session = Config::fromFile($configDir . '/session.php', new Env([]))->get('');
        self::assertIsArray($session);
        self::assertTrue($session['secure'] ?? false);

        $auth = Config::fromFile($configDir . '/auth.php', new Env([]))->get('');
        self::assertIsArray($auth);
        self::assertTrue($auth['remember']['secure'] ?? false);
    }

    #[Test]
    public function itReportsLivenessAndReadinessWithRealChecks(): void
    {
        $this->bootApp();
        $client = $this->client();

        $live = $client->request('GET', '/health/live');
        self::assertSame(200, $live->getStatusCode());
        self::assertSame(['status' => 'ok'], ApiTestClient::decode($live));

        $ready = $client->request('GET', '/health/ready');
        self::assertSame(200, $ready->getStatusCode());
        $readyPayload = ApiTestClient::decode($ready);
        self::assertSame('ok', $readyPayload['status'] ?? null);
        self::assertSame('ok', $readyPayload['checks']['database']['status'] ?? null);
        self::assertSame('ok', $readyPayload['checks']['storage']['status'] ?? null);

        $health = $client->request('GET', '/health', null, ['X-Request-Id' => 'health-check']);
        self::assertSame(200, $health->getStatusCode());
        $healthPayload = ApiTestClient::decode($health);
        self::assertSame('ok', $healthPayload['status'] ?? null);
        self::assertSame('health-check', $healthPayload['request_id'] ?? null);
        self::assertSame('ok', $healthPayload['checks']['database']['status'] ?? null);
    }

    #[Test]
    public function itReturnsServiceUnavailableWhenDatabaseCheckFails(): void
    {
        $this->bootApp();
        $client = $this->client();
        $connection = $this->app()->get(ConnectionInterface::class);
        self::assertInstanceOf(ConnectionInterface::class, $connection);
        $connection->close();

        $ready = $client->request('GET', '/health/ready');
        self::assertSame(503, $ready->getStatusCode());
        $payload = ApiTestClient::decode($ready);
        self::assertSame('fail', $payload['status'] ?? null);
        self::assertSame('fail', $payload['checks']['database']['status'] ?? null);
        self::assertSame('ok', $payload['checks']['storage']['status'] ?? null);

        $health = $client->request('GET', '/health');
        self::assertSame(503, $health->getStatusCode());
    }

    #[Test]
    public function storageHealthCheckFailsWhenDirectoryCannotBeCreated(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'renesans-storage-');
        self::assertIsString($file);

        try {
            $check = new StorageHealthCheck($file . '/nested');
            self::assertSame('storage', $check->name());
            $result = $check->check();
            self::assertSame(HealthStatus::Fail, $result->status);
        } finally {
            @unlink($file);
        }
    }

    #[Test]
    public function securityHeadersAreAppliedAndHstsOnlyForSecureRequests(): void
    {
        $this->bootApp();
        $client = $this->client();

        $response = $client->request('GET', '/health/live');
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString("default-src 'self'", $response->getHeaderLine('Content-Security-Policy'));
        self::assertStringContainsString("frame-ancestors 'none'", $response->getHeaderLine('Content-Security-Policy'));
        self::assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'));
        self::assertSame('DENY', $response->getHeaderLine('X-Frame-Options'));
        self::assertSame('strict-origin-when-cross-origin', $response->getHeaderLine('Referrer-Policy'));
        self::assertSame('same-origin', $response->getHeaderLine('Cross-Origin-Opener-Policy'));
        self::assertSame('same-origin', $response->getHeaderLine('Cross-Origin-Resource-Policy'));
        self::assertFalse($response->hasHeader('Strict-Transport-Security'));
        self::assertFalse($response->hasHeader('Server'));
        self::assertFalse($response->hasHeader('X-Powered-By'));

        $middleware = $this->app()->get(SecurityHeadersMiddleware::class);
        self::assertInstanceOf(SecurityHeadersMiddleware::class, $middleware);
        $inner = new class () implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(200, ['Server' => 'test-server', 'X-Powered-By' => 'PHP'], 'ok');
            }
        };

        $secure = $middleware->process(new ServerRequest('GET', 'https://localhost/health/live'), $inner);
        self::assertSame('max-age=31536000; includeSubDomains', $secure->getHeaderLine('Strict-Transport-Security'));
        self::assertFalse($secure->hasHeader('Server'));
        self::assertFalse($secure->hasHeader('X-Powered-By'));
        self::assertStringContainsString("default-src 'self'", $secure->getHeaderLine('Content-Security-Policy'));

        $plain = $middleware->process(new ServerRequest('GET', 'http://localhost/health/live'), $inner);
        self::assertFalse($plain->hasHeader('Strict-Transport-Security'));
    }
}
