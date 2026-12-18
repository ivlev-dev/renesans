<?php

declare(strict_types=1);

namespace Renesans\Orm\Tests;

require_once __DIR__ . '/TestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Orm\EntityManager;
use Renesans\Orm\SchemaTool;
use Renesans\Orm\Tests\Fixtures\CompositeKey;
use Renesans\Orm\Tests\Fixtures\FakeConnection;
use Renesans\Orm\Tests\Fixtures\Post;
use Renesans\Orm\Tests\Fixtures\Profile;
use Renesans\Orm\Tests\Fixtures\Comment;
use Renesans\Orm\Tests\Fixtures\Tag;
use Renesans\Orm\Tests\Fixtures\User;

final class SchemaToolTest extends TestCase
{
    /**
     * @return list<string>
     */
    private function schemaClasses(): array
    {
        return [
            User::class,
            Post::class,
            Comment::class,
            Profile::class,
            Tag::class,
            CompositeKey::class,
        ];
    }

    #[Test]
    public function itGeneratesSqliteSchemaSql(): void
    {
        $em = new EntityManager(new FakeConnection('sqlite'));
        $tool = new SchemaTool($em, $this->schemaClasses());
        $create = $tool->getCreateSql();
        self::assertCount(8, $create);
        $sql = implode("\n", $create);

        self::assertStringContainsString('CREATE TABLE IF NOT EXISTS "users"', $sql);
        self::assertStringContainsString('"id" INTEGER PRIMARY KEY AUTOINCREMENT', $sql);
        self::assertStringContainsString('"name" VARCHAR(100) NOT NULL', $sql);
        self::assertStringContainsString('"email" VARCHAR(150)', $sql);
        self::assertStringContainsString('"active" BOOLEAN NOT NULL', $sql);
        self::assertStringContainsString('"meta" TEXT', $sql);
        self::assertStringContainsString('"created_at" TEXT', $sql);
        self::assertStringContainsString('"title" VARCHAR(200) NOT NULL', $sql);
        self::assertStringContainsString('"body" TEXT', $sql);
        self::assertStringContainsString('"author_id" INTEGER', $sql);
        self::assertStringContainsString('PRIMARY KEY ("tenant", "code")', $sql);
        self::assertStringContainsString('"users_tags"', $sql);
        self::assertStringContainsString('"posts_tags"', $sql);
        self::assertStringContainsString('PRIMARY KEY ("users_id", "tags_id")', $sql);
        self::assertStringContainsString('PRIMARY KEY ("posts_id", "tags_id")', $sql);

        $drop = $tool->getDropSql();
        self::assertCount(8, $drop);
        self::assertSame('DROP TABLE IF EXISTS "posts_tags"', $drop[0]);
        self::assertSame('DROP TABLE IF EXISTS "users_tags"', $drop[1]);
        self::assertSame('DROP TABLE IF EXISTS "composite_keys"', $drop[2]);
        self::assertSame('DROP TABLE IF EXISTS "users"', $drop[7]);
    }

    #[Test]
    public function itGeneratesPostgresSchemaSql(): void
    {
        $em = new EntityManager(new FakeConnection('pgsql'));
        $tool = new SchemaTool($em, $this->schemaClasses());
        $sql = implode("\n", $tool->getCreateSql());

        self::assertStringContainsString('CREATE TABLE IF NOT EXISTS "users"', $sql);
        self::assertStringContainsString('"id" SERIAL PRIMARY KEY', $sql);
        self::assertStringContainsString('"name" VARCHAR(100) NOT NULL', $sql);
        self::assertStringContainsString('"active" BOOLEAN NOT NULL', $sql);
        self::assertStringContainsString('"meta" JSON', $sql);
        self::assertStringContainsString('"created_at" TIMESTAMP', $sql);
        self::assertStringContainsString('"views" INTEGER NOT NULL', $sql);
        self::assertStringContainsString('PRIMARY KEY ("tenant", "code")', $sql);
        self::assertStringContainsString('"posts_tags"', $sql);

        $drop = $tool->getDropSql();
        self::assertSame('DROP TABLE IF EXISTS "posts_tags"', $drop[0]);
        self::assertSame('DROP TABLE IF EXISTS "users_tags"', $drop[1]);
        self::assertStringContainsString('"users"', $drop[7]);
    }

    #[Test]
    public function itGeneratesMysqlSchemaSql(): void
    {
        $em = new EntityManager(new FakeConnection('mysql'));
        $tool = new SchemaTool($em, $this->schemaClasses());
        $create = $tool->getCreateSql();
        $sql = implode("\n", $create);

        self::assertStringContainsString('CREATE TABLE IF NOT EXISTS `users`', $sql);
        self::assertStringContainsString('`id` INT AUTO_INCREMENT PRIMARY KEY', $sql);
        self::assertStringContainsString('`name` VARCHAR(100) NOT NULL', $sql);
        self::assertStringContainsString('`active` BOOLEAN NOT NULL', $sql);
        self::assertStringContainsString('`meta` JSON', $sql);
        self::assertStringContainsString('`created_at` DATETIME', $sql);
        self::assertStringContainsString('`body` TEXT', $sql);
        self::assertStringContainsString('PRIMARY KEY (`tenant`, `code`)', $sql);
        self::assertStringContainsString('`posts_tags`', $sql);
        self::assertStringContainsString('PRIMARY KEY (`posts_id`, `tags_id`)', $sql);

        $drop = $tool->getDropSql();
        self::assertSame('DROP TABLE IF EXISTS `posts_tags`', $drop[0]);
        self::assertSame('DROP TABLE IF EXISTS `users_tags`', $drop[1]);
        self::assertSame('DROP TABLE IF EXISTS `users`', $drop[7]);
    }

    #[Test]
    public function itCreatesAndDropsSchemaOnRealSqlite(): void
    {
        $this->runCoroutine(function (): void {
            $em = $this->createManager($this->defaultClasses());
            $tool = new SchemaTool($em, $this->defaultClasses());
            $connection = $em->getConnection();

            $tables = $connection->query(
                "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name",
            )->column();
            $expected = [
                'users',
                'posts',
                'comments',
                'profiles',
                'tags',
                'composite_keys',
                'final_entities',
                'eager_posts',
                'eager_comments',
                'child_entities',
                'users_tags',
                'posts_tags',
            ];

            foreach ($expected as $table) {
                self::assertContains($table, $tables);
            }

            $tool->createSchema();
            $tool->dropSchema();

            $remaining = $connection->query(
                "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'",
            )->column();

            foreach ($expected as $table) {
                self::assertNotContains($table, $remaining);
            }
        });
    }
}
