<?php

declare(strict_types=1);

namespace App\Provider;

use App\Controller\Auth\ApiMeController;
use App\Controller\Auth\ApiTokenController;
use App\Controller\Auth\AuthController;
use App\Controller\Auth\CsrfController;
use App\Controller\Auth\EmailVerificationController;
use App\Controller\Auth\PasskeyController;
use App\Controller\Auth\PasswordResetController;
use App\Controller\Auth\TwoFactorController;
use App\Controller\HealthController;
use App\Entity\User;
use App\Http\Middleware\RequestIdMiddleware;
use App\Service\AccountMailer;
use DateTimeImmutable;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Renesans\Application\Application;
use Renesans\Application\ServiceProviderInterface;
use Renesans\Auth\ApiTokenGuard;
use Renesans\Auth\ApiTokenManager;
use Renesans\Auth\ApiTokenOptions;
use Renesans\Auth\ApiTokenStoreInterface;
use Renesans\Auth\AuthManager;
use Renesans\Auth\AuthMiddleware;
use Renesans\Auth\EmailVerificationManager;
use Renesans\Auth\EmailVerificationOptions;
use Renesans\Auth\EmailVerificationStoreInterface;
use Renesans\Auth\Gate;
use Renesans\Auth\PasskeyLoginService;
use Renesans\Auth\PasswordAuthenticator;
use Renesans\Auth\PasswordResetManager;
use Renesans\Auth\PasswordResetOptions;
use Renesans\Auth\PasswordResetStoreInterface;
use Renesans\Auth\RememberMeManager;
use Renesans\Auth\RememberMeOptions;
use Renesans\Auth\RememberTokenStoreInterface;
use Renesans\Auth\SessionGuard;
use Renesans\Auth\UserInterface;
use Renesans\Auth\UserProviderInterface;
use Renesans\AuthStorage\DatabaseApiTokenStore;
use Renesans\AuthStorage\DatabaseChallengeStore;
use Renesans\AuthStorage\DatabaseCredentialStore;
use Renesans\AuthStorage\DatabaseEmailVerificationStore;
use Renesans\AuthStorage\DatabasePasswordResetStore;
use Renesans\AuthStorage\DatabaseRecoveryCodeStore;
use Renesans\AuthStorage\DatabaseRememberTokenStore;
use Renesans\AuthStorage\DatabaseTimeStepStore;
use Renesans\AuthStorage\DatabaseTwoFactorStore;
use Renesans\Cookie\SameSite;
use Renesans\Csrf\CsrfMiddleware;
use Renesans\Csrf\CsrfOptions;
use Renesans\Database\ConnectionInterface;
use Renesans\Http\Message\Response;
use Renesans\Http\Router;
use Renesans\Mailer\Address;
use Renesans\Mailer\Mailer;
use Renesans\Mailer\Transport\LogTransport;
use Renesans\Mailer\Transport\MemoryTransport;
use Renesans\Mailer\Transport\SmtpEncryption;
use Renesans\Mailer\Transport\SmtpOptions;
use Renesans\Mailer\Transport\SmtpTransport;
use Renesans\Mailer\Transport\TransportInterface;
use Renesans\Orm\EntityManager;
use Renesans\Password\PasswordHasher;
use Renesans\Password\PasswordHasherOptions;
use Renesans\Password\PasswordPolicy;
use Renesans\RateLimit\ClientIpKeyResolver;
use Renesans\RateLimit\InMemoryRateLimitStore;
use Renesans\RateLimit\RateLimiter;
use Renesans\RateLimit\RateLimitMiddleware;
use Renesans\RateLimit\RateLimitMiddlewareOptions;
use Renesans\RateLimit\RateLimitResult;
use Renesans\RateLimit\RateLimitRule;
use Renesans\Session\FileSessionStore;
use Renesans\Session\SessionManager;
use Renesans\Session\SessionMiddleware;
use Renesans\Session\SessionOptions;
use Renesans\Session\SessionStoreInterface;
use Renesans\TwoFactor\RecoveryCodeManager;
use Renesans\TwoFactor\RecoveryCodeOptions;
use Renesans\TwoFactor\RecoveryCodeStoreInterface;
use Renesans\TwoFactor\SessionTwoFactorChallengeStore;
use Renesans\TwoFactor\TimeStepStoreInterface;
use Renesans\TwoFactor\TwoFactorChallengeManager;
use Renesans\TwoFactor\TwoFactorLoginService;
use Renesans\TwoFactor\TwoFactorManager;
use Renesans\TwoFactor\TwoFactorOptions;
use Renesans\TwoFactor\TwoFactorStoreInterface;
use Renesans\WebAuthn\ChallengeStoreInterface;
use Renesans\WebAuthn\CredentialStoreInterface;
use Renesans\WebAuthn\WebAuthnManager;
use Renesans\WebAuthn\WebAuthnOptions;

final class AppServiceProvider implements ServiceProviderInterface
{
    public function register(Application $app): void
    {
        $container = $app->getContainer();
        $tablePrefix = self::stringConfig($app, 'auth.table_prefix', 'app_');

        $container->singleton(Router::class, static function () use ($app): Router {
            $router = new Router();
            $router->get('/health', $app->get(HealthController::class));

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

        $this->registerSession($app);
        $this->registerMail($app);
        $this->registerAuth($app, $tablePrefix);
        $this->registerMiddleware($app);
    }

    public function boot(Application $app): void
    {
    }

    private function registerSession(Application $app): void
    {
        $container = $app->getContainer();

        $container->singleton(FileSessionStore::class, static function () use ($app): FileSessionStore {
            $directory = self::stringConfig($app, 'session.directory', $app->basePath('storage/sessions'));

            if (!str_starts_with($directory, '/')) {
                $directory = $app->basePath($directory);
            }

            return new FileSessionStore($directory);
        });
        $container->alias(SessionStoreInterface::class, FileSessionStore::class);

        $container->singleton(SessionOptions::class, static function () use ($app): SessionOptions {
            $sameSite = match (strtolower(self::stringConfig($app, 'session.same_site', 'lax'))) {
                'strict' => SameSite::Strict,
                'none' => SameSite::None,
                'lax' => SameSite::Lax,
                default => throw new InvalidArgumentException('Invalid session.same_site configuration.'),
            };

            $domain = $app->config('session.domain');
            $domain = is_string($domain) && $domain !== '' ? $domain : null;

            return new SessionOptions(
                cookieName: self::stringConfig($app, 'session.cookie_name', 'renesans_session'),
                cookieLifetime: self::intConfig($app, 'session.cookie_lifetime', 0),
                idleTimeout: self::intConfig($app, 'session.idle_timeout', 1800),
                absoluteTimeout: self::intConfig($app, 'session.absolute_timeout', 86400),
                secure: self::boolConfig($app, 'session.secure', false),
                httpOnly: self::boolConfig($app, 'session.http_only', true),
                sameSite: $sameSite,
                path: self::stringConfig($app, 'session.cookie_path', '/'),
                domain: $domain,
                gcProbability: self::intConfig($app, 'session.gc_probability', 2),
                idBytes: self::intConfig($app, 'session.id_bytes', 32),
            );
        });

        $container->singleton(SessionManager::class, static function () use ($container): SessionManager {
            $store = $container->get(SessionStoreInterface::class);
            $options = $container->get(SessionOptions::class);

            if (!$store instanceof SessionStoreInterface || !$options instanceof SessionOptions) {
                throw new InvalidArgumentException('Session services are not configured correctly.');
            }

            return new SessionManager($store, $options);
        });

        $container->singleton(SessionMiddleware::class, static function () use ($container): SessionMiddleware {
            $manager = $container->get(SessionManager::class);

            if (!$manager instanceof SessionManager) {
                throw new InvalidArgumentException('SessionManager service is invalid.');
            }

            return new SessionMiddleware($manager);
        });
    }

    private function registerMail(Application $app): void
    {
        $container = $app->getContainer();

        $container->singleton(MemoryTransport::class, static fn (): MemoryTransport => new MemoryTransport());

        $container->singleton(TransportInterface::class, static function () use ($app, $container): TransportInterface {
            $mailer = strtolower(self::stringConfig($app, 'mail.mailer', 'log'));

            return match ($mailer) {
                'log' => new LogTransport(
                    self::logger($container),
                    null,
                    null,
                    self::stringConfig($app, 'mail.log.level', 'info'),
                    self::nullableIntConfig($app, 'mail.log.max_body_bytes'),
                ),
                'memory' => $container->get(MemoryTransport::class),
                'smtp' => self::buildSmtpTransport($app),
                default => throw new InvalidArgumentException(sprintf('Unsupported mail.mailer "%s".', $mailer)),
            };
        });

        $container->singleton(Mailer::class, static function () use ($app, $container): Mailer {
            $transport = $container->get(TransportInterface::class);

            if (!$transport instanceof TransportInterface) {
                throw new InvalidArgumentException('Mail transport service is invalid.');
            }

            $fromAddress = self::stringConfig($app, 'mail.from.address', 'no-reply@example.com');
            $fromName = self::stringConfig($app, 'mail.from.name', '');

            return new Mailer($transport, new Address($fromAddress, $fromName !== '' ? $fromName : null));
        });

        $container->singleton(AccountMailer::class, static function () use ($container): AccountMailer {
            $mailer = $container->get(Mailer::class);
            $application = $container->get(Application::class);

            if (!$mailer instanceof Mailer || !$application instanceof Application) {
                throw new InvalidArgumentException('Mailer services are invalid.');
            }

            return new AccountMailer($mailer, $application);
        });
    }

    private static function buildSmtpTransport(Application $app): SmtpTransport
    {
        $encryptionName = strtolower(self::stringConfig($app, 'mail.smtp.encryption', 'none'));

        $encryption = match ($encryptionName) {
            'none', '' => SmtpEncryption::None,
            'starttls', 'tls_start' => SmtpEncryption::StartTls,
            'tls', 'smtps' => SmtpEncryption::Tls,
            default => throw new InvalidArgumentException(sprintf('Unsupported mail.smtp.encryption "%s".', $encryptionName)),
        };

        $username = self::nullableStringConfig($app, 'mail.smtp.username');
        $password = self::nullableStringConfig($app, 'mail.smtp.password');
        $heloDomain = self::nullableStringConfig($app, 'mail.smtp.helo_domain');

        return new SmtpTransport(new SmtpOptions(
            host: self::stringConfig($app, 'mail.smtp.host', '127.0.0.1'),
            port: self::intConfig($app, 'mail.smtp.port', 2525),
            encryption: $encryption,
            username: $username,
            password: $password,
            timeout: self::floatConfig($app, 'mail.smtp.timeout', 10.0),
            heloDomain: $heloDomain,
        ));
    }

    private function registerAuth(Application $app, string $tablePrefix): void
    {
        $container = $app->getContainer();

        $container->singleton(PasswordHasher::class, static function () use ($app): PasswordHasher {
            return new PasswordHasher(new PasswordHasherOptions(
                memoryCost: self::intConfig($app, 'auth.password.argon2_memory', 65536),
                timeCost: self::intConfig($app, 'auth.password.argon2_time', 4),
                threads: self::intConfig($app, 'auth.password.argon2_threads', 2),
            ));
        });

        $container->singleton(PasswordPolicy::class, static function () use ($app): PasswordPolicy {
            $maxLength = self::nullableIntConfig($app, 'auth.password.policy.max_length', 128);

            return new PasswordPolicy(
                minLength: self::intConfig($app, 'auth.password.policy.min_length', 8),
                maxLength: $maxLength,
                requireUppercase: self::boolConfig($app, 'auth.password.policy.require_uppercase', true),
                requireLowercase: self::boolConfig($app, 'auth.password.policy.require_lowercase', true),
                requireDigit: self::boolConfig($app, 'auth.password.policy.require_digit', true),
                requireSymbol: self::boolConfig($app, 'auth.password.policy.require_symbol', false),
                forbidWhitespace: self::boolConfig($app, 'auth.password.policy.forbid_whitespace', false),
            );
        });

        $container->singleton(OrmUserProvider::class, static function () use ($container): OrmUserProvider {
            $entityManager = $container->get(EntityManager::class);

            if (!$entityManager instanceof EntityManager) {
                throw new InvalidArgumentException('EntityManager service is invalid.');
            }

            return new OrmUserProvider($entityManager);
        });
        $container->alias(UserProviderInterface::class, OrmUserProvider::class);

        $container->singleton(Gate::class, static function (): Gate {
            $gate = new Gate();
            $gate->define('profile.view', static fn (UserInterface $user): bool => true);
            $gate->define('api-tokens.manage', static fn (UserInterface $user): bool => true);
            $gate->define('admin.access', static fn (UserInterface $user): bool => in_array('admin', $user->getRoles(), true));

            return $gate;
        });

        $container->singleton(RecoveryCodeOptions::class, static function () use ($app): RecoveryCodeOptions {
            return new RecoveryCodeOptions(
                count: self::intConfig($app, 'auth.two_factor.recovery_count', 10),
                length: self::intConfig($app, 'auth.two_factor.recovery_length', 10),
                segments: self::intConfig($app, 'auth.two_factor.recovery_segments', 2),
            );
        });

        $container->singleton(RecoveryCodeManager::class, static function () use ($container): RecoveryCodeManager {
            $hasher = $container->get(PasswordHasher::class);
            $options = $container->get(RecoveryCodeOptions::class);

            if (!$hasher instanceof PasswordHasher || !$options instanceof RecoveryCodeOptions) {
                throw new InvalidArgumentException('Recovery code services are invalid.');
            }

            return new RecoveryCodeManager($hasher, $options);
        });

        $container->singleton(DatabaseRememberTokenStore::class, static function () use ($container, $tablePrefix): DatabaseRememberTokenStore {
            return new DatabaseRememberTokenStore(self::connection($container), $tablePrefix);
        });
        $container->alias(RememberTokenStoreInterface::class, DatabaseRememberTokenStore::class);

        $container->singleton(DatabaseApiTokenStore::class, static function () use ($container, $tablePrefix): DatabaseApiTokenStore {
            return new DatabaseApiTokenStore(self::connection($container), $tablePrefix);
        });
        $container->alias(ApiTokenStoreInterface::class, DatabaseApiTokenStore::class);

        $container->singleton(DatabasePasswordResetStore::class, static function () use ($container, $tablePrefix): DatabasePasswordResetStore {
            return new DatabasePasswordResetStore(self::connection($container), $tablePrefix);
        });
        $container->alias(PasswordResetStoreInterface::class, DatabasePasswordResetStore::class);

        $container->singleton(DatabaseEmailVerificationStore::class, static function () use ($container, $tablePrefix): DatabaseEmailVerificationStore {
            return new DatabaseEmailVerificationStore(self::connection($container), $tablePrefix);
        });
        $container->alias(EmailVerificationStoreInterface::class, DatabaseEmailVerificationStore::class);

        $container->singleton(DatabaseTwoFactorStore::class, static function () use ($container, $tablePrefix): DatabaseTwoFactorStore {
            return new DatabaseTwoFactorStore(self::connection($container), $tablePrefix);
        });
        $container->alias(TwoFactorStoreInterface::class, DatabaseTwoFactorStore::class);

        $container->singleton(DatabaseRecoveryCodeStore::class, static function () use ($container, $tablePrefix): DatabaseRecoveryCodeStore {
            $manager = $container->get(RecoveryCodeManager::class);

            if (!$manager instanceof RecoveryCodeManager) {
                throw new InvalidArgumentException('RecoveryCodeManager service is invalid.');
            }

            return new DatabaseRecoveryCodeStore(self::connection($container), $manager, $tablePrefix);
        });
        $container->alias(RecoveryCodeStoreInterface::class, DatabaseRecoveryCodeStore::class);

        $container->singleton(DatabaseTimeStepStore::class, static function () use ($container, $tablePrefix): DatabaseTimeStepStore {
            return new DatabaseTimeStepStore(self::connection($container), $tablePrefix);
        });
        $container->alias(TimeStepStoreInterface::class, DatabaseTimeStepStore::class);

        $container->singleton(DatabaseChallengeStore::class, static function () use ($container, $tablePrefix): DatabaseChallengeStore {
            return new DatabaseChallengeStore(self::connection($container), $tablePrefix);
        });
        $container->alias(ChallengeStoreInterface::class, DatabaseChallengeStore::class);

        $container->singleton(DatabaseCredentialStore::class, static function () use ($container, $tablePrefix): DatabaseCredentialStore {
            return new DatabaseCredentialStore(self::connection($container), $tablePrefix);
        });
        $container->alias(CredentialStoreInterface::class, DatabaseCredentialStore::class);

        $container->singleton(RememberMeOptions::class, static function () use ($app): RememberMeOptions {
            $sameSite = match (strtolower(self::stringConfig($app, 'auth.remember.same_site', 'lax'))) {
                'strict' => SameSite::Strict,
                'none' => SameSite::None,
                'lax' => SameSite::Lax,
                default => throw new InvalidArgumentException('Invalid auth.remember.same_site configuration.'),
            };

            return new RememberMeOptions(
                cookieName: self::stringConfig($app, 'auth.remember.cookie_name', 'renesans_remember'),
                lifetime: self::intConfig($app, 'auth.remember.lifetime', 2592000),
                secure: self::boolConfig($app, 'auth.remember.secure', false),
                httpOnly: self::boolConfig($app, 'auth.remember.http_only', true),
                sameSite: $sameSite,
                path: self::stringConfig($app, 'auth.remember.path', '/'),
            );
        });

        $container->singleton(RememberMeManager::class, static function () use ($container): RememberMeManager {
            $store = $container->get(RememberTokenStoreInterface::class);
            $provider = $container->get(UserProviderInterface::class);
            $options = $container->get(RememberMeOptions::class);

            if (!$store instanceof RememberTokenStoreInterface
                || !$provider instanceof UserProviderInterface
                || !$options instanceof RememberMeOptions
            ) {
                throw new InvalidArgumentException('Remember-me services are invalid.');
            }

            return new RememberMeManager($store, $provider, $options);
        });

        $container->singleton(ApiTokenOptions::class, static function () use ($app): ApiTokenOptions {
            return new ApiTokenOptions(
                prefix: self::stringConfig($app, 'auth.api_tokens.prefix', 'rnsp_'),
                defaultTtl: self::nullableIntConfig($app, 'auth.api_tokens.default_ttl'),
            );
        });

        $container->singleton(ApiTokenManager::class, static function () use ($container): ApiTokenManager {
            $store = $container->get(ApiTokenStoreInterface::class);
            $options = $container->get(ApiTokenOptions::class);

            if (!$store instanceof ApiTokenStoreInterface || !$options instanceof ApiTokenOptions) {
                throw new InvalidArgumentException('API token services are invalid.');
            }

            return new ApiTokenManager($store, $options);
        });

        $container->singleton(ApiTokenGuard::class, static function () use ($container): ApiTokenGuard {
            $manager = $container->get(ApiTokenManager::class);
            $provider = $container->get(UserProviderInterface::class);

            if (!$manager instanceof ApiTokenManager || !$provider instanceof UserProviderInterface) {
                throw new InvalidArgumentException('API token guard services are invalid.');
            }

            return new ApiTokenGuard($manager, $provider);
        });

        $container->singleton(SessionGuard::class, static function () use ($app, $container): SessionGuard {
            $provider = $container->get(UserProviderInterface::class);

            if (!$provider instanceof UserProviderInterface) {
                throw new InvalidArgumentException('User provider service is invalid.');
            }

            return new SessionGuard($provider, self::stringConfig($app, 'auth.session_key', 'auth.user_id'));
        });

        $container->singleton(PasswordAuthenticator::class, static function () use ($container): PasswordAuthenticator {
            $provider = $container->get(UserProviderInterface::class);
            $hasher = $container->get(PasswordHasher::class);

            if (!$provider instanceof UserProviderInterface || !$hasher instanceof PasswordHasher) {
                throw new InvalidArgumentException('Password authenticator services are invalid.');
            }

            return new PasswordAuthenticator($provider, $hasher);
        });

        $container->singleton(AuthManager::class, static function () use ($container): AuthManager {
            $sessionGuard = $container->get(SessionGuard::class);
            $authenticator = $container->get(PasswordAuthenticator::class);
            $rememberMe = $container->get(RememberMeManager::class);
            $gate = $container->get(Gate::class);
            $apiTokenGuard = $container->get(ApiTokenGuard::class);

            if (!$sessionGuard instanceof SessionGuard
                || !$authenticator instanceof PasswordAuthenticator
                || !$rememberMe instanceof RememberMeManager
                || !$gate instanceof Gate
                || !$apiTokenGuard instanceof ApiTokenGuard
            ) {
                throw new InvalidArgumentException('Auth manager services are invalid.');
            }

            return new AuthManager(
                $sessionGuard,
                $authenticator,
                null,
                $rememberMe,
                $gate,
                $apiTokenGuard,
            );
        });

        $container->singleton(PasswordResetOptions::class, static function () use ($app): PasswordResetOptions {
            return new PasswordResetOptions(
                ttl: self::intConfig($app, 'auth.password_reset.ttl', 3600),
                tokenBytes: self::intConfig($app, 'auth.password_reset.token_bytes', 32),
            );
        });

        $container->singleton(PasswordResetManager::class, static function () use ($container): PasswordResetManager {
            $store = $container->get(PasswordResetStoreInterface::class);
            $provider = $container->get(UserProviderInterface::class);
            $hasher = $container->get(PasswordHasher::class);
            $policy = $container->get(PasswordPolicy::class);
            $options = $container->get(PasswordResetOptions::class);

            if (!$store instanceof PasswordResetStoreInterface
                || !$provider instanceof UserProviderInterface
                || !$hasher instanceof PasswordHasher
                || !$policy instanceof PasswordPolicy
                || !$options instanceof PasswordResetOptions
            ) {
                throw new InvalidArgumentException('Password reset services are invalid.');
            }

            return new PasswordResetManager($store, $provider, $hasher, $policy, $options);
        });

        $container->singleton(EmailVerificationOptions::class, static function () use ($app): EmailVerificationOptions {
            return new EmailVerificationOptions(
                ttl: self::intConfig($app, 'auth.email_verification.ttl', 86400),
                tokenBytes: self::intConfig($app, 'auth.email_verification.token_bytes', 32),
            );
        });

        $container->singleton(EmailVerificationManager::class, static function () use ($container): EmailVerificationManager {
            $store = $container->get(EmailVerificationStoreInterface::class);
            $provider = $container->get(UserProviderInterface::class);
            $options = $container->get(EmailVerificationOptions::class);
            $entityManager = $container->get(EntityManager::class);

            if (!$store instanceof EmailVerificationStoreInterface
                || !$provider instanceof UserProviderInterface
                || !$options instanceof EmailVerificationOptions
                || !$entityManager instanceof EntityManager
            ) {
                throw new InvalidArgumentException('Email verification services are invalid.');
            }

            return new EmailVerificationManager(
                $store,
                $provider,
                $options,
                null,
                static function (UserInterface $user) use ($entityManager): void {
                    if (!$user instanceof User) {
                        return;
                    }

                    if ($user->getEmailVerifiedAt() !== null) {
                        return;
                    }

                    $user->setEmailVerifiedAt(new DateTimeImmutable());
                    $entityManager->persist($user);
                    $entityManager->flush();
                },
            );
        });

        $container->singleton(TwoFactorOptions::class, static function () use ($app): TwoFactorOptions {
            return new TwoFactorOptions(
                issuer: self::stringConfig($app, 'auth.two_factor.issuer', 'Renesans'),
                digits: self::intConfig($app, 'auth.two_factor.digits', 6),
                period: self::intConfig($app, 'auth.two_factor.period', 30),
                window: self::intConfig($app, 'auth.two_factor.window', 1),
                recoveryCount: self::intConfig($app, 'auth.two_factor.recovery_count', 10),
                recoveryLength: self::intConfig($app, 'auth.two_factor.recovery_length', 10),
                recoverySegments: self::intConfig($app, 'auth.two_factor.recovery_segments', 2),
                challengeTtl: self::intConfig($app, 'auth.two_factor.challenge_ttl', 300),
                maxAttempts: self::intConfig($app, 'auth.two_factor.max_attempts', 5),
                secretBytes: self::intConfig($app, 'auth.two_factor.secret_bytes', 20),
            );
        });

        $container->singleton(TwoFactorManager::class, static function () use ($container): TwoFactorManager {
            $options = $container->get(TwoFactorOptions::class);
            $store = $container->get(TwoFactorStoreInterface::class);
            $recoveryStore = $container->get(RecoveryCodeStoreInterface::class);
            $hasher = $container->get(PasswordHasher::class);
            $timeStepStore = $container->get(TimeStepStoreInterface::class);

            if (!$options instanceof TwoFactorOptions
                || !$store instanceof TwoFactorStoreInterface
                || !$recoveryStore instanceof RecoveryCodeStoreInterface
                || !$hasher instanceof PasswordHasher
                || !$timeStepStore instanceof TimeStepStoreInterface
            ) {
                throw new InvalidArgumentException('Two-factor services are invalid.');
            }

            return TwoFactorManager::create($options, $store, $recoveryStore, $hasher, $timeStepStore);
        });

        $container->singleton(SessionTwoFactorChallengeStore::class, static fn (): SessionTwoFactorChallengeStore => new SessionTwoFactorChallengeStore());

        $container->singleton(TwoFactorChallengeManager::class, static function () use ($container): TwoFactorChallengeManager {
            $options = $container->get(TwoFactorOptions::class);
            $store = $container->get(SessionTwoFactorChallengeStore::class);

            if (!$options instanceof TwoFactorOptions || !$store instanceof SessionTwoFactorChallengeStore) {
                throw new InvalidArgumentException('Two-factor challenge services are invalid.');
            }

            return new TwoFactorChallengeManager($options, $store);
        });

        $container->singleton(TwoFactorLoginService::class, static function () use ($container): TwoFactorLoginService {
            $twoFactor = $container->get(TwoFactorManager::class);
            $challenges = $container->get(TwoFactorChallengeManager::class);
            $authenticator = $container->get(PasswordAuthenticator::class);
            $authManager = $container->get(AuthManager::class);

            if (!$twoFactor instanceof TwoFactorManager
                || !$challenges instanceof TwoFactorChallengeManager
                || !$authenticator instanceof PasswordAuthenticator
                || !$authManager instanceof AuthManager
            ) {
                throw new InvalidArgumentException('Two-factor login services are invalid.');
            }

            return new TwoFactorLoginService($twoFactor, $challenges, $authenticator, $authManager);
        });

        $container->singleton(WebAuthnOptions::class, static function () use ($app): WebAuthnOptions {
            $origins = $app->config('auth.webauthn.allowed_origins', ['http://localhost']);

            if (!is_array($origins)) {
                throw new InvalidArgumentException("Configuration 'auth.webauthn.allowed_origins' must be an array.");
            }

            $allowed = [];

            foreach ($origins as $origin) {
                if (!is_string($origin) || trim($origin) === '') {
                    throw new InvalidArgumentException("Configuration 'auth.webauthn.allowed_origins' must contain non-empty strings.");
                }

                $allowed[] = $origin;
            }

            return new WebAuthnOptions(
                rpId: self::stringConfig($app, 'auth.webauthn.rp_id', 'localhost'),
                rpName: self::stringConfig($app, 'auth.webauthn.rp_name', 'Renesans'),
                allowedOrigins: $allowed,
                timeout: self::intConfig($app, 'auth.webauthn.timeout', 60000),
                challengeBytes: self::intConfig($app, 'auth.webauthn.challenge_bytes', 32),
                attestation: self::stringConfig($app, 'auth.webauthn.attestation', 'none'),
                userVerification: self::stringConfig($app, 'auth.webauthn.user_verification', 'preferred'),
                residentKey: self::stringConfig($app, 'auth.webauthn.resident_key', 'preferred'),
            );
        });

        $container->singleton(WebAuthnManager::class, static function () use ($container): WebAuthnManager {
            $options = $container->get(WebAuthnOptions::class);
            $credentialStore = $container->get(CredentialStoreInterface::class);
            $challengeStore = $container->get(ChallengeStoreInterface::class);

            if (!$options instanceof WebAuthnOptions
                || !$credentialStore instanceof CredentialStoreInterface
                || !$challengeStore instanceof ChallengeStoreInterface
            ) {
                throw new InvalidArgumentException('WebAuthn services are invalid.');
            }

            return new WebAuthnManager($options, $credentialStore, $challengeStore);
        });

        $container->singleton(PasskeyLoginService::class, static function () use ($container): PasskeyLoginService {
            $webauthn = $container->get(WebAuthnManager::class);
            $provider = $container->get(UserProviderInterface::class);
            $authManager = $container->get(AuthManager::class);

            if (!$webauthn instanceof WebAuthnManager
                || !$provider instanceof UserProviderInterface
                || !$authManager instanceof AuthManager
            ) {
                throw new InvalidArgumentException('Passkey login services are invalid.');
            }

            return new PasskeyLoginService($webauthn, $provider, $authManager);
        });
    }

    private function registerMiddleware(Application $app): void
    {
        $container = $app->getContainer();

        $container->singleton(RequestIdMiddleware::class, static fn (): RequestIdMiddleware => new RequestIdMiddleware());

        $container->singleton(AuthMiddleware::class, static function () use ($container): AuthMiddleware {
            $manager = $container->get(AuthManager::class);

            if (!$manager instanceof AuthManager) {
                throw new InvalidArgumentException('AuthManager service is invalid.');
            }

            return new AuthMiddleware($manager);
        });

        $container->singleton(CsrfMiddleware::class, static function (): CsrfMiddleware {
            return new CsrfMiddleware(
                new CsrfOptions(),
                static function (ServerRequestInterface $request, ?string $providedToken, string $reason): ResponseInterface {
                    $body = json_encode(
                        ['error' => 'csrf_failed', 'message' => 'Invalid CSRF token', 'reason' => $reason],
                        JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
                    );

                    return new Response(403, ['Content-Type' => 'application/json; charset=utf-8'], $body);
                },
            );
        });

        $container->singleton(InMemoryRateLimitStore::class, static fn (): InMemoryRateLimitStore => new InMemoryRateLimitStore());

        $container->singleton(RateLimiter::class, static function () use ($container): RateLimiter {
            $store = $container->get(InMemoryRateLimitStore::class);

            if (!$store instanceof InMemoryRateLimitStore) {
                throw new InvalidArgumentException('Rate limit store is invalid.');
            }

            return new RateLimiter($store);
        });

        $container->singleton(RateLimitMiddleware::class, static function () use ($app, $container): RateLimitMiddleware {
            $limiter = $container->get(RateLimiter::class);

            if (!$limiter instanceof RateLimiter) {
                throw new InvalidArgumentException('RateLimiter service is invalid.');
            }

            $rules = [];
            $configured = $app->config('auth.rate_limits.rules', []);

            if (!is_array($configured)) {
                throw new InvalidArgumentException("Configuration 'auth.rate_limits.rules' must be an array.");
            }

            foreach ($configured as $entry) {
                if (!is_array($entry)) {
                    throw new InvalidArgumentException("Configuration 'auth.rate_limits.rules' items must be arrays.");
                }

                $method = strtoupper(self::arrayString($entry, 'method', 'POST'));
                $path = self::arrayString($entry, 'path', '');
                $key = self::arrayString($entry, 'key', strtolower($method . '-' . trim($path, '/')));

                if ($path === '') {
                    throw new InvalidArgumentException("Rate limit rule requires a non-empty path.");
                }

                $rules[$method . ' ' . $path] = new RateLimitRule(
                    key: $key,
                    maxAttempts: self::arrayInt($entry, 'max_attempts', 5),
                    decaySeconds: self::arrayInt($entry, 'decay_seconds', 60),
                );
            }

            $trustedProxies = $app->config('auth.rate_limits.trusted_proxies', []);
            $trustedProxies = is_array($trustedProxies) ? $trustedProxies : [];

            $ruleResolver = static function (ServerRequestInterface $request) use ($rules): ?RateLimitRule {
                $method = strtoupper($request->getMethod());
                $path = $request->getUri()->getPath();

                if ($path === '') {
                    $path = '/';
                }

                return $rules[$method . ' ' . $path] ?? null;
            };

            $onExceeded = static function (ServerRequestInterface $request, RateLimitResult $result): ResponseInterface {
                $body = json_encode(
                    ['error' => 'rate_limited', 'message' => 'Too Many Requests'],
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
                );

                return new Response(429, ['Content-Type' => 'application/json; charset=utf-8'], $body);
            };

            return new RateLimitMiddleware(
                $limiter,
                $ruleResolver,
                new ClientIpKeyResolver($trustedProxies),
                $onExceeded,
                new RateLimitMiddlewareOptions(keyPrefix: 'rate_limit:', onExceeded: $onExceeded),
            );
        });
    }

    private static function connection(\Psr\Container\ContainerInterface $container): ConnectionInterface
    {
        $connection = $container->get(ConnectionInterface::class);

        if (!$connection instanceof ConnectionInterface) {
            throw new InvalidArgumentException('Database ConnectionInterface service is invalid.');
        }

        return $connection;
    }

    private static function logger(\Psr\Container\ContainerInterface $container): LoggerInterface
    {
        $logger = $container->get(LoggerInterface::class);

        if (!$logger instanceof LoggerInterface) {
            throw new InvalidArgumentException('LoggerInterface service is invalid.');
        }

        return $logger;
    }

    private static function stringConfig(Application $app, string $key, string $default): string
    {
        $value = $app->config($key, $default);

        if (!is_string($value) || trim($value) === '') {
            throw new InvalidArgumentException(sprintf("Configuration '%s' must be a non-empty string.", $key));
        }

        return $value;
    }

    private static function nullableStringConfig(Application $app, string $key): ?string
    {
        $value = $app->config($key);

        if ($value === null) {
            return null;
        }

        if (!is_string($value)) {
            throw new InvalidArgumentException(sprintf("Configuration '%s' must be a string or null.", $key));
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    private static function intConfig(Application $app, string $key, int $default): int
    {
        $value = $app->config($key, $default);

        if (!is_int($value)) {
            throw new InvalidArgumentException(sprintf("Configuration '%s' must be an integer.", $key));
        }

        return $value;
    }

    private static function nullableIntConfig(Application $app, string $key, ?int $default = null): ?int
    {
        $value = $app->config($key, $default);

        if ($value === null) {
            return null;
        }

        if (!is_int($value)) {
            throw new InvalidArgumentException(sprintf("Configuration '%s' must be an integer or null.", $key));
        }

        return $value;
    }

    private static function floatConfig(Application $app, string $key, float $default): float
    {
        $value = $app->config($key, $default);

        if (!is_float($value) && !is_int($value)) {
            throw new InvalidArgumentException(sprintf("Configuration '%s' must be a number.", $key));
        }

        return (float) $value;
    }

    private static function boolConfig(Application $app, string $key, bool $default): bool
    {
        $value = $app->config($key, $default);

        if (!is_bool($value)) {
            throw new InvalidArgumentException(sprintf("Configuration '%s' must be a boolean.", $key));
        }

        return $value;
    }

    /**
     * @param array<array-key, mixed> $entry
     */
    private static function arrayString(array $entry, string $key, string $default): string
    {
        $value = $entry[$key] ?? $default;

        if (!is_string($value)) {
            throw new InvalidArgumentException(sprintf("Rate limit rule '%s' must be a string.", $key));
        }

        return $value;
    }

    /**
     * @param array<array-key, mixed> $entry
     */
    private static function arrayInt(array $entry, string $key, int $default): int
    {
        $value = $entry[$key] ?? $default;

        if (!is_int($value)) {
            throw new InvalidArgumentException(sprintf("Rate limit rule '%s' must be an integer.", $key));
        }

        return $value;
    }
}
