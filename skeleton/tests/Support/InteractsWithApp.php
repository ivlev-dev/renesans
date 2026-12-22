<?php

declare(strict_types=1);

namespace Skeleton\Tests\Support;

use Psr\Http\Server\MiddlewareInterface;
use Renesans\Application\Application;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Http\MiddlewareDispatcher;
use Renesans\Http\Router;
use Renesans\Mailer\Transport\MemoryTransport;
use Renesans\Migrations\Migrator;
use RuntimeException;
use Throwable;

trait InteractsWithApp
{
    private ?Application $app = null;

    private ?ApiTestClient $client = null;

    private ?EventLoop $loop = null;

    private ?string $databasePath = null;

    private ?string $sessionDirectory = null;

    /**
     * @var array<string, string|false>
     */
    private array $previousEnv = [];

    /**
     * @param array<string, string> $overrides
     */
    private function bootApp(array $overrides = []): Application
    {
        Loop::reset();

        $databasePath = sys_get_temp_dir() . '/renesans-skeleton-auth-' . bin2hex(random_bytes(8)) . '.sqlite';
        $sessionDirectory = sys_get_temp_dir() . '/renesans-skeleton-sessions-' . bin2hex(random_bytes(8));
        $this->databasePath = $databasePath;
        $this->sessionDirectory = $sessionDirectory;

        $env = array_merge([
            'APP_ENV' => 'testing',
            'APP_DEBUG' => 'true',
            'APP_URL' => 'http://localhost',
            'APP_KEY' => 'skeleton-test-app-key-0123456789abcdef',
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => $databasePath,
            'SESSION_PATH' => $sessionDirectory,
            'SESSION_SECURE' => 'false',
            'SESSION_COOKIE' => 'renesans_session',
            'SESSION_COOKIE_LIFETIME' => '0',
            'SESSION_GC_PROBABILITY' => '0',
            'MAIL_MAILER' => 'memory',
            'MAIL_FROM_ADDRESS' => 'no-reply@example.com',
            'MAIL_FROM_NAME' => 'Renesans Skeleton',
            'AUTH_ARGON2_MEMORY' => '1024',
            'AUTH_ARGON2_TIME' => '1',
            'AUTH_ARGON2_THREADS' => '1',
            'AUTH_REMEMBER_LIFETIME' => '3600',
            'AUTH_TWO_FACTOR_WINDOW' => '10',
            'WEBAUTHN_RP_ID' => 'example.com',
            'WEBAUTHN_RP_NAME' => 'Skeleton Test RP',
            'WEBAUTHN_ORIGIN' => 'https://example.com',
        ], $overrides);

        foreach ($env as $key => $value) {
            if (!array_key_exists($key, $this->previousEnv)) {
                $this->previousEnv[$key] = getenv($key);
            }

            putenv($key . '=' . $value);
        }

        $appPath = dirname(__DIR__, 2) . '/bootstrap.php';
        $app = require $appPath;

        if (!$app instanceof Application) {
            throw new RuntimeException('bootstrap.php must return an Application instance.');
        }

        $app->boot();
        $this->app = $app;

        $migrator = $app->get(Migrator::class);

        if (!$migrator instanceof Migrator) {
            throw new RuntimeException('Migrator service is invalid.');
        }

        $migrator->migrate();

        $router = $app->get(Router::class);

        if (!$router instanceof Router) {
            throw new RuntimeException('Router service is invalid.');
        }

        $dispatcher = new MiddlewareDispatcher($router);
        $middleware = $app->config('http.middleware', []);

        if (!is_array($middleware)) {
            throw new RuntimeException("Configuration 'http.middleware' must be an array.");
        }

        foreach ($middleware as $id) {
            if (!is_string($id)) {
                throw new RuntimeException('HTTP middleware entries must be strings.');
            }

            $resolved = $app->get($id);

            if (!$resolved instanceof MiddlewareInterface) {
                throw new RuntimeException(sprintf('Middleware "%s" must implement MiddlewareInterface.', $id));
            }

            $dispatcher = $dispatcher->withAddedMiddleware($resolved);
        }

        $this->loop = $app->getLoop();
        $this->client = new ApiTestClient($dispatcher, $this->loop);

        return $app;
    }

    private function newClient(): ApiTestClient
    {
        if ($this->app === null || $this->loop === null) {
            throw new RuntimeException('Application is not booted.');
        }

        $router = $this->app->get(Router::class);

        if (!$router instanceof Router) {
            throw new RuntimeException('Router service is invalid.');
        }

        $dispatcher = new MiddlewareDispatcher($router);
        $middleware = $this->app->config('http.middleware', []);

        if (!is_array($middleware)) {
            throw new RuntimeException("Configuration 'http.middleware' must be an array.");
        }

        foreach ($middleware as $id) {
            if (!is_string($id)) {
                throw new RuntimeException('HTTP middleware entries must be strings.');
            }

            $resolved = $this->app->get($id);

            if (!$resolved instanceof MiddlewareInterface) {
                throw new RuntimeException(sprintf('Middleware "%s" must implement MiddlewareInterface.', $id));
            }

            $dispatcher = $dispatcher->withAddedMiddleware($resolved);
        }

        return new ApiTestClient($dispatcher, $this->loop);
    }

    private function client(): ApiTestClient
    {
        if ($this->client === null) {
            throw new RuntimeException('HTTP client is not initialized.');
        }

        return $this->client;
    }

    private function app(): Application
    {
        if ($this->app === null) {
            throw new RuntimeException('Application is not booted.');
        }

        return $this->app;
    }

    private function memoryTransport(): MemoryTransport
    {
        $transport = $this->app()->get(MemoryTransport::class);

        if (!$transport instanceof MemoryTransport) {
            throw new RuntimeException('MemoryTransport service is invalid.');
        }

        return $transport;
    }

    private function lastMailToken(): string
    {
        $transport = $this->memoryTransport();
        $message = $transport->last();

        if ($message === null) {
            throw new RuntimeException('No emails were sent.');
        }

        $haystack = (string) ($message->textBody ?? '');

        if (preg_match('/token=([A-Za-z0-9_\-]+)/', $haystack, $matches) === 1) {
            return $matches[1];
        }

        if (preg_match('/Token:\s*([A-Za-z0-9_\-]+)/', $haystack, $matches) === 1) {
            return $matches[1];
        }

        throw new RuntimeException('Unable to extract token from email body.');
    }

    private function tearDownApp(): void
    {
        if ($this->app !== null) {
            try {
                $this->app->shutdown();
            } catch (Throwable) {
            }
        }

        $this->app = null;
        $this->client = null;
        $this->loop = null;

        foreach ($this->previousEnv as $key => $value) {
            if ($value === false) {
                putenv($key);
            } else {
                putenv($key . '=' . $value);
            }
        }

        $this->previousEnv = [];

        if ($this->databasePath !== null) {
            foreach (['', '-wal', '-shm', '-journal'] as $suffix) {
                $file = $this->databasePath . $suffix;

                if (is_file($file)) {
                    @unlink($file);
                }
            }
        }

        if ($this->sessionDirectory !== null) {
            $this->removePath($this->sessionDirectory);
        }

        $this->databasePath = null;
        $this->sessionDirectory = null;
        Loop::reset();
    }

    private function removePath(string $path): void
    {
        if (is_file($path) || is_link($path)) {
            @unlink($path);

            return;
        }

        if (!is_dir($path)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        /** @var \SplFileInfo $item */
        foreach ($iterator as $item) {
            if ($item->isDir() && !$item->isLink()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }

        @rmdir($path);
    }
}
