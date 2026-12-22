<?php

declare(strict_types=1);

namespace Renesans\Validation\Tests;

require_once __DIR__ . '/Fixtures/DatabaseFixtures.php';

use PDO;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Validation\Attribute\Exists;
use Renesans\Validation\Attribute\Unique;
use Renesans\Validation\DatabasePresenceChecker;
use Renesans\Validation\Tests\Fixtures\DatabaseExistsUserDto;
use Renesans\Validation\Tests\Fixtures\DatabaseStaticIgnoreUserDto;
use Renesans\Validation\Tests\Fixtures\DatabaseUniqueUserDto;
use Renesans\Validation\Tests\Fixtures\PdoSqliteConnection;
use Renesans\Validation\Validator;

final class DatabasePresenceCheckerSqliteIntegrationTest extends TestCase
{
    private PDO $pdo;

    private PdoSqliteConnection $connection;

    private DatabasePresenceChecker $checker;

    private Validator $validator;

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite') || !class_exists(PDO::class)) {
            self::markTestSkipped('pdo_sqlite extension is required for SQLite integration tests');
        }

        $this->pdo = new PDO('sqlite::memory:');
        $this->connection = new PdoSqliteConnection($this->pdo);
        $this->pdo->exec(
            'CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NULL, username TEXT NULL)',
        );
        $this->pdo->exec(
            "INSERT INTO users (email, username) VALUES
                ('alice@example.com', 'alice'),
                ('bob@example.com', 'bob'),
                (NULL, NULL)",
        );
        $this->checker = new DatabasePresenceChecker($this->connection);
        $this->validator = new Validator(presenceChecker: $this->checker);
    }

    #[Test]
    public function existsAndUniqueRulesWorkAgainstSqlite(): void
    {
        $existing = $this->validator->validate(new DatabaseExistsUserDto('alice@example.com'));
        self::assertTrue($existing->isValid());

        $missing = $this->validator->validate(new DatabaseExistsUserDto('missing@example.com'));
        self::assertFalse($missing->isValid());
        self::assertTrue($missing->hasViolation('email'));
        self::assertSame('exists', $missing->firstViolation()?->code);
        self::assertSame(Exists::class, $missing->firstViolation()->constraintClass);
        self::assertSame('This value does not exist.', $missing->firstViolation()->message);

        $fresh = $this->validator->validate(new DatabaseUniqueUserDto(email: 'carol@example.com'));
        self::assertTrue($fresh->isValid());

        $duplicate = $this->validator->validate(new DatabaseUniqueUserDto(email: 'alice@example.com'));
        self::assertFalse($duplicate->isValid());
        self::assertTrue($duplicate->hasViolation('email'));
        self::assertSame('unique', $duplicate->firstViolation()?->code);
        self::assertSame(Unique::class, $duplicate->firstViolation()->constraintClass);
        self::assertSame('This value has already been taken.', $duplicate->firstViolation()->message);

        $editingSelf = $this->validator->validate(new DatabaseUniqueUserDto(id: 1, email: 'alice@example.com'));
        self::assertTrue($editingSelf->isValid());

        $editingOther = $this->validator->validate(new DatabaseUniqueUserDto(id: 2, email: 'alice@example.com'));
        self::assertFalse($editingOther->isValid());
        self::assertSame('unique', $editingOther->firstViolation()?->code);

        $staticIgnoreSelf = $this->validator->validate(new DatabaseStaticIgnoreUserDto('alice@example.com'));
        self::assertTrue($staticIgnoreSelf->isValid());

        $staticIgnoreOther = $this->validator->validate(new DatabaseStaticIgnoreUserDto('bob@example.com'));
        self::assertFalse($staticIgnoreOther->isValid());
        self::assertSame('unique', $staticIgnoreOther->firstViolation()?->code);
    }

    #[Test]
    public function nullableValuesAreNotTreatedAsDuplicatesOrMissing(): void
    {
        self::assertTrue($this->validator->validate(new DatabaseExistsUserDto(null))->isValid());
        self::assertTrue($this->validator->validate(new DatabaseUniqueUserDto(email: null))->isValid());
        self::assertTrue($this->validator->validate(new DatabaseUniqueUserDto(id: 1, email: null))->isValid());

        // Direct checker calls use IS NULL instead of `= NULL`.
        self::assertTrue($this->checker->exists('users', 'email', null));
        self::assertFalse($this->checker->exists('users', 'email', 'nobody@example.com'));
        self::assertSame(1, $this->checker->count('users', 'email', null));
        self::assertSame(1, $this->checker->count('users', 'email', 'alice@example.com'));
        self::assertSame(0, $this->checker->count('users', 'email', 'alice@example.com', 'id', 1));
        self::assertSame(1, $this->checker->count('users', 'email', 'alice@example.com', 'id', null));
    }

    #[Test]
    public function valuesAreParameterizedAndDoNotAlterSql(): void
    {
        $payload = "' OR '1'='1' --";
        $malicious = $this->validator->validate(new DatabaseExistsUserDto($payload));
        self::assertFalse($malicious->isValid());
        self::assertSame('exists', $malicious->firstViolation()?->code);

        $this->pdo->exec(
            "INSERT INTO users (email, username) VALUES ('o''reilly@example.com', 'quote')",
        );

        $validQuoted = $this->validator->validate(new DatabaseExistsUserDto("o'reilly@example.com"));
        self::assertTrue($validQuoted->isValid());

        $duplicateQuoted = $this->validator->validate(new DatabaseUniqueUserDto(email: "o'reilly@example.com"));
        self::assertFalse($duplicateQuoted->isValid());
        self::assertSame('unique', $duplicateQuoted->firstViolation()?->code);
    }

    #[Test]
    public function rejectsInjectionInIdentifiersAtRuntime(): void
    {
        $beforeStatement = $this->pdo->query('SELECT COUNT(*) FROM users');
        self::assertNotFalse($beforeStatement);
        $before = (int) $beforeStatement->fetchColumn();

        try {
            $this->checker->exists('users; DROP TABLE users', 'email', 'alice@example.com');
            self::fail('Expected InvalidArgumentException');
        } catch (\InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        try {
            $this->checker->exists('users', 'email OR 1=1', 'alice@example.com');
            self::fail('Expected InvalidArgumentException');
        } catch (\InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        $afterStatement = $this->pdo->query('SELECT COUNT(*) FROM users');
        self::assertNotFalse($afterStatement);
        $after = (int) $afterStatement->fetchColumn();
        self::assertSame($before, $after);
        self::assertSame(3, $after);
    }
}
