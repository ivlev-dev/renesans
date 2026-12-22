<?php

declare(strict_types=1);

namespace Renesans\Testing\PhpUnit;

use InvalidArgumentException;
use PHPUnit\Framework\Assert;
use Renesans\Mailer\Address;
use Renesans\Mailer\Mailer;
use Renesans\Mailer\Message;
use Renesans\Mailer\MessageBuilder;
use Renesans\Mailer\Transport\MemoryTransport;
use RuntimeException;

class MailerTester
{
    private const string URL_PATTERN = '~https?://[^\s<>"\']+~i';

    private readonly MemoryTransport $transport;

    private readonly Mailer $mailer;

    private ?Message $linksCacheMessage = null;

    /**
     * @var list<string>|null
     */
    private ?array $linksCache = null;

    private ?Message $tokensCacheMessage = null;

    private string $tokensCachePattern = '';

    /**
     * @var list<string>|null
     */
    private ?array $tokensCache = null;

    public function __construct(?Address $defaultFrom = null)
    {
        $this->transport = new MemoryTransport();
        $this->mailer = new Mailer(
            $this->transport,
            $defaultFrom ?? new Address('no-reply@example.com', 'Renesans Testing'),
        );
    }

    public function transport(): MemoryTransport
    {
        return $this->transport;
    }

    public function mailer(): Mailer
    {
        return $this->mailer;
    }

    public function message(): MessageBuilder
    {
        return $this->mailer->message();
    }

    public function newMessage(): MessageBuilder
    {
        return $this->message();
    }

    /**
     * @return list<Message>
     */
    public function messages(): array
    {
        return $this->transport->messages();
    }

    /**
     * @return list<string>
     */
    public function rendered(): array
    {
        return $this->transport->rendered();
    }

    public function last(): ?Message
    {
        return $this->transport->last();
    }

    public function lastRendered(): ?string
    {
        return $this->transport->lastRendered();
    }

    public function count(): int
    {
        return $this->transport->count();
    }

    public function clear(): void
    {
        $this->transport->clear();
        $this->linksCacheMessage = null;
        $this->linksCache = null;
        $this->tokensCacheMessage = null;
        $this->tokensCachePattern = '';
        $this->tokensCache = null;
    }

    public function lastFor(Address|string $recipient): ?Message
    {
        $email = self::normalizeEmail($recipient);
        $messages = $this->transport->messages();

        for ($index = count($messages) - 1; $index >= 0; $index--) {
            if (self::messageHasRecipient($messages[$index], $email)) {
                return $messages[$index];
            }
        }

        return null;
    }

    /**
     * @return list<Message>
     */
    public function messagesFor(Address|string $recipient): array
    {
        $email = self::normalizeEmail($recipient);
        $result = [];

        foreach ($this->transport->messages() as $message) {
            if (self::messageHasRecipient($message, $email)) {
                $result[] = $message;
            }
        }

        return $result;
    }

    /**
     * @param callable(Message): bool $callback
     */
    public function assertSent(callable $callback): void
    {
        $matched = false;

        foreach ($this->transport->messages() as $message) {
            if ($callback($message)) {
                $matched = true;
                break;
            }
        }

        Assert::assertTrue($matched, 'Expected a matching message to have been sent. ' . $this->describeMessages());
    }

    /**
     * @param callable(Message): bool|null $callback
     */
    public function assertSentTo(Address|string $recipient, ?callable $callback = null): void
    {
        $email = self::normalizeEmail($recipient);
        $matched = false;

        foreach ($this->transport->messages() as $message) {
            if (!self::messageHasRecipient($message, $email)) {
                continue;
            }

            if ($callback !== null && !$callback($message)) {
                continue;
            }

            $matched = true;
            break;
        }

        Assert::assertTrue(
            $matched,
            sprintf('Expected a message to "%s" to have been sent. %s', $email, $this->describeMessages()),
        );
    }

    public function assertNotSentTo(Address|string $recipient): void
    {
        $email = self::normalizeEmail($recipient);
        $found = false;

        foreach ($this->transport->messages() as $message) {
            if (self::messageHasRecipient($message, $email)) {
                $found = true;
                break;
            }
        }

        Assert::assertFalse(
            $found,
            sprintf('Unexpected message to "%s" was sent. %s', $email, $this->describeMessages()),
        );
    }

    public function assertNothingSent(): void
    {
        Assert::assertCount(0, $this->transport->messages(), 'Expected no messages to have been sent. ' . $this->describeMessages());
    }

    public function assertSentCount(int $expected): void
    {
        Assert::assertCount($expected, $this->transport->messages(), $this->describeMessages());
    }

    /**
     * @return list<string>
     */
    public function extractLinks(?Message $message = null): array
    {
        $target = $this->resolveMessage($message);

        if ($this->linksCacheMessage === $target && $this->linksCache !== null) {
            return $this->linksCache;
        }

        $links = [];
        $text = $target->textBody ?? '';
        $html = $target->htmlBody ?? '';
        $decodedHtml = $html === '' || !str_contains($html, '&')
            ? $html
            : html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        self::collectMatches(self::URL_PATTERN, $text, $links);
        self::collectMatches(self::URL_PATTERN, $decodedHtml, $links);

        if ($decodedHtml !== '' && stripos($decodedHtml, 'href=') !== false
            && preg_match_all('/href=["\']([^"\'\s]+)["\']/i', $decodedHtml, $matches) !== false
        ) {
            foreach ($matches[1] as $href) {
                $normalized = str_contains($href, '&')
                    ? html_entity_decode($href, ENT_QUOTES | ENT_HTML5, 'UTF-8')
                    : $href;

                if (
                    $normalized === ''
                    || $normalized[0] === '#'
                    || str_starts_with(strtolower($normalized), 'javascript:')
                    || str_starts_with(strtolower($normalized), 'mailto:')
                ) {
                    continue;
                }

                $links[] = $normalized;
            }
        }

        $result = self::unique($links);
        $this->linksCacheMessage = $target;
        $this->linksCache = $result;

        return $result;
    }

    /**
     * @return list<string>
     */
    public function links(?Message $message = null): array
    {
        return $this->extractLinks($message);
    }

    public function link(?string $contains = null, ?Message $message = null): ?string
    {
        foreach ($this->extractLinks($message) as $link) {
            if ($contains === null || str_contains($link, $contains)) {
                return $link;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    public function extractTokens(string $pattern = '/[A-Za-z0-9_\-]{32,}/', ?Message $message = null): array
    {
        // Invalid caller-supplied pattern is expected; failure is reported via false.
        if (@preg_match($pattern, '') === false) {
            throw new InvalidArgumentException('Invalid token pattern: ' . $pattern);
        }

        $target = $this->resolveMessage($message);

        if ($this->tokensCacheMessage === $target && $this->tokensCachePattern === $pattern && $this->tokensCache !== null) {
            return $this->tokensCache;
        }

        $html = $target->htmlBody ?? '';
        $decodedHtml = $html === '' || !str_contains($html, '&')
            ? $html
            : html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = ($target->textBody ?? '') . "\n" . $decodedHtml;
        $tokens = [];

        if (preg_match_all($pattern, $text, $matches, PREG_SET_ORDER) === false) {
            return [];
        }

        foreach ($matches as $match) {
            $token = isset($match[1]) && $match[1] !== '' ? $match[1] : $match[0];

            if ($token !== '') {
                $tokens[] = $token;
            }
        }

        $result = self::unique($tokens);
        $this->tokensCacheMessage = $target;
        $this->tokensCachePattern = $pattern;
        $this->tokensCache = $result;

        return $result;
    }

    public function token(string $pattern = '/[A-Za-z0-9_\-]{32,}/', ?Message $message = null): ?string
    {
        return $this->extractTokens($pattern, $message)[0] ?? null;
    }

    private function resolveMessage(?Message $message): Message
    {
        $resolved = $message ?? $this->last();

        if ($resolved === null) {
            throw new RuntimeException('No messages have been sent');
        }

        return $resolved;
    }

    private function describeMessages(): string
    {
        $messages = $this->transport->messages();

        if ($messages === []) {
            return 'No messages were sent.';
        }

        $parts = [];

        foreach ($messages as $message) {
            $recipients = array_map(
                static fn (Address $address): string => $address->email,
                [...$message->to, ...$message->cc, ...$message->bcc],
            );
            $parts[] = sprintf('"%s" to [%s]', $message->subject, implode(', ', $recipients));
        }

        return sprintf('Sent %d message(s): %s', count($messages), implode('; ', $parts));
    }

    /**
     * @param list<string> $links
     */
    private static function collectMatches(string $pattern, string $subject, array &$links): void
    {
        if ($subject === '' || preg_match_all($pattern, $subject, $matches) === false) {
            return;
        }

        foreach ($matches[0] as $match) {
            $trimmed = rtrim($match, '.,;:!?)]}');

            if ($trimmed !== '') {
                $links[] = $trimmed;
            }
        }
    }

    /**
     * @param list<string> $values
     * @return list<string>
     */
    private static function unique(array $values): array
    {
        if (count($values) < 16) {
            $result = [];

            foreach ($values as $value) {
                if (!in_array($value, $result, true)) {
                    $result[] = $value;
                }
            }

            return $result;
        }

        $result = [];
        $seen = [];

        foreach ($values as $value) {
            if (isset($seen[$value])) {
                continue;
            }

            $seen[$value] = true;
            $result[] = $value;
        }

        return $result;
    }

    private static function normalizeEmail(Address|string $recipient): string
    {
        if ($recipient instanceof Address) {
            return strtolower($recipient->email);
        }

        $trimmed = trim($recipient);

        if (preg_match('/<([^<>]+)>$/', $trimmed, $matches) === 1) {
            $trimmed = trim($matches[1]);
        }

        return strtolower($trimmed);
    }

    private static function messageHasRecipient(Message $message, string $email): bool
    {
        foreach ([$message->to, $message->cc, $message->bcc] as $addresses) {
            foreach ($addresses as $address) {
                if (strtolower($address->email) === $email) {
                    return true;
                }
            }
        }

        return false;
    }
}
