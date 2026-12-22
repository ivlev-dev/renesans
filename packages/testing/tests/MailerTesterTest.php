<?php

declare(strict_types=1);

namespace Renesans\Testing\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Mailer\Address;
use Renesans\Mailer\Message;
use Renesans\Testing\PhpUnit\FakeMailer;
use Renesans\Testing\PhpUnit\MailerTester;
use RuntimeException;

final class MailerTesterTest extends TestCase
{
    #[Test]
    public function fakeMailerSendsMessagesAndTracksRecipients(): void
    {
        $mailer = new FakeMailer();
        $initialLast = $mailer->last();
        self::assertNull($initialLast);
        $initialRendered = $mailer->lastRendered();
        self::assertNull($initialRendered);
        self::assertSame(0, $mailer->count());
        self::assertSame([], $mailer->messages());
        $initialRenderedList = $mailer->rendered();
        self::assertSame([], $initialRenderedList);

        $mailer->message()
            ->to('user@example.com', 'User')
            ->cc('copy@example.com')
            ->bcc('hidden@example.com')
            ->subject('Welcome')
            ->text('Hello plain')
            ->html('<p>Hello HTML</p>')
            ->send();

        self::assertSame(1, $mailer->count());
        self::assertSame(1, count($mailer->messages()));
        $rendered = $mailer->rendered();
        self::assertCount(1, $rendered);
        $last = $mailer->last();
        self::assertInstanceOf(Message::class, $last);
        self::assertSame('Welcome', $last->subject);
        self::assertSame('no-reply@example.com', $last->from->email);
        self::assertStringContainsString('Subject: Welcome', $rendered[0]);
        self::assertSame($last, $mailer->lastFor('user@example.com'));
        self::assertSame($last, $mailer->lastFor(new Address('copy@example.com')));
        self::assertSame($last, $mailer->lastFor('Somebody <HIDDEN@example.com>'));
        self::assertNull($mailer->lastFor('none@example.com'));
        self::assertSame([$last], $mailer->messagesFor('user@example.com'));
        self::assertSame([], $mailer->messagesFor('none@example.com'));
        self::assertSame($mailer->transport()->messages(), $mailer->messages());
        self::assertSame($mailer->transport(), $mailer->mailer()->transport());
        self::assertInstanceOf(\Renesans\Mailer\MessageBuilder::class, $mailer->newMessage());

        $mailer->message()
            ->from('custom@example.com', 'Custom')
            ->to('second@example.com')
            ->subject('Second')
            ->text('Second body')
            ->send();

        self::assertSame(2, $mailer->count());
        $secondMessage = $mailer->last();
        self::assertNotNull($secondMessage);
        self::assertSame('second@example.com', $secondMessage->to[0]->email);
        self::assertSame('custom@example.com', $secondMessage->from->email);
        self::assertSame('second@example.com', $mailer->lastFor('second@example.com')?->to[0]->email);

        $mailer->clear();
        self::assertSame(0, $mailer->count());
        self::assertSame([], $mailer->messages());
        self::assertSame([], $mailer->rendered());
    }

    #[Test]
    public function mailerTesterIsUsableDirectly(): void
    {
        $tester = new MailerTester(new Address('sender@example.com', 'Sender'));
        $tester->message()->to('user@example.com')->subject('Direct')->text('Body')->send();

        self::assertSame('sender@example.com', $tester->last()?->from->email);
        self::assertNotNull($tester->last());
    }

    #[Test]
    public function assertionsPassForMatchingMessages(): void
    {
        $mailer = new FakeMailer();
        $mailer->message()
            ->to('user@example.com')
            ->subject('Reset password')
            ->text('Use token abc')
            ->send();

        $mailer->assertSent(static fn (Message $message): bool => $message->subject === 'Reset password');
        $mailer->assertSentTo('user@example.com');
        $mailer->assertSentTo('USER@EXAMPLE.COM', static fn (Message $message): bool => $message->subject === 'Reset password');
        $mailer->assertNotSentTo('other@example.com');
        $mailer->assertSentCount(1);
    }

    #[Test]
    public function assertionsFailWithDescriptiveMessages(): void
    {
        $mailer = new FakeMailer();
        $mailer->assertNothingSent();

        $mailer->message()->to('user@example.com')->subject('First')->text('Body')->send();

        $this->assertAssertionFails(
            static fn () => $mailer->assertNothingSent(),
            'Expected no messages to have been sent',
        );
        $this->assertAssertionFails(
            static fn () => $mailer->assertSent(static fn (Message $message): bool => $message->subject === 'Missing'),
            'Sent 1 message(s)',
        );
        $this->assertAssertionFails(
            static fn () => $mailer->assertSentTo('other@example.com'),
            'other@example.com',
        );
        $this->assertAssertionFails(
            static fn () => $mailer->assertNotSentTo('user@example.com'),
            'Unexpected message to "user@example.com" was sent',
        );
        $this->assertAssertionFails(
            static fn () => $mailer->assertSentCount(2),
            'Sent 1 message(s)',
        );
        $this->assertAssertionFails(
            static fn () => $mailer->assertSentTo('user@example.com', static fn (): bool => false),
            'Expected a message to "user@example.com" to have been sent',
        );
    }

    #[Test]
    public function itExtractsLinksAndTokensFromTextAndHtmlBodies(): void
    {
        $mailer = new FakeMailer();
        $mailer->message()
            ->to('user@example.com')
            ->subject('Reset')
            ->text("Reset your password: https://app.example.com/reset?token=text-token-1234567890abcdef1234567890.,\nThanks!")
            ->html(
                '<p>Click <a href="https://app.example.com/reset?token=html-token-1234567890abcdef1234567890&amp;source=email">reset</a></p>'
                . '<p>Or <a href="/relative/reset?token=relative-token-1234567890abcdef1234567890">here</a></p>'
                . '<p><a href="mailto:support@example.com">support</a> <a href="#top">top</a></p>'
                . '<p>Token: short</p>',
            )
            ->send();

        $links = $mailer->extractLinks();
        self::assertSame([
            'https://app.example.com/reset?token=text-token-1234567890abcdef1234567890',
            'https://app.example.com/reset?token=html-token-1234567890abcdef1234567890&source=email',
            '/relative/reset?token=relative-token-1234567890abcdef1234567890',
        ], $links);
        self::assertSame($links, $mailer->links());
        self::assertSame(
            'https://app.example.com/reset?token=html-token-1234567890abcdef1234567890&source=email',
            $mailer->link('html-token'),
        );
        self::assertSame('/relative/reset?token=relative-token-1234567890abcdef1234567890', $mailer->link('relative'));
        self::assertNull($mailer->link('missing'));
        self::assertSame($links[0], $mailer->link());

        $tokens = $mailer->extractTokens();
        self::assertContains('text-token-1234567890abcdef1234567890', $tokens);
        self::assertContains('html-token-1234567890abcdef1234567890', $tokens);
        self::assertContains('relative-token-1234567890abcdef1234567890', $tokens);
        self::assertSame('text-token-1234567890abcdef1234567890', $mailer->token());
        self::assertNull($mailer->token('/not-present-[0-9]+/'));

        $captured = $mailer->extractTokens('/token=([A-Za-z0-9\-]+)/');
        self::assertContains('text-token-1234567890abcdef1234567890', $captured);
        self::assertSame('text-token-1234567890abcdef1234567890', $mailer->token('/token=([A-Za-z0-9\-]+)/'));

        $last = $mailer->last();
        self::assertNotNull($last);
        self::assertNotSame([], $mailer->extractLinks($last));
    }

    #[Test]
    public function extractionCachesByMessagePatternAndClearsCaches(): void
    {
        $mailer = new FakeMailer();
        $mailer->message()
            ->to('user@example.com')
            ->subject('First')
            ->text('Link https://first.example.com/a')
            ->html('<a href="https://first.example.com/b">b</a>')
            ->send();

        $firstLinks = $mailer->extractLinks();
        self::assertSame(['https://first.example.com/a', 'https://first.example.com/b'], $firstLinks);
        self::assertSame($firstLinks, $mailer->extractLinks());
        $firstTokens = $mailer->extractTokens('/https:\/\/[^\s"<>]+/');
        self::assertSame(
            ['https://first.example.com/a', 'https://first.example.com/b'],
            $firstTokens,
        );
        self::assertSame(
            $firstTokens,
            $mailer->extractTokens('/https:\/\/[^\s"<>]+/'),
        );

        $mailer->message()
            ->to('user@example.com')
            ->subject('Second')
            ->text('No links here')
            ->html('<p>Plain</p>')
            ->send();
        self::assertSame([], $mailer->extractLinks());
        self::assertSame([], $mailer->extractTokens('/zzz[0-9]+/'));

        $mailer->clear();

        try {
            $mailer->extractLinks();
            self::fail('Expected RuntimeException after clear');
        } catch (RuntimeException) {
            self::addToAssertionCount(1);
        }

        $mailer->message()
            ->to('user@example.com')
            ->subject('Third')
            ->text('Token 12345678901234567890123456789012')
            ->send();
        self::assertSame(['12345678901234567890123456789012'], $mailer->extractTokens());
    }

    #[Test]
    public function extractionRequiresMessagesAndRejectsInvalidPatterns(): void
    {
        $mailer = new FakeMailer();

        try {
            $mailer->extractLinks();
            self::fail('Expected RuntimeException');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('No messages have been sent', $error->getMessage());
        }

        try {
            $mailer->extractTokens('not-a-valid-regex');
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $error) {
            self::assertStringContainsString('Invalid token pattern', $error->getMessage());
        }

        $mailer->message()->to('user@example.com')->subject('Empty')->text('no links here')->html('<p>nothing</p>')->send();
        self::assertSame([], $mailer->extractLinks());
        self::assertNull($mailer->link());
    }

    private function assertAssertionFails(callable $callback, string $expectedFragment): void
    {
        try {
            $callback();
            self::fail('Expected AssertionFailedError');
        } catch (AssertionFailedError $error) {
            self::assertStringContainsString($expectedFragment, $error->getMessage());
        }
    }
}
