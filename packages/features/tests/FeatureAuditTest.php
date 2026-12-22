<?php

declare(strict_types=1);

namespace Renesans\Features\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Features\Audit\CallableFeatureAuditLog;
use Renesans\Features\Audit\FeatureAuditEvent;
use Renesans\Features\Audit\FeatureAuditLogInterface;
use Renesans\Features\Audit\InMemoryFeatureAuditLog;
use Renesans\Features\FeatureFlag;
use Renesans\Features\FeatureManager;
use Renesans\Features\InMemoryFeatureStore;
use RuntimeException;

final class FeatureAuditTest extends TestCase
{
    #[Test]
    public function itBuildsSerializableAuditEventsAndValidatesFields(): void
    {
        $event = new FeatureAuditEvent(
            1700000000,
            FeatureAuditEvent::ACTION_CREATED,
            'checkout-v2',
            '   ',
            ['enabled' => true, 'rolloutPercentage' => 25, 'variants' => 1],
        );

        self::assertSame('system', $event->actor);
        self::assertSame([
            'timestamp' => 1700000000,
            'action' => 'feature.created',
            'flag' => 'checkout-v2',
            'actor' => 'system',
            'details' => [
                'enabled' => true,
                'rolloutPercentage' => 25,
                'variants' => 1,
            ],
        ], $event->toArray());

        $cases = [
            static fn () => new FeatureAuditEvent(-1, 'feature.created', 'alpha'),
            static fn () => new FeatureAuditEvent(1, '  ', 'alpha'),
            static fn () => new FeatureAuditEvent(1, "bad\0action", 'alpha'),
            static fn () => new FeatureAuditEvent(1, 'feature.created', '  '),
            static fn () => new FeatureAuditEvent(1, 'feature.created', "bad\0flag"),
            static fn () => new FeatureAuditEvent(1, 'feature.created', 'alpha', "bad\0actor"),
            static fn () => new FeatureAuditEvent(1, 'feature.created', 'alpha', 'system', ['' => 1]),
            static fn () => new FeatureAuditEvent(1, 'feature.created', 'alpha', 'system', [0 => 1]),
            static fn () => new FeatureAuditEvent(1, 'feature.created', 'alpha', 'system', ['object' => new \stdClass()]),
            static fn () => new FeatureAuditEvent(1, 'feature.created', 'alpha', 'system', ['text' => "bad\0"]),
        ];

        foreach ($cases as $case) {
            try {
                $case();
                self::fail('Expected invalid audit event data to fail');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function itStoresEventsInMemoryAndInvokesCallableLogs(): void
    {
        $log = new InMemoryFeatureAuditLog();
        $event = new FeatureAuditEvent(10, FeatureAuditEvent::ACTION_CREATED, 'alpha');
        $log->record($event);

        self::assertSame([$event], $log->events());
        self::assertSame(1, $log->count());
        $log->clear();
        self::assertSame([], $log->events());
        self::assertSame(0, $log->count());

        $captured = [];
        $callableLog = new CallableFeatureAuditLog(static function (FeatureAuditEvent $event) use (&$captured): void {
            $captured[] = $event;
        });
        $callableLog->record($event);
        self::assertSame([$event], $captured);
    }

    #[Test]
    public function itAuditsManagerMutationsWithMinimalDataAndActorFallback(): void
    {
        $events = [];
        $sink = static function (FeatureAuditEvent $event) use (&$events): void {
            $events[] = $event;
        };
        $manager = new FeatureManager(
            new InMemoryFeatureStore(),
            false,
            $sink,
            static fn (): int => 1700000100,
        );

        $flag = new FeatureFlag(
            'checkout-v2',
            true,
            'Secret description',
            25,
            ['a' => 100],
            ['alice@example.com'],
            ['bob@example.com'],
        );
        $manager->define($flag);

        self::assertCount(1, $events);
        self::assertSame(FeatureAuditEvent::ACTION_CREATED, $events[0]->action);
        self::assertSame('checkout-v2', $events[0]->flag);
        self::assertSame('system', $events[0]->actor);
        self::assertSame(1700000100, $events[0]->timestamp);
        self::assertSame([
            'enabled' => true,
            'rolloutPercentage' => 25,
            'variants' => 1,
            'allowList' => 1,
            'denyList' => 1,
        ], $events[0]->details);

        $serialized = json_encode($events[0]->toArray(), JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('alice@example.com', $serialized);
        self::assertStringNotContainsString('bob@example.com', $serialized);
        self::assertStringNotContainsString('Secret description', $serialized);

        $manager->set(new FeatureFlag('checkout-v2', false), '  admin  ');
        self::assertCount(2, $events);
        self::assertSame(FeatureAuditEvent::ACTION_UPDATED, $events[1]->action);
        self::assertSame('admin', $events[1]->actor);
        self::assertFalse($events[1]->details['enabled']);

        $manager->set(new FeatureFlag('checkout-v2', true), '   ');
        self::assertCount(3, $events);
        self::assertSame('system', $events[2]->actor);

        $manager->forget('checkout-v2', 'ops');
        self::assertCount(4, $events);
        self::assertSame(FeatureAuditEvent::ACTION_DELETED, $events[3]->action);
        self::assertSame('ops', $events[3]->actor);
        self::assertTrue($events[3]->details['enabled']);

        $manager->forget('missing');
        self::assertCount(4, $events);
    }

    #[Test]
    public function itAcceptsAuditLogsFactoryAndPropagatesSinkFailures(): void
    {
        $log = new InMemoryFeatureAuditLog();
        $manager = new FeatureManager(
            new InMemoryFeatureStore(),
            false,
            $log,
            static fn (): int => 5,
        );
        $manager->define(new FeatureFlag('alpha'));
        self::assertCount(1, $log->events());
        self::assertSame(5, $log->events()[0]->timestamp);

        $events = [];
        $factory = FeatureManager::inMemory(
            [],
            false,
            static function (FeatureAuditEvent $event) use (&$events): void {
                $events[] = $event;
            },
            static fn (): int => 9,
        );
        $factory->define(new FeatureFlag('beta'));
        self::assertCount(1, $events);
        self::assertSame(9, $events[0]->timestamp);

        $failing = new class () implements FeatureAuditLogInterface {
            public function record(FeatureAuditEvent $event): void
            {
                throw new RuntimeException('audit down');
            }
        };
        $store = new InMemoryFeatureStore();
        $manager = new FeatureManager($store, false, $failing);

        try {
            $manager->set(new FeatureFlag('gamma', false));
            self::fail('Audit sink failure must propagate');
        } catch (RuntimeException $error) {
            self::assertSame('audit down', $error->getMessage());
        }

        $stored = $store->get('gamma');
        self::assertNotNull($stored);
        self::assertFalse($stored->enabled);
    }
}
