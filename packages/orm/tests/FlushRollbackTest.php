<?php

declare(strict_types=1);

namespace Renesans\Orm\Tests;

require_once __DIR__ . '/TestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Orm\Tests\Fixtures\Post;
use Renesans\Orm\Tests\Fixtures\Profile;
use Renesans\Orm\Tests\Fixtures\Tag;
use Renesans\Orm\Tests\Fixtures\User;

final class FlushRollbackTest extends TestCase
{
    #[Test]
    public function itRestoresNewEntitiesAfterFailedInsertFlush(): void
    {
        $this->runCoroutine(function (): void {
            $conn = $this->sqliteConnection();
            $em = $this->createManager([User::class, Profile::class], $conn);
            $first = new User('First', 20);
            $failed = new User('Fail', 21);
            $em->persist($first);
            $em->persist($failed);
            $conn->execute(
                "CREATE TRIGGER fail_user_insert BEFORE INSERT ON users WHEN NEW.name = 'Fail' "
                . "BEGIN SELECT RAISE(ABORT, 'insert failed'); END",
            );

            try {
                $em->flush();
                self::fail('Expected insert failure');
            } catch (\Throwable) {
            }

            self::assertNull($first->getId());
            self::assertNull($failed->getId());
            $conn->execute('DROP TRIGGER fail_user_insert');
            $em->flush();
            self::assertNotNull($first->getId());
            self::assertNotNull($failed->getId());
            self::assertSame(2, (int) $conn->query('SELECT COUNT(*) FROM users')->scalar());
        });
    }

    #[Test]
    public function itRestoresSnapshotsAfterFailedUpdateFlushAndRetries(): void
    {
        $this->runCoroutine(function (): void {
            $conn = $this->sqliteConnection();
            $em = $this->createManager([User::class, Profile::class], $conn);
            $first = new User('One', 20);
            $second = new User('Two', 21);
            $em->persist($first);
            $em->persist($second);
            $em->flush();
            $em->clear();

            $users = $em->findBy(User::class, [], ['id' => 'ASC']);
            self::assertCount(2, $users);
            self::assertInstanceOf(User::class, $users[0]);
            self::assertInstanceOf(User::class, $users[1]);
            $users[0]->setName('One updated');
            $users[1]->setName('Two updated');
            $conn->execute(
                "CREATE TRIGGER fail_user_update BEFORE UPDATE ON users WHEN NEW.id = 2 "
                . "BEGIN SELECT RAISE(ABORT, 'update failed'); END",
            );

            try {
                $em->flush();
                self::fail('Expected update failure');
            } catch (\Throwable) {
            }

            self::assertSame('One updated', $users[0]->getName());
            self::assertSame('Two updated', $users[1]->getName());
            $conn->execute('DROP TRIGGER fail_user_update');
            $em->flush();
            $em->clear();
            $reloaded = $em->findBy(User::class, [], ['id' => 'ASC']);
            self::assertCount(2, $reloaded);
            self::assertInstanceOf(User::class, $reloaded[0]);
            self::assertInstanceOf(User::class, $reloaded[1]);
            self::assertSame('One updated', $reloaded[0]->getName());
            self::assertSame('Two updated', $reloaded[1]->getName());
        });
    }

    #[Test]
    public function itRestoresScheduledDeletesAfterFailedDeleteFlushAndRetries(): void
    {
        $this->runCoroutine(function (): void {
            $conn = $this->sqliteConnection();
            $em = $this->createManager([User::class, Profile::class], $conn);
            $first = new User('One', 20);
            $second = new User('Two', 21);
            $em->persist($first);
            $em->persist($second);
            $em->flush();
            $em->clear();

            $users = $em->findBy(User::class, [], ['id' => 'ASC']);
            self::assertCount(2, $users);
            self::assertInstanceOf(User::class, $users[0]);
            self::assertInstanceOf(User::class, $users[1]);
            $em->remove($users[0]);
            $em->remove($users[1]);
            $conn->execute(
                "CREATE TRIGGER fail_user_delete BEFORE DELETE ON users WHEN OLD.id = 2 "
                . "BEGIN SELECT RAISE(ABORT, 'delete failed'); END",
            );

            try {
                $em->flush();
                self::fail('Expected delete failure');
            } catch (\Throwable) {
            }

            $conn->execute('DROP TRIGGER fail_user_delete');
            $em->flush();
            self::assertSame(0, (int) $conn->query('SELECT COUNT(*) FROM users')->scalar());
        });
    }

    #[Test]
    public function itKeepsManyToManyPendingChangesAfterFailedFlush(): void
    {
        $this->runCoroutine(function (): void {
            $conn = $this->sqliteConnection();
            $em = $this->createManager([User::class, Profile::class, Post::class, Tag::class], $conn);
            $owner = new User('Owner', 30);
            $tag = new Tag('tag');
            $doomed = new User('Doomed', 40);
            $em->persist($owner);
            $em->persist($tag);
            $em->persist($doomed);
            $em->flush();
            $ownerId = $owner->getId();
            $doomedId = $doomed->getId();
            self::assertNotNull($ownerId);
            self::assertNotNull($doomedId);
            $em->clear();

            $loadedOwner = $em->find(User::class, $ownerId);
            $loadedTag = $em->find(Tag::class, $tag->getId());
            $loadedDoomed = $em->find(User::class, $doomedId);
            self::assertInstanceOf(User::class, $loadedOwner);
            self::assertInstanceOf(Tag::class, $loadedTag);
            self::assertInstanceOf(User::class, $loadedDoomed);
            $loadedOwner->getTags()->add($loadedTag);
            $em->remove($loadedDoomed);
            $conn->execute(
                "CREATE TRIGGER fail_owner_delete BEFORE DELETE ON users WHEN OLD.id = {$doomedId} "
                . "BEGIN SELECT RAISE(ABORT, 'delete failed'); END",
            );

            try {
                $em->flush();
                self::fail('Expected delete failure');
            } catch (\Throwable) {
            }

            self::assertSame(0, (int) $conn->query('SELECT COUNT(*) FROM users_tags')->scalar());
            $conn->execute('DROP TRIGGER fail_owner_delete');
            $em->flush();
            self::assertSame(1, (int) $conn->query('SELECT COUNT(*) FROM users_tags')->scalar());
            self::assertSame(0, (int) $conn->query('SELECT COUNT(*) FROM users WHERE id = ?', [$doomedId])->scalar());
        });
    }
}
