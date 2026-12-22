<?php

declare(strict_types=1);

namespace App\Provider;

use App\Provider\Auth\AuthServiceRegistrar;
use App\Controller\Auth\ApiMeController;
use App\Controller\Auth\ApiTokenController;
use App\Controller\Auth\AuthController;
use App\Controller\Auth\CsrfController;
use App\Controller\Auth\EmailVerificationController;
use App\Controller\Auth\PasskeyController;
use App\Controller\Auth\PasswordResetController;
use App\Controller\Auth\TwoFactorController;
use App\Controller\HealthController;
use App\Health\DatabaseHealthCheck;
use App\Health\StorageHealthCheck;
use App\Http\Middleware\CsrfFailureHandler;
use App\Http\Middleware\RateLimitExceededHandler;
use App\Service\AccountMailer;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Application\Application;
use Renesans\Application\ServiceProviderInterface;
use Renesans\Database\ConnectionInterface;
use Renesans\Http\Router;
use Renesans\Mailer\Mailer;
use Renesans\Mailer\Transport\MemoryTransport;
use Renesans\Observability\Health\LivenessHandler;
use Renesans\Observability\Health\ReadinessHandler;

final class AppServiceProvider implements ServiceProviderInterface
{
    public function register(Application $app): void
    {
        $container = $app->getContainer();
        $tablePrefix = self::stringConfig($app, 'auth.table_prefix', 'app_');

        $container->singleton(Router::class, static function () use ($app): Router {
            $router = new Router();
            $router->get('/health', static fn (ServerRequestInterface $request): ResponseInterface => $app->get(HealthController::class)($request));
            $router->get('/health/live', static fn (ServerRequestInterface $request): ResponseInterface => $app->get(LivenessHandler::class)->handle($request));
            $router->get('/health/ready', static fn (ServerRequestInterface $request): ResponseInterface => $app->get(ReadinessHandler::class)->handle($request));

            $router->get('/auth/csrf', static fn (ServerRequestInterface $request): ResponseInterface => $app->get(CsrfController::class)($request));
            $router->post('/auth/register', static fn (ServerRequestInterface $request): ResponseInterface => $app->get(AuthController::class)->register($request));
            $router->post('/auth/login', static fn (ServerRequestInterface $request): ResponseInterface => $app->get(AuthController::class)->login($request));
            $router->post('/auth/two-factor/verify', static fn (ServerRequestInterface $request): ResponseInterface => $app->get(TwoFactorController::class)->verify($request));
            $router->post('/auth/logout', static fn (ServerRequestInterface $request): ResponseInterface => $app->get(AuthController::class)->logout($request));
            $router->get('/auth/me', static fn (ServerRequestInterface $request): ResponseInterface => $app->get(AuthController::class)->me($request));
            $router->post('/auth/forgot-password', static fn (ServerRequestInterface $request): ResponseInterface => $app->get(PasswordResetController::class)->forgot($request));
            $router->post('/auth/reset-password', static fn (ServerRequestInterface $request): ResponseInterface => $app->get(PasswordResetController::class)->reset($request));
            $router->post('/auth/verify-email', static fn (ServerRequestInterface $request): ResponseInterface => $app->get(EmailVerificationController::class)->verify($request));
            $router->post('/auth/2fa/enroll', static fn (ServerRequestInterface $request): ResponseInterface => $app->get(TwoFactorController::class)->enroll($request));
            $router->post('/auth/2fa/confirm', static fn (ServerRequestInterface $request): ResponseInterface => $app->get(TwoFactorController::class)->confirm($request));
            $router->post('/auth/2fa/disable', static fn (ServerRequestInterface $request): ResponseInterface => $app->get(TwoFactorController::class)->disable($request));
            $router->post('/auth/passkeys/register/options', static fn (ServerRequestInterface $request): ResponseInterface => $app->get(PasskeyController::class)->registerOptions($request));
            $router->post('/auth/passkeys/register/verify', static fn (ServerRequestInterface $request): ResponseInterface => $app->get(PasskeyController::class)->registerVerify($request));
            $router->post('/auth/passkeys/login/options', static fn (ServerRequestInterface $request): ResponseInterface => $app->get(PasskeyController::class)->loginOptions($request));
            $router->post('/auth/passkeys/login/verify', static fn (ServerRequestInterface $request): ResponseInterface => $app->get(PasskeyController::class)->loginVerify($request));
            $router->post('/api-tokens', static fn (ServerRequestInterface $request): ResponseInterface => $app->get(ApiTokenController::class)->store($request));
            $router->get('/api-tokens', static fn (ServerRequestInterface $request): ResponseInterface => $app->get(ApiTokenController::class)->index($request));
            $router->delete('/api-tokens/{id}', static fn (ServerRequestInterface $request): ResponseInterface => $app->get(ApiTokenController::class)->destroy($request));
            $router->get('/api/me', static fn (ServerRequestInterface $request): ResponseInterface => $app->get(ApiMeController::class)($request));

            return $router;
        });

        $this->registerMailSupport($app);
        $this->registerAuth($app, $tablePrefix);
        $this->registerHealth($app);
        $this->registerMiddlewareHandlers($app);
    }

    public function boot(Application $app): void
    {
    }

    private function registerMailSupport(Application $app): void
    {
        $container = $app->getContainer();

        // MailerServiceProvider resolves this singleton when mail.mailer=memory, so tests and
        // application code share one transport instance accessible by class name.
        $container->singleton(MemoryTransport::class, static fn (): MemoryTransport => new MemoryTransport());

        $container->singleton(AccountMailer::class, static function () use ($container): AccountMailer {
            $mailer = $container->get(Mailer::class);
            $application = $container->get(Application::class);

            if (!$mailer instanceof Mailer || !$application instanceof Application) {
                throw new InvalidArgumentException('Mailer services are invalid.');
            }

            return new AccountMailer($mailer, $application);
        });
    }

    private function registerAuth(Application $app, string $tablePrefix): void
    {
        (new AuthServiceRegistrar())->register($app, $app->getContainer(), $tablePrefix);
    }


    private function registerHealth(Application $app): void
    {
        $container = $app->getContainer();

        // Referenced by observability.health.checks and built by ObservabilityServiceProvider.
        $container->singleton(DatabaseHealthCheck::class, static function () use ($container): DatabaseHealthCheck {
            return new DatabaseHealthCheck(self::connection($container));
        });

        $container->singleton(StorageHealthCheck::class, static function () use ($app): StorageHealthCheck {
            return new StorageHealthCheck(self::sessionDirectory($app));
        });
    }

    private function registerMiddlewareHandlers(Application $app): void
    {
        $container = $app->getContainer();

        // Referenced from config/csrf.php and auth.rate_limits.on_exceeded so the framework
        // providers keep the skeleton's JSON error contracts without manual middleware wiring.
        $container->singleton(CsrfFailureHandler::class, static fn (): CsrfFailureHandler => new CsrfFailureHandler());
        $container->singleton(RateLimitExceededHandler::class, static fn (): RateLimitExceededHandler => new RateLimitExceededHandler());
    }

    private static function sessionDirectory(Application $app): string
    {
        $directory = self::stringConfig($app, 'session.directory', $app->basePath('storage/sessions'));

        if (!str_starts_with($directory, '/')) {
            $directory = $app->basePath($directory);
        }

        return $directory;
    }


    private static function connection(\Psr\Container\ContainerInterface $container): ConnectionInterface
    {
        return ConfigHelper::connection($container);
    }


    private static function stringConfig(Application $app, string $key, string $default): string
    {
        return ConfigHelper::stringConfig($app, $key, $default);
    }







    /**
     * @param array<array-key, mixed> $entry
     */
}
