<?php

declare(strict_types=1);

namespace Renesans\Mailer\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;
use Renesans\Mailer\Address;
use Renesans\Mailer\Message;
use Renesans\Mailer\Transport\LogTransport;
use Renesans\Mailer\Transport\MemoryTransport;
use Renesans\Mailer\Transport\NullTransport;
use Stringable;

final class TransportTest extends TestCase
{
    #[Test]
    public function memoryTransportStoresMessagesAndRenderedMime(): void
    {
        $transport = new MemoryTransport();
        self::assertSame(0, $transport->count());
        self::assertNull($transport->last());
        self::assertNull($transport->lastRendered());

        $first = self::message('first');
        $second = self::message('second');

        $transport->send($first);
        $transport->send($second, "pre-rendered\r\n\r\nmime");

        self::assertSame(2, $transport->count());
        self::assertSame([$first, $second], $transport->messages());
        self::assertSame($second, $transport->last());
        self::assertCount(2, $transport->rendered());
        self::assertStringContainsString('first', $transport->rendered()[0]);
        self::assertSame("pre-rendered\r\n\r\nmime", $transport->lastRendered());

        $transport->clear();
        self::assertSame(0, $transport->count());
        self::assertSame([], $transport->messages());
        self::assertSame([], $transport->rendered());
        self::assertNull($transport->last());
        self::assertNull($transport->lastRendered());
    }

    #[Test]
    public function nullTransportDoesNothing(): void
    {
        $transport = new NullTransport();
        $transport->send(self::message('ignored'));

        $this->addToAssertionCount(1);
    }

    #[Test]
    public function logTransportLogsContextWithTruncationAndCallback(): void
    {
        $logger = self::createLogger();
        $transport = new LogTransport(
            $logger,
            context: static fn (Message $message, string $mime): array => [
                'custom' => $message->subject . ':' . strlen($mime),
            ],
            level: LogLevel::WARNING,
            maxBodyBytes: 8,
            includeBody: true,
        );

        $message = new Message(
            from: new Address('from@example.com'),
            to: [new Address('to@example.com')],
            cc: [new Address('cc@example.com')],
            bcc: [new Address('secret@example.com')],
            subject: 'Log subject',
            textBody: '1234567890abcdef',
            messageId: '<log@example.com>',
        );

        $transport->send($message);

        self::assertCount(1, $logger->records);
        $record = $logger->records[0];
        self::assertSame(LogLevel::WARNING, $record['level']);
        self::assertSame('Mail sent', $record['message']);
        self::assertSame('from@example.com', $record['context']['from']);
        self::assertSame(['to@example.com'], $record['context']['to']);
        self::assertSame(['cc@example.com'], $record['context']['cc']);
        self::assertSame('Log subject', $record['context']['subject']);
        self::assertSame('<log@example.com>', $record['context']['message_id']);
        self::assertSame('12345678', $record['context']['body']);
        self::assertGreaterThan(0, $record['context']['mime_bytes']);
        self::assertStringStartsWith('Log subject:', $record['context']['custom']);
        self::assertArrayNotHasKey('bcc', $record['context']);
        self::assertStringNotContainsString('secret@example.com', json_encode($record['context'], JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function logTransportTruncatesMultiByteBodySafely(): void
    {
        $logger = self::createLogger();
        $transport = new LogTransport($logger, maxBodyBytes: 5, includeBody: true);
        $transport->send(self::messageWithBody('Привет мир'));

        $body = $logger->records[0]['context']['body'];
        self::assertIsString($body);
        self::assertLessThanOrEqual(5, strlen($body));
        self::assertSame(1, preg_match('//u', $body));
    }

    #[Test]
    public function logTransportWithoutMaxBytesLogsFullBody(): void
    {
        $logger = self::createLogger();
        $transport = new LogTransport($logger, includeBody: true);
        $transport->send(self::messageWithBody('full body text'));

        self::assertSame('full body text', $logger->records[0]['context']['body']);
        self::assertSame(LogLevel::INFO, $logger->records[0]['level']);
    }

    #[Test]
    public function logTransportDoesNotLogMessageBodyOrResetTokensByDefault(): void
    {
        $logger = self::createLogger();
        $transport = new LogTransport($logger);
        $secretBody = 'Reset your password: https://app.example/reset?token=super-secret-token';

        $transport->send(self::messageWithBody($secretBody));

        $record = $logger->records[0];
        self::assertArrayNotHasKey('body', $record['context']);
        self::assertArrayNotHasKey('body_bytes', $record['context']);
        self::assertStringNotContainsString('super-secret-token', json_encode($record['context'], JSON_THROW_ON_ERROR));
        self::assertSame('from@example.com', $record['context']['from']);
        self::assertNull($record['context']['message_id']);
    }

    #[Test]
    public function logTransportValidatesLevelAndLimit(): void
    {
        $logger = self::createLogger();

        try {
            new LogTransport($logger, level: 'invalid-level');
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        try {
            new LogTransport($logger, maxBodyBytes: -1);
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }
    }

    private static function message(string $text): Message
    {
        return self::messageWithBody($text);
    }

    private static function messageWithBody(string $text): Message
    {
        return new Message(
            from: new Address('from@example.com'),
            to: [new Address('to@example.com')],
            subject: 'Subject',
            textBody: $text,
        );
    }

    /**
     * @return AbstractLogger&object{records: list<array{level: mixed, message: string, context: array<string, mixed>}>}
     */
    private static function createLogger(): AbstractLogger
    {
        return new class () extends AbstractLogger {
            /**
             * @var list<array{level: mixed, message: string, context: array<string, mixed>}>
             */
            public array $records = [];

            /**
             * @param array<string, mixed> $context
             */
            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = [
                    'level' => $level,
                    'message' => (string) $message,
                    'context' => $context,
                ];
            }
        };
    }
}
