<?php

declare(strict_types=1);

namespace Renesans\Logger\Tests;

require_once __DIR__ . '/Fixtures/Fixtures.php';

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Renesans\Logger\Logger;
use Renesans\Logger\Tests\Fixtures\RecursiveValue;
use Renesans\Logger\Tests\Fixtures\RecordingHandler;
use Renesans\Logger\Tests\Fixtures\StringableValue;
use Renesans\Logger\Tests\Fixtures\ThrowingHandler;
use Renesans\Logger\Tests\Fixtures\ThrowingStringable;
use RuntimeException;
use stdClass;

final class LoggerTest extends TestCase
{
    #[Test]
    public function itImplementsPsrLoggerAndDefaultsToAppChannel(): void
    {
        $logger = new Logger();

        self::assertInstanceOf(LoggerInterface::class, $logger);
        self::assertSame('app', $logger->getChannel());
        self::assertSame([], $logger->getHandlers());
    }

    #[Test]
    public function itDispatchesAllPsrLevels(): void
    {
        $handler = new RecordingHandler();
        $logger = new Logger('test', [$handler]);

        $logger->emergency('m-emergency');
        $logger->alert('m-alert');
        $logger->critical('m-critical');
        $logger->error('m-error');
        $logger->warning('m-warning');
        $logger->notice('m-notice');
        $logger->info('m-info');
        $logger->debug('m-debug');

        self::assertCount(8, $handler->records);
        self::assertSame(
            ['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug'],
            array_map(static fn ($record): string => $record->level, $handler->records),
        );
        self::assertSame(
            ['m-emergency', 'm-alert', 'm-critical', 'm-error', 'm-warning', 'm-notice', 'm-info', 'm-debug'],
            array_map(static fn ($record): string => $record->message, $handler->records),
        );
        self::assertSame('test', $handler->records[0]->channel);
    }

    #[Test]
    public function itNormalizesLevelAndStringableMessageInLog(): void
    {
        $handler = new RecordingHandler();
        $logger = new Logger('app', [$handler]);

        $logger->log('ERROR', new StringableValue('stringable message'), ['k' => 'v']);

        self::assertCount(1, $handler->records);
        self::assertSame('error', $handler->records[0]->level);
        self::assertSame('stringable message', $handler->records[0]->message);
        self::assertSame(['k' => 'v'], $handler->records[0]->context);
    }

    #[Test]
    public function itRejectsInvalidChannel(): void
    {
        foreach (['', '   '] as $channel) {
            try {
                new Logger($channel);
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function itRejectsInvalidHandlers(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Logger('app', [new stdClass()]);
    }

    #[Test]
    public function itRejectsInvalidLevelsInLog(): void
    {
        $logger = new Logger();

        foreach (['trace', '', 'verbose', 123, null, new stdClass()] as $level) {
            try {
                $logger->log($level, 'message');
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function itInterpolatesMessagePlaceholders(): void
    {
        $handler = new RecordingHandler();
        $logger = new Logger('app', [$handler]);

        $logger->info(
            '{str} {int} {float} {true} {false} {null} {stringable} {array} {object} {missing} {utf}',
            [
                'str' => 'text',
                'int' => 42,
                'float' => 1.5,
                'true' => true,
                'false' => false,
                'null' => null,
                'stringable' => new StringableValue('stringable'),
                'array' => ['a' => '/b', 'n' => 1],
                'object' => new StringableValue('{"x":1}'),
                'utf' => 'привет',
            ],
        );

        self::assertSame(
            'text 42 1.5 true false null stringable {"a":"/b","n":1} {"x":1} {missing} привет',
            $handler->records[0]->message,
        );
    }

    #[Test]
    public function itNormalizesObjectsAndGuardsRecursionDuringInterpolation(): void
    {
        $handler = new RecordingHandler();
        $logger = new Logger('app', [$handler]);

        $recursive = new RecursiveValue();
        $recursive->self = $recursive;

        $logger->info('{obj}', ['obj' => $recursive]);
        self::assertSame('{"self":"[recursion]","name":"root"}', $handler->records[0]->message);

        $logger->info('{str}', ['str' => new ThrowingStringable()]);
        self::assertSame(
            '[object ' . ThrowingStringable::class . ']',
            $handler->records[1]->message,
        );
    }

    #[Test]
    public function itMasksSensitivePlaceholdersDuringInterpolation(): void
    {
        $handler = new RecordingHandler();
        $logger = new Logger('app', [$handler]);

        $logger->info(
            'user={user} password={password} token={access_token} nested={payload}',
            [
                'user' => 'alice',
                'password' => 'hunter2',
                'access_token' => 'secret-token',
                'payload' => ['api_key' => 'key-value', 'safe' => 'visible'],
            ],
        );

        self::assertSame(
            'user=alice password=[REDACTED] token=[REDACTED] nested={"api_key":"[REDACTED]","safe":"visible"}',
            $handler->records[0]->message,
        );
        self::assertSame('hunter2', $handler->records[0]->context['password']);
    }

    #[Test]
    public function itDoesNotReinterpolateSubstitutedValues(): void
    {
        $handler = new RecordingHandler();
        $logger = new Logger('app', [$handler]);

        $logger->info('{a} {b} {a}', ['a' => '{b}', 'b' => 'value']);

        self::assertSame('{b} value {b}', $handler->records[0]->message);
    }

    #[Test]
    public function itCreatesNewLoggerWithChannelAndSharesHandlers(): void
    {
        $handler = new RecordingHandler();
        $logger = new Logger('first', [$handler]);
        $other = $logger->withChannel('second');

        self::assertNotSame($logger, $other);
        self::assertSame('first', $logger->getChannel());
        self::assertSame('second', $other->getChannel());
        self::assertSame([$handler], $other->getHandlers());

        $other->info('from other');
        self::assertSame('second', $handler->records[0]->channel);
    }

    #[Test]
    public function itPassesRecordToAllHandlersInOrderAndPropagatesErrors(): void
    {
        $first = new RecordingHandler();
        $last = new RecordingHandler();
        $logger = new Logger('app', [$first, $last]);
        $logger->info('hello');
        $logger->info('world');

        self::assertSame(['hello', 'world'], array_map(static fn ($r): string => $r->message, $first->records));
        self::assertSame(['hello', 'world'], array_map(static fn ($r): string => $r->message, $last->records));

        $after = new RecordingHandler();
        $failing = new Logger('app', [$first, new ThrowingHandler(), $after]);

        try {
            $failing->error('will fail');
            self::fail('Expected RuntimeException');
        } catch (RuntimeException $error) {
            self::assertSame('handler failed', $error->getMessage());
        }

        self::assertCount(3, $first->records);
        self::assertCount(0, $after->records);
    }
}
