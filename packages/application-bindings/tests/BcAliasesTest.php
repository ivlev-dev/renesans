<?php

declare(strict_types=1);

namespace Renesans\Bindings\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Application\ServiceProviderInterface;
use Renesans\Bindings\Security\SecurityServiceProvider;

final class BcAliasesTest extends TestCase
{
    /**
     * @var array<string, string>
     */
    private const array ALIASES = [
        'Renesans\\Cache\\CacheServiceProvider' => 'Renesans\\Bindings\\Cache\\CacheServiceProvider',
        'Renesans\\Csrf\\CsrfServiceProvider' => 'Renesans\\Bindings\\Csrf\\CsrfServiceProvider',
        'Renesans\\Events\\EventServiceProvider' => 'Renesans\\Bindings\\Events\\EventServiceProvider',
        'Renesans\\Features\\FeaturesServiceProvider' => 'Renesans\\Bindings\\Features\\FeaturesServiceProvider',
        'Renesans\\Filesystem\\FilesystemServiceProvider' => 'Renesans\\Bindings\\Filesystem\\FilesystemServiceProvider',
        'Renesans\\Logger\\LoggerServiceProvider' => 'Renesans\\Bindings\\Logger\\LoggerServiceProvider',
        'Renesans\\Mailer\\MailerServiceProvider' => 'Renesans\\Bindings\\Mailer\\MailerServiceProvider',
        'Renesans\\Migrations\\MigrationServiceProvider' => 'Renesans\\Bindings\\Migrations\\MigrationServiceProvider',
        'Renesans\\Observability\\ObservabilityServiceProvider' => 'Renesans\\Bindings\\Observability\\ObservabilityServiceProvider',
        'Renesans\\Orm\\OrmServiceProvider' => 'Renesans\\Bindings\\Orm\\OrmServiceProvider',
        'Renesans\\Orm\\Provider\\OrmServiceProvider' => 'Renesans\\Bindings\\Orm\\Provider\\OrmServiceProvider',
        'Renesans\\Queue\\QueueServiceProvider' => 'Renesans\\Bindings\\Queue\\QueueServiceProvider',
        'Renesans\\RateLimit\\RateLimitServiceProvider' => 'Renesans\\Bindings\\RateLimit\\RateLimitServiceProvider',
        'Renesans\\Scheduler\\SchedulerServiceProvider' => 'Renesans\\Bindings\\Scheduler\\SchedulerServiceProvider',
        'Renesans\\Security\\SecurityServiceProvider' => 'Renesans\\Bindings\\Security\\SecurityServiceProvider',
        'Renesans\\Session\\SessionServiceProvider' => 'Renesans\\Bindings\\Session\\SessionServiceProvider',
        'Renesans\\Webhooks\\WebhooksServiceProvider' => 'Renesans\\Bindings\\Webhooks\\WebhooksServiceProvider',
        'Renesans\\WebSocket\\WebSocketServiceProvider' => 'Renesans\\Bindings\\WebSocket\\WebSocketServiceProvider',
    ];

    #[Test]
    public function legacyServiceProviderFqcnsRemainAvailable(): void
    {
        foreach (self::ALIASES as $legacy => $current) {
            self::assertTrue(class_exists($legacy), 'Legacy provider missing: ' . $legacy);
            self::assertTrue(class_exists($current), 'Current provider missing: ' . $current);
            self::assertTrue(self::isAliasOf($legacy, $current), $legacy . ' must alias ' . $current);
            self::assertTrue(self::isAliasOf($legacy, ServiceProviderInterface::class));
        }

        $legacy = new \Renesans\Security\SecurityServiceProvider();
        self::assertInstanceOf(SecurityServiceProvider::class, $legacy);
        self::assertInstanceOf(\Renesans\Security\SecurityServiceProvider::class, new SecurityServiceProvider());
    }

    private static function isAliasOf(string $legacy, string $current): bool
    {
        return is_a($legacy, $current, true);
    }
}
