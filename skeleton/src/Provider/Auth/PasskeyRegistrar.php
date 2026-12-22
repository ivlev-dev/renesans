<?php

declare(strict_types=1);

namespace App\Provider\Auth;

use App\Provider\ConfigHelper;
use InvalidArgumentException;
use Renesans\Application\Application;
use Renesans\Auth\AuthManager;
use Renesans\Auth\PasskeyLoginService;
use Renesans\Auth\UserProviderInterface;
use Renesans\DI\Container;
use Renesans\WebAuthn\ChallengeStoreInterface;
use Renesans\WebAuthn\CredentialStoreInterface;
use Renesans\WebAuthn\WebAuthnManager;
use Renesans\WebAuthn\WebAuthnOptions;

/**
 * Registers Passkey auth services in the application container.
 */
final class PasskeyRegistrar
{
    public function register(Application $app, Container $container): void
    {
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
                rpId: ConfigHelper::stringConfig($app, 'auth.webauthn.rp_id', 'localhost'),
                rpName: ConfigHelper::stringConfig($app, 'auth.webauthn.rp_name', 'Renesans'),
                allowedOrigins: $allowed,
                timeout: ConfigHelper::intConfig($app, 'auth.webauthn.timeout', 60000),
                challengeBytes: ConfigHelper::intConfig($app, 'auth.webauthn.challenge_bytes', 32),
                attestation: ConfigHelper::stringConfig($app, 'auth.webauthn.attestation', 'none'),
                userVerification: ConfigHelper::stringConfig($app, 'auth.webauthn.user_verification', 'preferred'),
                residentKey: ConfigHelper::stringConfig($app, 'auth.webauthn.resident_key', 'preferred'),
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
}
