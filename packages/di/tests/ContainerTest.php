<?php

declare(strict_types=1);

namespace Renesans\DI\Tests;

require_once __DIR__ . '/Fixtures/autoload.php';
require_once __DIR__ . '/ContainerTestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Psr\Container\ContainerInterface;
use Renesans\DI\Container;
use Renesans\DI\Exception\NotFoundException;
use Renesans\DI\Exception\UnresolvableParameterException;
use Renesans\DI\Lifetime;
use Renesans\DI\Tests\Fixtures\AbstractService;
use Renesans\DI\Tests\Fixtures\AttributeScoped;
use Renesans\DI\Tests\Fixtures\AttributeSingleton;
use Renesans\DI\Tests\Fixtures\AttributeTransient;
use Renesans\DI\Tests\Fixtures\CountableInterface;
use Renesans\DI\Tests\Fixtures\IntersectionDefaultService;
use Renesans\DI\Tests\Fixtures\IntersectionService;
use Renesans\DI\Tests\Fixtures\InvokableFactory;
use Renesans\DI\Tests\Fixtures\Logger;
use Renesans\DI\Tests\Fixtures\LoggerInterface;
use Renesans\DI\Tests\Fixtures\PromotedService;
use Renesans\DI\Tests\Fixtures\ServiceWithBuiltin;
use Renesans\DI\Tests\Fixtures\ServiceWithDefaults;
use Renesans\DI\Tests\Fixtures\ServiceWithDeps;
use Renesans\DI\Tests\Fixtures\ServiceWithInjectBuiltinDefault;
use Renesans\DI\Tests\Fixtures\ServiceWithInjectId;
use Renesans\DI\Tests\Fixtures\ServiceWithInjectType;
use Renesans\DI\Tests\Fixtures\ServiceWithVariadic;
use Renesans\DI\Tests\Fixtures\SimpleService;
use Renesans\DI\Tests\Fixtures\UnboundInterface;
use Renesans\DI\Tests\Fixtures\UnionBuiltinDefault;
use Renesans\DI\Tests\Fixtures\UnionDefaultService;
use Renesans\DI\Tests\Fixtures\UnionFailService;
use Renesans\DI\Tests\Fixtures\UnionService;

final class ContainerTest extends ContainerTestCase
{
    #[Test]
    public function itRegistersValuesAndLifetimes(): void
    {
        $container = new Container();
        $container->value('answer', 42);
        $container->singleton('logger', Logger::class);
        $container->transient('simple', SimpleService::class);

        self::assertSame(42, $container->get('answer'));
        self::assertSame($container->get('logger'), $container->get('logger'));
        self::assertNotSame($container->get('simple'), $container->get('simple'));
        self::assertInstanceOf(ContainerInterface::class, $container);
    }

    #[Test]
    public function itStoresNullValues(): void
    {
        $container = new Container();
        $container->value('nothing', null);

        self::assertTrue($container->has('nothing'));
        self::assertNull($container->get('nothing'));
    }

    #[Test]
    public function itAutowiresNestedDependencies(): void
    {
        $container = new Container();
        $container->singleton(LoggerInterface::class, Logger::class);

        $service = $container->get(ServiceWithDeps::class);

        self::assertInstanceOf(ServiceWithDeps::class, $service);
        self::assertInstanceOf(Logger::class, $service->logger);
        self::assertInstanceOf(SimpleService::class, $service->simple);
        self::assertSame($container->get(LoggerInterface::class), $service->logger);
    }

    #[Test]
    public function itAutowiresDefaultsNullableAndPromotedProperties(): void
    {
        $container = new Container();

        $defaults = $container->get(ServiceWithDefaults::class);
        self::assertNull($defaults->logger);
        self::assertSame(5, $defaults->count);
        self::assertSame('default', $defaults->name);

        $container->singleton(LoggerInterface::class, Logger::class);
        $promoted = $container->get(PromotedService::class);
        self::assertSame(8080, $promoted->port);
        self::assertSame($container->get(LoggerInterface::class), $promoted->logger);
    }

    #[Test]
    public function itAutowiresInjectAttributes(): void
    {
        $container = new Container();
        $custom = new Logger();
        $container->value('custom.logger', $custom);

        $byId = $container->get(ServiceWithInjectId::class);
        self::assertSame($custom, $byId->logger);
        self::assertInstanceOf(SimpleService::class, $byId->simple);

        $container->singleton(LoggerInterface::class, Logger::class);
        $byType = $container->get(ServiceWithInjectType::class);
        self::assertSame($container->get(LoggerInterface::class), $byType->logger);

        $builtinDefault = $container->get(ServiceWithInjectBuiltinDefault::class);
        self::assertSame(42, $builtinDefault->value);
    }

    #[Test]
    public function itReturnsEmptyArrayForVariadicParameters(): void
    {
        $container = new Container();
        $service = $container->get(ServiceWithVariadic::class);

        self::assertSame([], $service->loggers);
    }

    #[Test]
    public function itUsesLifetimeAttributesForAutowiring(): void
    {
        $container = new Container();

        self::assertSame($container->get(AttributeSingleton::class), $container->get(AttributeSingleton::class));
        self::assertNotSame($container->get(AttributeTransient::class), $container->get(AttributeTransient::class));
        self::assertSame($container->get(AttributeScoped::class), $container->get(AttributeScoped::class));

        $container->transient(AttributeSingleton::class);
        self::assertNotSame($container->get(AttributeSingleton::class), $container->get(AttributeSingleton::class));
    }

    #[Test]
    public function itOverridesPreviousRegistrationAndCaches(): void
    {
        $container = new Container();
        $container->singleton('logger', Logger::class);
        $first = $container->get('logger');

        $replacement = new Logger();
        $container->singleton('logger', static fn (): Logger => $replacement);

        self::assertNotSame($first, $container->get('logger'));
        self::assertSame($replacement, $container->get('logger'));
    }

    #[Test]
    public function itSupportsBindAliasFactoryAndRegister(): void
    {
        $container = new Container();
        $container->bind(LoggerInterface::class, Logger::class, Lifetime::Singleton);

        $logger = $container->get(LoggerInterface::class);
        self::assertInstanceOf(Logger::class, $logger);
        self::assertSame($logger, $container->get(LoggerInterface::class));
        self::assertSame($logger, $container->get(Logger::class));

        $container->alias('app.logger', LoggerInterface::class);
        self::assertSame($logger, $container->get('app.logger'));
        self::assertTrue($container->has('app.logger'));

        $container->bind(SimpleService::class, SimpleService::class, Lifetime::Singleton);
        self::assertSame($container->get(SimpleService::class), $container->get(SimpleService::class));

        $container->register('registered.simple', Lifetime::Singleton, SimpleService::class);
        self::assertSame($container->get('registered.simple'), $container->get('registered.simple'));

        $container->register('factory.simple', Lifetime::Transient, SimpleService::class);
        self::assertInstanceOf(SimpleService::class, $container->get('factory.simple'));

        $container->factory('invokable.factory', new InvokableFactory($logger), Lifetime::Singleton);
        self::assertSame('invokable:10', $container->get('invokable.factory'));
    }

    #[Test]
    public function itAutowiresFactoryParametersAndFlattensClosures(): void
    {
        $container = new Container();
        $logger = new Logger();
        $container->value(LoggerInterface::class, $logger);

        $calls = 0;
        $container->factory('product', static function (LoggerInterface $dep) use (&$calls): string {
            $calls++;

            return 'built:' . ($dep instanceof Logger ? 'logger' : 'other');
        }, Lifetime::Singleton);

        $first = $container->get('product');
        $second = $container->get('product');
        self::assertSame('built:logger', $first);
        self::assertSame('built:logger', $second);
        self::assertSame(1, $calls);
    }

    #[Test]
    public function itResolvesUnionsAndIntersections(): void
    {
        $container = new Container();

        $union = $container->get(UnionService::class);
        self::assertInstanceOf(SimpleService::class, $union->dependency);

        $unionDefault = $container->get(UnionDefaultService::class);
        self::assertNull($unionDefault->dependency);

        $builtinDefault = $container->get(UnionBuiltinDefault::class);
        self::assertSame('fallback', $builtinDefault->value);

        $intersectionDefault = $container->get(IntersectionDefaultService::class);
        self::assertNull($intersectionDefault->dependency);

        $this->expectException(UnresolvableParameterException::class);
        $container->get(IntersectionService::class);
    }

    #[Test]
    public function itThrowsForUnresolvableUnion(): void
    {
        $container = new Container();

        $this->expectException(UnresolvableParameterException::class);
        $container->get(UnionFailService::class);
    }

    #[Test]
    public function itReportsHasForRegisteredAndAutowirableIds(): void
    {
        $container = new Container();
        $container->value('value', 1);
        $container->alias('value.alias', 'value');

        self::assertTrue($container->has('value'));
        self::assertTrue($container->has('value.alias'));
        self::assertTrue($container->has(SimpleService::class));
        self::assertTrue($container->has(Logger::class));
        self::assertFalse($container->has(UnboundInterface::class));
        self::assertFalse($container->has(CountableInterface::class));
        self::assertFalse($container->has('missing.service'));
        self::assertFalse($container->has('Renesans\\DI\\Tests\\Fixtures\\DoesNotExist'));
    }

    #[Test]
    public function itDistinguishesExplicitlyRegisteredServicesFromAutowirableClasses(): void
    {
        $container = new Container();
        $container->value('value', 1);
        $container->singleton('singleton', Logger::class);
        $container->transient('transient', SimpleService::class);
        $container->alias('value.alias', 'value');
        $container->alias('autowire.alias', SimpleService::class);
        $container->alias('cycle.a', 'cycle.b');
        $container->alias('cycle.b', 'cycle.a');

        self::assertTrue($container->isRegistered('value'));
        self::assertTrue($container->isRegistered('value.alias'));
        self::assertTrue($container->isRegistered('singleton'));
        self::assertTrue($container->isRegistered('transient'));
        self::assertTrue($container->hasDefinition('value'));
        self::assertTrue($container->has(SimpleService::class));
        self::assertFalse($container->isRegistered(SimpleService::class));
        self::assertFalse($container->isRegistered(Logger::class));
        self::assertFalse($container->isRegistered('autowire.alias'));
        self::assertFalse($container->isRegistered('missing.service'));
        self::assertFalse($container->isRegistered('cycle.a'));
        self::assertFalse($container->has('cycle.a'));
    }

    #[Test]
    public function itThrowsNotFoundForMissingAndUninstantiableServices(): void
    {
        $container = new Container();

        foreach ([
            UnboundInterface::class,
            CountableInterface::class,
            AbstractService::class,
            'missing.service',
            'Renesans\\DI\\Tests\\Fixtures\\DoesNotExist',
        ] as $id) {
            try {
                $container->get($id);
                self::fail("Expected NotFoundException for $id");
            } catch (NotFoundException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
    }

    #[Test]
    public function itThrowsForUnresolvableBuiltinAndInject(): void
    {
        $container = new Container();

        try {
            $container->get(ServiceWithBuiltin::class);
            self::fail('Expected UnresolvableParameterException');
        } catch (UnresolvableParameterException $exception) {
            self::assertStringContainsString('number', $exception->getMessage());
            self::assertStringContainsString(ServiceWithBuiltin::class, $exception->getMessage());
        }

        $container->value('custom.logger', new Logger());
        try {
            $container->get(\Renesans\DI\Tests\Fixtures\ServiceWithMissingInjectId::class);
            self::fail('Expected NotFoundException');
        } catch (NotFoundException $exception) {
            self::assertStringContainsString('missing.logger', $exception->getMessage());
        }
    }

    #[Test]
    public function itResolvesInvokableFactoryClosureWithBuiltinDefault(): void
    {
        $container = new Container();
        $logger = new Logger();
        $container->value(LoggerInterface::class, $logger);

        $container->factory('closure.product', static function (LoggerInterface $logger, int $amount = 3): string {
            return 'amount:' . $amount;
        });

        self::assertSame('amount:3', $container->get('closure.product'));
    }
}
