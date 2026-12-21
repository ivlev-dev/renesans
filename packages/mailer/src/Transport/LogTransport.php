<?php

declare(strict_types=1);

namespace Renesans\Mailer\Transport;

use Closure;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Renesans\Mailer\Message;
use Renesans\Mailer\MessageRenderer;

final class LogTransport implements TransportInterface
{
    /**
     * @var array<string, true>
     */
    private const LEVELS = [
        LogLevel::DEBUG => true,
        LogLevel::INFO => true,
        LogLevel::NOTICE => true,
        LogLevel::WARNING => true,
        LogLevel::ERROR => true,
        LogLevel::CRITICAL => true,
        LogLevel::ALERT => true,
        LogLevel::EMERGENCY => true,
    ];

    private readonly MessageRenderer $renderer;

    /**
     * @var (Closure(Message, string): array<string, mixed>)|null
     */
    private readonly ?Closure $context;

    public function __construct(
        private readonly LoggerInterface $logger,
        ?MessageRenderer $renderer = null,
        ?callable $context = null,
        private readonly string $level = LogLevel::INFO,
        private readonly ?int $maxBodyBytes = null,
        private readonly bool $includeBody = false,
    ) {
        if (!isset(self::LEVELS[$level])) {
            throw new InvalidArgumentException('Invalid log level: ' . $level);
        }

        if ($maxBodyBytes !== null && $maxBodyBytes < 0) {
            throw new InvalidArgumentException('Max body bytes must not be negative');
        }

        $this->renderer = $renderer ?? new MessageRenderer();
        $this->context = $context === null ? null : Closure::fromCallable($context);
    }

    public function send(Message $message, ?string $mime = null): void
    {
        $rendered = $mime ?? $this->renderer->render($message);
        $body = $message->textBody ?? $message->htmlBody ?? '';

        if ($this->maxBodyBytes !== null) {
            $body = $this->truncate($body, $this->maxBodyBytes);
        }

        $to = [];

        foreach ($message->to as $address) {
            $to[] = $address->email;
        }

        $cc = [];

        foreach ($message->cc as $address) {
            $cc[] = $address->email;
        }

        $context = [
            'from' => $message->from->email,
            'to' => $to,
            'cc' => $cc,
            'subject' => $message->subject,
            'message_id' => $message->messageId,
            'mime_bytes' => strlen($rendered),
        ];

        if ($this->includeBody) {
            $context['body'] = $body;
            $context['body_bytes'] = strlen($message->textBody ?? $message->htmlBody ?? '');
        }

        if ($this->context !== null) {
            $context = array_merge($context, ($this->context)($message, $rendered));
        }

        $this->logger->log($this->level, 'Mail sent', $context);
    }

    private function truncate(string $value, int $maxBytes): string
    {
        if ($maxBytes === 0) {
            return '';
        }

        if (strlen($value) <= $maxBytes) {
            return $value;
        }

        if (mb_check_encoding($value, 'UTF-8')) {
            return mb_strcut($value, 0, $maxBytes, 'UTF-8');
        }

        $result = substr($value, 0, $maxBytes);

        while ($result !== '' && preg_match('//u', $result) !== 1) {
            $result = substr($result, 0, -1);
        }

        return $result;
    }
}
