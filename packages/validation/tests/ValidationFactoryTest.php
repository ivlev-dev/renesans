<?php

declare(strict_types=1);

namespace Renesans\Validation\Tests;

use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Reflection\ReflectionCache;
use Renesans\Validation\Attribute\Exists;
use Renesans\Validation\DatabasePresenceChecker;
use Renesans\Validation\Internal\CallablePresenceChecker;
use Renesans\Validation\MessageTranslatorInterface;
use Renesans\Validation\PresenceCheckerInterface;
use Renesans\Validation\Tests\Fixtures\RecordingConnection;
use Renesans\Validation\ValidationFactory;
use RuntimeException;
use stdClass;

final class ValidationFactoryTest extends TestCase
{
    #[Test]
    public function createsDatabasePresenceCheckerFromConnectionConfig(): void
    {
        $connection = new RecordingConnection([['found' => 1]], 'pgsql');
        $factory = ValidationFactory::fromConfig([
            'connection' => $connection,
            'driver' => 'mysql',
        ]);

        $checker = $factory->createDatabasePresenceChecker();
        self::assertInstanceOf(DatabasePresenceChecker::class, $checker);
        self::assertSame('mysql', $checker->driver());
        $resolvedChecker = $factory->createPresenceChecker();
        self::assertInstanceOf(DatabasePresenceChecker::class, $resolvedChecker);
        self::assertSame('mysql', $resolvedChecker->driver());

        $validator = $factory->createValidator();
        $result = $validator->validateValue('alice@example.com', new Exists('users', 'email'));

        self::assertTrue($result->isValid());
        self::assertSame(
            [['sql' => 'SELECT 1 FROM `users` WHERE `email` = ? LIMIT 1', 'params' => ['alice@example.com']]],
            $connection->queries,
        );
    }

    #[Test]
    public function usesConfiguredPresenceCheckerInstanceOrCallable(): void
    {
        $instance = self::checkerReturning(false);
        $factory = new ValidationFactory(['presence_checker' => $instance]);

        self::assertSame($instance, $factory->createPresenceChecker());
        $validator = $factory->createValidator();
        $result = $validator->validateValue('x', new Exists('users', 'email'));
        self::assertFalse($result->isValid());
        self::assertSame('exists', $result->firstViolation()?->code);

        $calls = [];
        $callable = static function (
            string $resource,
            string $column,
            mixed $value,
            ?string $ignoreColumn = null,
            mixed $ignoreValue = null,
        ) use (&$calls): bool {
            $calls[] = [$resource, $column, $value, $ignoreColumn, $ignoreValue];

            return $value === 'present';
        };

        $factory = new ValidationFactory(['presence_checker' => $callable]);
        $checker = $factory->createPresenceChecker();
        self::assertInstanceOf(CallablePresenceChecker::class, $checker);

        $validator = $factory->createValidator();
        self::assertTrue(
            $validator->validateValue('present', new Exists('users', 'email'))->isValid(),
        );
        self::assertFalse(
            $validator->validateValue('absent', new Exists('users', 'email'))->isValid(),
        );
        self::assertSame(
            [
                ['users', 'email', 'present', null, null],
                ['users', 'email', 'absent', null, null],
            ],
            $calls,
        );
    }

    #[Test]
    public function resolvesServiceIdsForAllDependencies(): void
    {
        $connection = new RecordingConnection([], 'sqlite');
        $checker = self::checkerReturning(false);
        $translator = self::translatorReturning('translated');
        $reflection = new ReflectionCache();

        $services = [
            'app.connection' => $connection,
            'app.checker' => $checker,
            'app.translator' => $translator,
            'app.reflection' => $reflection,
            'app.callable_checker' => static fn (): bool => false,
            'app.callable_translator' => static fn (string $key, array $replace = []): ?string => $key === 'validation.exists'
                ? 'callable translation'
                : null,
        ];
        $requested = [];
        $resolver = static function (string $id) use ($services, &$requested): mixed {
            $requested[] = $id;

            if (!array_key_exists($id, $services)) {
                throw new RuntimeException("Service '{$id}' was not found");
            }

            return $services[$id];
        };

        $factory = new ValidationFactory([
            'connection' => 'app.connection',
            'presence_checker' => 'app.checker',
            'translator' => 'app.translator',
            'reflection' => 'app.reflection',
        ], $resolver);

        self::assertSame($checker, $factory->createPresenceChecker());

        $result = $factory->createValidator()->validateValue('x', new Exists('users', 'email'));
        self::assertFalse($result->isValid());
        self::assertSame('translated', $result->firstViolation()?->message);
        self::assertContains('app.checker', $requested);
        self::assertContains('app.translator', $requested);
        self::assertContains('app.reflection', $requested);

        $callableFactory = new ValidationFactory([
            'presence_checker' => 'app.callable_checker',
            'translator' => 'app.callable_translator',
        ], $resolver);
        $callableResult = $callableFactory
            ->createValidator()
            ->validateValue('x', new Exists('users', 'email'));
        self::assertFalse($callableResult->isValid());
        self::assertSame('callable translation', $callableResult->firstViolation()?->message);

        $connectionFactory = new ValidationFactory(['connection' => 'app.connection'], $resolver);
        $databaseChecker = $connectionFactory->createPresenceChecker();
        self::assertInstanceOf(DatabasePresenceChecker::class, $databaseChecker);
        self::assertFalse($databaseChecker->exists('users', 'email', 'x'));
        self::assertSame(
            [['sql' => 'SELECT 1 FROM "users" WHERE "email" = ? LIMIT 1', 'params' => ['x']]],
            $connection->queries,
        );
    }

    #[Test]
    public function explicitArgumentsOverrideConfiguredDependencies(): void
    {
        $factory = new ValidationFactory([
            'presence_checker' => self::checkerReturning(false),
            'translator' => self::translatorReturning('config translation'),
        ]);

        $overrideTranslator = self::translatorReturning('override translation');
        $valid = $factory->createValidator(
            reflection: new ReflectionCache(),
            translator: $overrideTranslator,
            presenceChecker: self::checkerReturning(true),
        )->validateValue('x', new Exists('users', 'email'));
        self::assertTrue($valid->isValid());

        $invalid = $factory->createValidator(
            translator: $overrideTranslator,
            presenceChecker: self::checkerReturning(false),
        )->validateValue('x', new Exists('users', 'email'));
        self::assertFalse($invalid->isValid());
        self::assertSame('override translation', $invalid->firstViolation()?->message);
    }

    #[Test]
    public function returnsNullCheckerWithoutConnectionAndFailsFastOnDbRules(): void
    {
        $factory = new ValidationFactory();

        self::assertNull($factory->createPresenceChecker());
        self::assertNull($factory->createDatabasePresenceChecker());

        try {
            $factory->createValidator()->validateValue('x', new Exists('users', 'email'));
            self::fail('Expected LogicException');
        } catch (LogicException) {
            self::addToAssertionCount(1);
        }
    }

    #[Test]
    public function rejectsInvalidConfiguration(): void
    {
        $resolver = static fn (string $id): mixed => $id === 'missing.service'
            ? throw new RuntimeException('Missing service')
            : new stdClass();

        $cases = [
            ['presence_checker' => 123],
            ['presence_checker' => ''],
            ['presence_checker' => 'missing.service'],
            ['presence_checker' => 'bad.service'],
            ['connection' => 123],
            ['connection' => ''],
            ['connection' => 'missing.service'],
            ['connection' => 'bad.service'],
            ['translator' => 123],
            ['translator' => ''],
            ['translator' => 'missing.service'],
            ['translator' => 'bad.service'],
            ['reflection' => 123],
            ['reflection' => ''],
            ['reflection' => 'missing.service'],
            ['reflection' => 'bad.service'],
            ['driver' => 123],
            ['driver' => ''],
            ['driver' => '   '],
        ];

        foreach ($cases as $config) {
            $factory = new ValidationFactory($config, $resolver);

            try {
                $factory->createValidator();
                self::fail('Expected InvalidArgumentException for config: ' . json_encode($config));
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }

        $serviceIdCases = [
            ['presence_checker' => 'app.checker'],
            ['connection' => 'app.connection'],
            ['translator' => 'app.translator'],
            ['reflection' => 'app.reflection'],
        ];

        foreach ($serviceIdCases as $config) {
            $factory = new ValidationFactory($config);

            try {
                $factory->createValidator();
                self::fail('Expected InvalidArgumentException for config: ' . json_encode($config));
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString('no service resolver', $exception->getMessage());
            }
        }
    }

    private static function checkerReturning(bool $result): PresenceCheckerInterface
    {
        return new class ($result) implements PresenceCheckerInterface {
            public function __construct(private readonly bool $result)
            {
            }

            public function exists(
                string $resource,
                string $column,
                mixed $value,
                ?string $ignoreColumn = null,
                mixed $ignoreValue = null,
            ): bool {
                return $this->result;
            }
        };
    }

    private static function translatorReturning(string $message): MessageTranslatorInterface
    {
        return new class ($message) implements MessageTranslatorInterface {
            public function __construct(private readonly string $message)
            {
            }

            public function translate(string $key, array $replace = []): ?string
            {
                return $key === 'validation.exists' ? $this->message : null;
            }
        };
    }
}
