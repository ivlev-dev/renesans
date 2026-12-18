<?php

declare(strict_types=1);

namespace Renesans\Mailer\Tests;

use LogicException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Mailer\Address;
use Renesans\Mailer\Attachment;
use Renesans\Mailer\Exception\InvalidMessageException;
use Renesans\Mailer\Mailer;
use Renesans\Mailer\Message;
use Renesans\Mailer\MessageBuilder;
use Renesans\Mailer\MessageRenderer;
use Renesans\Mailer\Transport\MemoryTransport;

final class MailerTest extends TestCase
{
    #[Test]
    public function sendsMessageBuiltWithDefaultFrom(): void
    {
        $transport = new MemoryTransport();
        $defaultFrom = new Address('default@example.com', 'Default Sender');
        $mailer = new Mailer($transport, $defaultFrom);

        $mailer->message()
            ->to('user@example.com', 'User')
            ->cc('copy@example.com')
            ->bcc('hidden@example.com')
            ->replyTo('reply@example.com')
            ->subject('Builder subject')
            ->text('Plain text')
            ->html('<p>HTML</p>')
            ->header('X-Builder', 'yes')
            ->attachData('attachment', 'file.txt', 'text/plain')
            ->send();

        self::assertSame(1, $transport->count());
        $message = $transport->last();
        self::assertNotNull($message);
        self::assertSame($defaultFrom, $message->from);
        self::assertSame('Builder subject', $message->subject);
        self::assertSame('user@example.com', $message->to[0]->email);
        self::assertSame('copy@example.com', $message->cc[0]->email);
        self::assertSame('hidden@example.com', $message->bcc[0]->email);
        self::assertSame('reply@example.com', $message->replyTo[0]->email);
        self::assertSame('yes', $message->headers['X-Builder']);
        self::assertCount(1, $message->attachments);
        self::assertSame('attachment', $message->attachments[0]->content());

        $mime = $transport->lastRendered();
        self::assertNotNull($mime);
        self::assertStringContainsString('From: Default Sender <default@example.com>', $mime);
        self::assertStringContainsString('X-Builder: yes', $mime);
        self::assertStringNotContainsString('hidden@example.com', $mime);
    }

    #[Test]
    public function sendsExplicitMessageAndUsesProvidedRenderer(): void
    {
        $transport = new MemoryTransport();
        $renderer = new class () extends MessageRenderer {
            public function render(Message $message): string
            {
                return "X-Custom-Renderer: yes\r\n\r\n" . $message->textBody;
            }
        };
        $mailer = new Mailer($transport, renderer: $renderer);
        $message = new Message(
            from: new Address('from@example.com'),
            to: [new Address('to@example.com')],
            textBody: 'explicit body',
        );

        $mailer->send($message);

        self::assertSame($message, $transport->last());
        self::assertSame("X-Custom-Renderer: yes\r\n\r\nexplicit body", $transport->lastRendered());
        self::assertSame($renderer, $mailer->getRenderer());
        self::assertSame($transport, $mailer->transport());
        self::assertNull($mailer->getDefaultFrom());
        self::assertNull($mailer->getSigner());
    }

    #[Test]
    public function builderSupportsFromOverrideAttachmentFileAndDirectSend(): void
    {
        $transport = new MemoryTransport();
        $mailer = new Mailer($transport, new Address('default@example.com'));
        $path = tempnam(sys_get_temp_dir(), 'mailer-builder-');

        if ($path === false) {
            self::fail('Unable to create temp file');
        }

        file_put_contents($path, 'file body');

        try {
            $builder = $mailer->newMessage()
                ->from('custom@example.com', 'Custom')
                ->to('to@example.com')
                ->subject('Files')
                ->text('body')
                ->attachFile($path, 'named.txt');

            self::assertInstanceOf(MessageBuilder::class, $builder);
            $builder->send();

            $message = $transport->last();
            self::assertNotNull($message);
            self::assertSame('custom@example.com', $message->from->email);
            self::assertSame('Custom', $message->from->name);
            self::assertSame('named.txt', $message->attachments[0]->filename);
            self::assertSame('file body', $message->attachments[0]->content());
        } finally {
            @unlink($path);
        }
    }

    #[Test]
    public function builderRequiresFromAndRecipient(): void
    {
        try {
            (new MessageBuilder())->to('to@example.com')->text('body')->build();
            self::fail('Expected InvalidMessageException for missing From');
        } catch (InvalidMessageException) {
            self::addToAssertionCount(1);
        }

        try {
            (new MessageBuilder(new Address('from@example.com')))->text('body')->build();
            self::fail('Expected InvalidMessageException for missing recipient');
        } catch (InvalidMessageException) {
            self::addToAssertionCount(1);
        }
    }

    #[Test]
    public function builderSendWithoutMailerThrowsLogicException(): void
    {
        $builder = new MessageBuilder(new Address('from@example.com'));
        $builder->to('to@example.com')->text('body');

        $this->expectException(LogicException::class);
        $builder->send();
    }

    #[Test]
    public function builderCanSendThroughExplicitMailer(): void
    {
        $transport = new MemoryTransport();
        $mailer = new Mailer($transport);
        $builder = (new MessageBuilder(new Address('from@example.com')))
            ->to('to@example.com')
            ->text('body');

        $builder->send($mailer);

        self::assertSame(1, $transport->count());
    }

    #[Test]
    public function builderSupportsSenderMessageIdDateAndAttach(): void
    {
        $transport = new MemoryTransport();
        $mailer = new Mailer($transport, new Address('default@example.com'));
        $date = new \DateTimeImmutable('2026-02-03 04:05:06 UTC');
        $mailer->message()
            ->to('to@example.com')
            ->sender('sender@example.com')
            ->messageId('builder-id@example.com')
            ->date($date)
            ->text('body')
            ->attach(Attachment::fromString('raw', 'raw.bin'))
            ->send();

        $message = $transport->last();
        self::assertNotNull($message);
        self::assertSame('sender@example.com', $message->sender?->email);
        self::assertSame('<builder-id@example.com>', $message->messageId);
        self::assertSame($date, $message->date);
        self::assertSame('raw.bin', $message->attachments[0]->filename);
    }
}
