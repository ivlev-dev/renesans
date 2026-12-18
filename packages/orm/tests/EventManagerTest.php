<?php

declare(strict_types=1);

namespace Renesans\Orm\Tests;

require_once __DIR__ . '/TestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Orm\EntityManager;
use Renesans\Orm\EventManager;
use Renesans\Orm\Tests\Fixtures\Profile;
use Renesans\Orm\Tests\Fixtures\User;

final class EventManagerTest extends TestCase
{
    #[Test]
    public function itRegistersDispatchesAndRemovesListeners(): void
    {
        $events = new EventManager();
        $log = [];
        $first = static function (object $entity, ?EntityManager $em) use (&$log): void {
            $log[] = 'first:' . ($entity instanceof User ? $entity->getName() : 'unknown') . ':' . ($em === null ? 'null' : 'em');
        };
        $second = static function (object $entity) use (&$log): void {
            $log[] = 'second';
        };

        self::assertFalse($events->hasListeners(EventManager::PRE_PERSIST));
        $events->addEventListener(EventManager::PRE_PERSIST, $first);
        $events->addEventListener(EventManager::PRE_PERSIST, $second);
        self::assertTrue($events->hasListeners(EventManager::PRE_PERSIST));
        self::assertSame([EventManager::PRE_PERSIST], $events->getEvents());

        $user = new User('Alice', 30);
        $events->dispatch(EventManager::PRE_PERSIST, $user);
        self::assertSame(['first:Alice:null', 'second'], $log);

        $events->dispatch(EventManager::PRE_PERSIST, $user, new EntityManager(new \Renesans\Orm\Tests\Fixtures\FakeConnection()));
        self::assertSame(['first:Alice:null', 'second', 'first:Alice:em', 'second'], $log);

        $log = [];
        $events->removeEventListener(EventManager::PRE_PERSIST, $first);
        $events->dispatch(EventManager::PRE_PERSIST, $user);
        self::assertSame(['second'], $log);

        $events->clear();
        self::assertFalse($events->hasListeners(EventManager::PRE_PERSIST));
        self::assertSame([], $events->getEvents());
    }

    #[Test]
    public function itDispatchesLifecycleEventsInOrder(): void
    {
        $this->runCoroutine(function (): void {
            $events = new EventManager();
            $log = [];
            $emRef = null;

            foreach ([
                EventManager::PRE_FLUSH,
                EventManager::POST_FLUSH,
                EventManager::PRE_PERSIST,
                EventManager::POST_PERSIST,
                EventManager::PRE_UPDATE,
                EventManager::POST_UPDATE,
                EventManager::PRE_REMOVE,
                EventManager::POST_REMOVE,
                EventManager::POST_LOAD,
                EventManager::ON_CLEAR,
            ] as $event) {
                $events->addEventListener($event, static function (object $entity) use (&$log, $event, &$emRef): void {
                    $log[] = $event;
                });
            }

            $em = $this->createManager([User::class, Profile::class], null, $events);
            $emRef = $em;

            $user = new User('Alice', 30);
            $em->persist($user);
            $log = [];
            $em->flush();
            self::assertSame([
                EventManager::PRE_FLUSH,
                EventManager::PRE_PERSIST,
                EventManager::POST_PERSIST,
                EventManager::POST_FLUSH,
            ], $log);

            $log = [];
            $em->clear();
            self::assertSame([EventManager::ON_CLEAR], $log);

            $log = [];
            $loaded = $em->find(User::class, $user->getId());
            self::assertNotNull($loaded);
            self::assertSame([EventManager::POST_LOAD], $log);

            $log = [];
            $loaded->setAge(31);
            $em->flush();
            self::assertSame([
                EventManager::PRE_FLUSH,
                EventManager::PRE_UPDATE,
                EventManager::POST_UPDATE,
                EventManager::POST_FLUSH,
            ], $log);

            $log = [];
            $em->remove($loaded);
            $em->flush();
            self::assertSame([
                EventManager::PRE_FLUSH,
                EventManager::PRE_REMOVE,
                EventManager::POST_REMOVE,
                EventManager::POST_FLUSH,
            ], $log);
        });
    }
}
