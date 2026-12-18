<?php

declare(strict_types=1);

namespace Renesans\Mailer\Tests;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Mailer\Address;
use Renesans\Mailer\Attachment;
use Renesans\Mailer\Exception\InvalidMessageException;
use Renesans\Mailer\Message;

final class MessageTest extends TestCase
{
    #[Test]
    public function createsMessageWithBodiesAndRecipients(): void
    {
        $from = new Address('from@example.com');
        $to = new Address('to@example.com');
        $message = new Message(
            from: $from,
            to: [$to],
            subject: 'Hello',
            textBody: 'Text',
            htmlBody: '<p>HTML</p>',
            cc: [new Address('cc@example.com')],
            bcc: [new Address('bcc@example.com')],
            replyTo: [new Address('reply@example.com')],
            sender: new Address('sender@example.com'),
            attachments: [Attachment::fromString('data', 'file.txt')],
            headers: ['X-Custom' => 'value'],
            messageId: '<abc@example.com>',
            date: new DateTimeImmutable('2026-01-02 03:04:05 UTC'),
        );

        self::assertSame($from, $message->from);
        self::assertSame([$to], $message->to);
        self::assertSame('Hello', $message->subject);
        self::assertSame('Text', $message->textBody);
        self::assertSame('<p>HTML</p>', $message->htmlBody);
        self::assertSame('<abc@example.com>', $message->messageId);
        self::assertSame('value', $message->headers['X-Custom']);
    }

    #[Test]
    public function messageIdIsNormalizedWithAngleBrackets(): void
    {
        $message = self::minimal(messageId: 'abc.123@example.com');

        self::assertSame('<abc.123@example.com>', $message->messageId);
    }

    #[Test]
    public function rejectsMissingBodiesAndRecipients(): void
    {
        self::assertThrows(
            InvalidMessageException::class,
            fn () => new Message(new Address('from@example.com'), [new Address('to@example.com')]),
        );

        self::assertThrows(
            InvalidMessageException::class,
            fn () => new Message(new Address('from@example.com'), [], textBody: 'text'),
        );
    }

    #[Test]
    public function allowsEmptyStringBody(): void
    {
        $message = new Message(new Address('from@example.com'), [new Address('to@example.com')], textBody: '');

        self::assertSame('', $message->textBody);
    }

    #[Test]
    public function rejectsHeaderInjectionInSubjectAndCustomHeaders(): void
    {
        self::assertThrows(
            InvalidMessageException::class,
            fn () => new Message(
                new Address('from@example.com'),
                [new Address('to@example.com')],
                subject: "Hello\r\nBcc: evil@example.com",
                textBody: 'body',
            ),
        );

        self::assertThrows(
            InvalidMessageException::class,
            fn () => new Message(
                new Address('from@example.com'),
                [new Address('to@example.com')],
                textBody: 'body',
                headers: ['X-Test' => "value\r\nInjected: yes"],
            ),
        );

        self::assertThrows(
            InvalidMessageException::class,
            fn () => new Message(
                new Address('from@example.com'),
                [new Address('to@example.com')],
                textBody: 'body',
                headers: ["X-Bad\r\nName" => 'value'],
            ),
        );
    }

    #[Test]
    public function rejectsReservedHeadersCaseInsensitively(): void
    {
        $reserved = [
            'From' => 'evil@example.com',
            'To' => 'evil@example.com',
            'Cc' => 'evil@example.com',
            'Bcc' => 'evil@example.com',
            'Subject' => 'hijacked',
            'Date' => 'today',
            'Message-ID' => '<x@y>',
            'MIME-Version' => '1.0',
            'content-type' => 'text/html',
            'Content-Transfer-Encoding' => 'base64',
            'Reply-To' => 'evil@example.com',
            'DKIM-Signature' => 'v=1',
            'Return-Path' => '<evil@example.com>',
            'Received' => 'from evil',
        ];

        foreach ($reserved as $name => $value) {
            self::assertThrows(
                InvalidMessageException::class,
                fn () => new Message(
                    new Address('from@example.com'),
                    [new Address('to@example.com')],
                    textBody: 'body',
                    headers: [$name => $value],
                ),
                'Expected reserved header to be rejected: ' . $name,
            );
        }
    }

    #[Test]
    public function rejectsInvalidMessageIds(): void
    {
        $invalid = ["bad\r\nid@example.com", 'no-at-sign', '@example.com', 'abc@', 'a b@example.com', '< >'];

        foreach ($invalid as $messageId) {
            self::assertThrows(
                InvalidMessageException::class,
                fn () => self::minimal(messageId: $messageId),
                'Expected invalid Message-ID to be rejected',
            );
        }
    }

    #[Test]
    public function withMethodsReturnNewInstances(): void
    {
        $original = self::minimal();
        $updated = $original
            ->withSubject('Updated')
            ->withHtml('<b>HTML</b>')
            ->withText(null)
            ->withTo([new Address('other@example.com')])
            ->withCc([new Address('cc@example.com')])
            ->withBcc([new Address('bcc@example.com')])
            ->withReplyTo([new Address('reply@example.com')])
            ->withSender(new Address('sender@example.com'))
            ->withHeader('X-One', '1')
            ->withHeader('X-Two', '2')
            ->withMessageId('<new@example.com>')
            ->withDate(new DateTimeImmutable('2026-05-06 07:08:09 UTC'))
            ->withAttachment(Attachment::fromString('x', 'x.txt'));

        self::assertSame('', $original->subject);
        self::assertSame('body', $original->textBody);
        self::assertNull($original->htmlBody);
        self::assertNull($original->sender);
        self::assertSame([], $original->headers);

        self::assertSame('Updated', $updated->subject);
        self::assertNull($updated->textBody);
        self::assertSame('<b>HTML</b>', $updated->htmlBody);
        self::assertSame('other@example.com', $updated->to[0]->email);
        self::assertSame('cc@example.com', $updated->cc[0]->email);
        self::assertSame('bcc@example.com', $updated->bcc[0]->email);
        self::assertSame('reply@example.com', $updated->replyTo[0]->email);
        self::assertSame('sender@example.com', $updated->sender?->email);
        self::assertSame(['X-One' => '1', 'X-Two' => '2'], $updated->headers);
        self::assertSame('<new@example.com>', $updated->messageId);
        self::assertCount(1, $updated->attachments);
    }

    #[Test]
    public function rejectsBothBodiesRemovedViaWith(): void
    {
        self::assertThrows(
            InvalidMessageException::class,
            fn () => self::minimal()->withText(null),
        );
    }

    private static function minimal(?string $messageId = null): Message
    {
        return new Message(
            from: new Address('from@example.com'),
            to: [new Address('to@example.com')],
            textBody: 'body',
            messageId: $messageId,
        );
    }

    /**
     * @param class-string<\Throwable> $exceptionClass
     */
    private static function assertThrows(string $exceptionClass, callable $callback, string $message = ''): void
    {
        try {
            $callback();
            self::fail($message !== '' ? $message : 'Expected ' . $exceptionClass);
        } catch (\Throwable $error) {
            self::assertInstanceOf($exceptionClass, $error);
        }
    }
}
