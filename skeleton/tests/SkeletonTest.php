<?php

declare(strict_types=1);

namespace Skeleton\Tests;

use App\Entity\User;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Application\Application;
use Renesans\Bindings\Console\ConsoleKernel;
use Renesans\Console\Output;
use Renesans\EventLoop\Loop;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\Http\MiddlewareDispatcher;
use Renesans\Http\Router;
use Renesans\Migrations\MigrationLoader;
use Renesans\Migrations\Migrator;
use Renesans\Orm\Metadata\MetadataFactory;
use RuntimeException;
use SQLite3;

final class SkeletonTest extends TestCase
{
    protected function setUp(): void
    {
        Loop::reset();
    }

    protected function tearDown(): void
    {
        Loop::reset();
    }

    private function makeApp(): Application
    {
        $app = require dirname(__DIR__) . '/bootstrap.php';

        if (!$app instanceof Application) {
            throw new RuntimeException('bootstrap.php must return an Application instance');
        }

        return $app;
    }

    #[Test]
    public function itHandlesHealthRouteWithJsonAndRequestId(): void
    {
        $app = $this->makeApp();
        $app->boot();

        try {
            $router = $app->get(Router::class);
            self::assertInstanceOf(Router::class, $router);

            $handler = (new MiddlewareDispatcher($router))->withMiddleware(
                $app->get(\App\Http\Middleware\RequestIdMiddleware::class),
            );
            $request = new ServerRequest('GET', 'http://localhost/health', ['X-Request-Id' => 'test-id']);
            $response = $handler->handle($request);

            self::assertSame(200, $response->getStatusCode());
            self::assertStringContainsString('application/json', $response->getHeaderLine('Content-Type'));
            self::assertSame('test-id', $response->getHeaderLine('X-Request-Id'));

            $payload = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($payload);
            self::assertSame('ok', $payload['status'] ?? null);
            self::assertSame('test-id', $payload['request_id'] ?? null);
        } finally {
            $app->shutdown();
        }
    }

    #[Test]
    public function itRunsHelloConsoleCommand(): void
    {
        $app = $this->makeApp();
        $stdout = fopen('php://memory', 'r+');
        $stderr = fopen('php://memory', 'r+');
        self::assertIsResource($stdout);
        self::assertIsResource($stderr);

        try {
            $kernel = new ConsoleKernel($app);
            $code = $kernel->run(['bin/console', 'app:hello', 'Renesans'], new Output($stdout, $stderr));
            rewind($stdout);
            $output = (string) stream_get_contents($stdout);

            self::assertSame(0, $code);
            self::assertStringContainsString('Hello, Renesans!', $output);
        } finally {
            fclose($stdout);
            fclose($stderr);
        }
    }

    #[Test]
    public function itDiscoversMigrationAndMapsUserEntity(): void
    {
        $app = $this->makeApp();
        $app->boot();

        try {
            $loader = $app->get(MigrationLoader::class);
            self::assertInstanceOf(MigrationLoader::class, $loader);
            $migrations = $loader->load();
            self::assertArrayHasKey('20261216000000_create_users_table', $migrations);

            $metadataFactory = $app->get(MetadataFactory::class);
            self::assertInstanceOf(MetadataFactory::class, $metadataFactory);
            $metadata = $metadataFactory->getMetadata(User::class);
            self::assertSame('users', $metadata->tableName);
        } finally {
            $app->shutdown();
        }
    }

    #[Test]
    public function itRunsExampleMigrationOnTemporarySqliteDatabase(): void
    {
        $database = sys_get_temp_dir() . '/renesans-skeleton-test-' . bin2hex(random_bytes(8)) . '.sqlite';
        $previous = getenv('DB_DATABASE');
        putenv('DB_DATABASE=' . $database);
        $app = $this->makeApp();
        $app->boot();

        try {
            $migrator = $app->get(Migrator::class);
            self::assertInstanceOf(Migrator::class, $migrator);
            $records = $migrator->migrate();
            self::assertCount(3, $records);
            foreach ($records as $record) {
                self::assertSame('migrated', $record['status']);
            }

            $sqlite = new SQLite3($database);
            $result = $sqlite->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'users'");
            self::assertNotFalse($result);
            $row = $result->fetchArray(SQLITE3_ASSOC);
            $result->finalize();
            $sqlite->close();

            self::assertIsArray($row);
            self::assertSame('users', $row['name']);
        } finally {
            $app->shutdown();
            putenv($previous === false ? 'DB_DATABASE' : 'DB_DATABASE=' . $previous);

            foreach (['', '-wal', '-shm', '-journal'] as $suffix) {
                if (is_file($database . $suffix)) {
                    unlink($database . $suffix);
                }
            }
        }
    }

    #[Test]
    public function middlewareAddsRequestIdToPlainResponses(): void
    {
        $middleware = new \App\Http\Middleware\RequestIdMiddleware();
        $handler = new class () implements \Psr\Http\Server\RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(200, [], 'ok');
            }
        };

        $response = $middleware->process(new ServerRequest('GET', 'http://localhost/'), $handler);
        self::assertSame(200, $response->getStatusCode());
        self::assertNotSame('', $response->getHeaderLine('X-Request-Id'));
    }
}
