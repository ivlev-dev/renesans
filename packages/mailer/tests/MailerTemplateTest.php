<?php

declare(strict_types=1);

namespace Renesans\Mailer\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Mailer\Address;
use Renesans\Mailer\Exception\InvalidMessageException;
use Renesans\Mailer\Exception\TemplateRenderException;
use Renesans\Mailer\MailMessage;
use Renesans\Mailer\Mailer;
use Renesans\Mailer\Message;
use Renesans\Mailer\Template\PhpFileTemplateRenderer;
use Renesans\Mailer\Template\StringTemplateRenderer;
use Renesans\Mailer\Template\TemplateRendererInterface;
use Renesans\Mailer\Transport\MemoryTransport;

final class MailerTemplateTest extends TestCase
{
    #[Test]
    public function sendsTemplateMessageWithEscapedHtmlTextSubjectAndMetadata(): void
    {
        $transport = new MemoryTransport();
        $defaultFrom = new Address('default@example.com', 'Default');
        $mailer = new Mailer($transport, $defaultFrom);

        $sent = $mailer->template()
            ->to('user@example.com', 'User')
            ->cc('copy@example.com')
            ->bcc('hidden@example.com')
            ->replyTo('reply@example.com')
            ->sender('bounce@example.com')
            ->subjectTemplate('Hello {{ name }}')
            ->htmlTemplate('<p>Hello {{ name }}</p><div>{{ html | raw }}</div>')
            ->textTemplate('Hello {{ name }} / {{ rawText }}')
            ->data(['name' => '<Alice & Bob>', 'html' => '<b>trusted</b>', 'rawText' => '<raw>'])
            ->with('extra', 'value')
            ->attachData('attachment', 'file.txt', 'text/plain')
            ->header('X-Custom', 'yes')
            ->send();

        self::assertInstanceOf(Message::class, $sent);
        self::assertSame(1, $transport->count());
        self::assertSame($sent, $transport->last());
        self::assertSame('default@example.com', $sent->from->email);
        self::assertSame('Hello <Alice & Bob>', $sent->subject);
        self::assertSame('<p>Hello &lt;Alice &amp; Bob&gt;</p><div><b>trusted</b></div>', $sent->htmlBody);
        self::assertSame('Hello <Alice & Bob> / <raw>', $sent->textBody);
        self::assertSame('user@example.com', $sent->to[0]->email);
        self::assertSame('copy@example.com', $sent->cc[0]->email);
        self::assertSame('hidden@example.com', $sent->bcc[0]->email);
        self::assertSame('reply@example.com', $sent->replyTo[0]->email);
        self::assertSame('bounce@example.com', $sent->sender?->email);
        self::assertSame('yes', $sent->headers['X-Custom']);
        self::assertCount(1, $sent->attachments);

        $mime = $transport->lastRendered();
        self::assertNotNull($mime);
        self::assertStringContainsString('Content-Type: multipart/mixed;', $mime);
        self::assertStringContainsString('Content-Type: multipart/alternative;', $mime);
        self::assertStringContainsString('Content-Type: text/plain; charset=UTF-8', $mime);
        self::assertStringContainsString('Content-Type: text/html; charset=UTF-8', $mime);
        self::assertStringContainsString('Hello &lt;Alice &amp; Bob&gt;', $mime);
        self::assertStringContainsString('X-Custom: yes', $mime);
        self::assertStringNotContainsString('hidden@example.com', $mime);
    }

    #[Test]
    public function rendersMultipartAlternativeMessageWithoutAttachments(): void
    {
        $transport = new MemoryTransport();
        $mailer = new Mailer($transport, new Address('from@example.com'));

        $message = $mailer->renderMessage(
            (new MailMessage())
                ->from('explicit@example.com', 'Explicit')
                ->to('to@example.com')
                ->subjectTemplate('Subject {{ id }}')
                ->htmlTemplate('<h1>{{ title }}</h1>')
                ->textTemplate('Text {{ title }}')
                ->with('id', 7)
                ->with('title', 'Tom & Jerry'),
        );

        self::assertSame(0, $transport->count());
        self::assertSame('explicit@example.com', $message->from->email);
        self::assertSame('Explicit', $message->from->name);
        self::assertSame('Subject 7', $message->subject);
        self::assertSame('<h1>Tom &amp; Jerry</h1>', $message->htmlBody);
        self::assertSame('Text Tom & Jerry', $message->textBody);

        $mime = $mailer->render($message);
        self::assertStringContainsString('Content-Type: multipart/alternative;', $mime);
        self::assertStringContainsString('Content-Type: text/plain; charset=UTF-8', $mime);
        self::assertStringContainsString('Content-Type: text/html; charset=UTF-8', $mime);
        self::assertStringContainsString('<h1>Tom &amp; Jerry</h1>', $mime);
    }

    #[Test]
    public function sendTemplateReturnsMessageAndSupportsMailMessageSend(): void
    {
        $transport = new MemoryTransport();
        $mailer = new Mailer($transport, new Address('from@example.com'));

        $message = $mailer->sendTemplate(
            MailMessage::make()
                ->from('sender@example.com')
                ->to('to@example.com')
                ->htmlTemplate('<p>{{ body }}</p>')
                ->data(['body' => 'HTML only']),
        );

        self::assertSame('sender@example.com', $message->from->email);
        self::assertSame('<p>HTML only</p>', $message->htmlBody);
        self::assertNull($message->textBody);
        self::assertSame(1, $transport->count());

        $mailMessage = (new MailMessage(new Address('default@example.com')))
            ->to('second@example.com')
            ->textTemplate('Text only')
            ->withMailer($mailer);
        $second = $mailMessage->send();

        self::assertSame('Text only', $second->textBody);
        self::assertNull($second->htmlBody);
        self::assertSame(2, $transport->count());
    }

    #[Test]
    public function usesConfiguredTemplateRendererIncludingPhpFiles(): void
    {
        $directory = sys_get_temp_dir() . '/renesans-mailer-mailmessage-' . bin2hex(random_bytes(8));
        mkdir($directory, 0777, true);
        file_put_contents($directory . '/welcome.php', '<p><?= $esc($name) ?></p>');

        try {
            $transport = new MemoryTransport();
            $renderer = new PhpFileTemplateRenderer($directory);
            $mailer = new Mailer(
                $transport,
                new Address('from@example.com'),
                templateRenderer: $renderer,
            );

            self::assertSame($renderer, $mailer->getTemplateRenderer());
            self::assertInstanceOf(StringTemplateRenderer::class, (new Mailer($transport))->getTemplateRenderer());

            $message = $mailer->sendTemplate(
                $mailer->newMailMessage()
                    ->to('to@example.com')
                    ->subjectTemplate('Welcome')
                    ->htmlTemplate('welcome.php')
                    ->textTemplate('Hello {{ name }}')
                    ->with('name', '<User>'),
            );

            self::assertSame('<p>&lt;User&gt;</p>', $message->htmlBody);
            self::assertSame('Hello <User>', $message->textBody);
            self::assertSame(1, $transport->count());
        } finally {
            @unlink($directory . '/welcome.php');
            @rmdir($directory);
        }
    }

    #[Test]
    public function usesCustomTemplateRenderer(): void
    {
        $renderer = new class () implements TemplateRendererInterface {
            /**
             * @param array<string, mixed> $data
             */
            public function render(string $template, array $data = [], bool $escape = true): string
            {
                return '[' . $template . '|' . ($escape ? 'escaped' : 'raw') . '|' . count($data) . ']';
            }
        };
        $transport = new MemoryTransport();
        $mailer = new Mailer($transport, new Address('from@example.com'), templateRenderer: $renderer);

        $message = $mailer->sendTemplate(
            MailMessage::make()
                ->to('to@example.com')
                ->subjectTemplate('subject {{ x }}')
                ->htmlTemplate('html {{ x }}')
                ->textTemplate('text {{ x }}')
                ->with('x', 1),
        );

        self::assertSame('[subject {{ x }}|raw|1]', $message->subject);
        self::assertSame('[html {{ x }}|escaped|1]', $message->htmlBody);
        self::assertSame('[text {{ x }}|raw|1]', $message->textBody);
        self::assertSame(1, $transport->count());
    }

    #[Test]
    public function wrapsTemplateErrorsIntoMailerExceptionWithFieldContext(): void
    {
        $transport = new MemoryTransport();
        $mailer = new Mailer($transport, new Address('from@example.com'));

        try {
            $mailer->sendTemplate(
                MailMessage::make()
                    ->to('to@example.com')
                    ->htmlTemplate('<p>{{ user.email }}</p>')
                    ->data(['user' => ['name' => 'Alice']]),
            );
            self::fail('Expected TemplateRenderException');
        } catch (TemplateRenderException $error) {
            self::assertStringContainsString('Failed to render HTML template', $error->getMessage());
            self::assertStringContainsString('Template variable "user.email" is missing', $error->getMessage());
            self::assertSame(0, $transport->count());
        }
    }

    #[Test]
    public function validatesMailMessageRequirements(): void
    {
        $mailer = new Mailer(new MemoryTransport(), new Address('from@example.com'));

        try {
            $mailer->renderMessage(MailMessage::make()->to('to@example.com')->subjectTemplate('No body'));
            self::fail('Expected InvalidMessageException');
        } catch (InvalidMessageException $error) {
            self::assertStringContainsString('text or HTML template', $error->getMessage());
        }

        try {
            MailMessage::make()
                ->to('to@example.com')
                ->textTemplate('Body')
                ->toMessage($mailer->getTemplateRenderer());
            self::fail('Expected InvalidMessageException');
        } catch (InvalidMessageException $error) {
            self::assertStringContainsString('From address', $error->getMessage());
        }

        $message = MailMessage::make(new Address('from@example.com'))
            ->to('to@example.com')
            ->textTemplate('Body');

        self::assertTrue($message->hasRecipients());
        self::assertSame('Body', $mailer->renderMessage($message)->textBody);
    }

    #[Test]
    public function mailMessageSendWithoutMailerThrowsLogicException(): void
    {
        $mailMessage = MailMessage::make(new Address('from@example.com'))
            ->to('to@example.com')
            ->textTemplate('Body');

        $this->expectException(\LogicException::class);
        $mailMessage->send();
    }
}
