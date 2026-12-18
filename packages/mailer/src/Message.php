<?php

declare(strict_types=1);

namespace Renesans\Mailer;

use DateTimeImmutable;
use Renesans\Mailer\Exception\InvalidAddressException;
use Renesans\Mailer\Exception\InvalidMessageException;

final readonly class Message
{
    /**
     * @var array<string, true>
     */
    private const RESERVED_HEADERS = [
        'from' => true,
        'sender' => true,
        'to' => true,
        'cc' => true,
        'bcc' => true,
        'reply-to' => true,
        'subject' => true,
        'date' => true,
        'message-id' => true,
        'mime-version' => true,
        'content-type' => true,
        'content-transfer-encoding' => true,
        'content-disposition' => true,
        'content-id' => true,
        'content-length' => true,
        'return-path' => true,
        'received' => true,
        'dkim-signature' => true,
        'authentication-results' => true,
    ];

    public Address $from;

    public ?Address $sender;

    /**
     * @var list<Address>
     */
    public array $to;

    /**
     * @var list<Address>
     */
    public array $cc;

    /**
     * @var list<Address>
     */
    public array $bcc;

    /**
     * @var list<Address>
     */
    public array $replyTo;

    public string $subject;

    public ?string $textBody;

    public ?string $htmlBody;

    /**
     * @var list<Attachment>
     */
    public array $attachments;

    /**
     * @var array<string, string>
     */
    public array $headers;

    public ?string $messageId;

    public ?DateTimeImmutable $date;

    /**
     * @param list<Address> $to
     * @param list<Address> $cc
     * @param list<Address> $bcc
     * @param list<Address> $replyTo
     * @param list<Attachment> $attachments
     * @param array<string, string> $headers
     */
    public function __construct(
        Address $from,
        array $to,
        string $subject = '',
        ?string $textBody = null,
        ?string $htmlBody = null,
        array $cc = [],
        array $bcc = [],
        array $replyTo = [],
        ?Address $sender = null,
        array $attachments = [],
        array $headers = [],
        ?string $messageId = null,
        ?DateTimeImmutable $date = null,
    ) {
        if ($to === []) {
            throw new InvalidMessageException('Message must have at least one recipient');
        }

        if ($textBody === null && $htmlBody === null) {
            throw new InvalidMessageException('Message must have a text or HTML body');
        }

        if (preg_match('/[\x00-\x1F\x7F]/', $subject) === 1) {
            throw new InvalidMessageException('Subject contains forbidden characters');
        }

        $this->from = $from;
        $this->sender = $sender;
        $this->to = self::validateAddresses($to, 'To');
        $this->cc = self::validateAddresses($cc, 'Cc');
        $this->bcc = self::validateAddresses($bcc, 'Bcc');
        $this->replyTo = self::validateAddresses($replyTo, 'Reply-To');
        $this->subject = $subject;
        $this->textBody = $textBody;
        $this->htmlBody = $htmlBody;
        $this->attachments = self::validateAttachments($attachments);
        $this->headers = self::validateHeaders($headers);
        $this->messageId = self::normalizeMessageId($messageId);
        $this->date = $date;
    }

    public static function builder(?Address $defaultFrom = null): MessageBuilder
    {
        return new MessageBuilder($defaultFrom);
    }

    public function withFrom(Address $from): self
    {
        return $this->copy(['from' => $from]);
    }

    public function withSender(?Address $sender): self
    {
        return $this->copy(['sender' => $sender]);
    }

    /**
     * @param list<Address> $to
     */
    public function withTo(array $to): self
    {
        return $this->copy(['to' => $to]);
    }

    /**
     * @param list<Address> $cc
     */
    public function withCc(array $cc): self
    {
        return $this->copy(['cc' => $cc]);
    }

    /**
     * @param list<Address> $bcc
     */
    public function withBcc(array $bcc): self
    {
        return $this->copy(['bcc' => $bcc]);
    }

    /**
     * @param list<Address> $replyTo
     */
    public function withReplyTo(array $replyTo): self
    {
        return $this->copy(['replyTo' => $replyTo]);
    }

    public function withSubject(string $subject): self
    {
        return $this->copy(['subject' => $subject]);
    }

    public function withText(?string $textBody): self
    {
        return $this->copy(['textBody' => $textBody]);
    }

    public function withHtml(?string $htmlBody): self
    {
        return $this->copy(['htmlBody' => $htmlBody]);
    }

    /**
     * @param list<Attachment> $attachments
     */
    public function withAttachments(array $attachments): self
    {
        return $this->copy(['attachments' => $attachments]);
    }

    public function withAttachment(Attachment $attachment): self
    {
        return $this->copy(['attachments' => [...$this->attachments, $attachment]]);
    }

    /**
     * @param array<string, string> $headers
     */
    public function withHeaders(array $headers): self
    {
        return $this->copy(['headers' => $headers]);
    }

    public function withHeader(string $name, string $value): self
    {
        $headers = $this->headers;
        $headers[$name] = $value;

        return $this->copy(['headers' => $headers]);
    }

    public function withMessageId(?string $messageId): self
    {
        return $this->copy(['messageId' => $messageId]);
    }

    public function withDate(?DateTimeImmutable $date): self
    {
        return $this->copy(['date' => $date]);
    }

    /**
     * @param array<array-key, mixed> $addresses
     * @return list<Address>
     */
    private static function validateAddresses(array $addresses, string $field): array
    {
        $result = [];

        foreach ($addresses as $address) {
            if (!$address instanceof Address) {
                throw new InvalidAddressException($field . ' must contain only Address instances');
            }

            $result[] = $address;
        }

        return $result;
    }

    /**
     * @param array<array-key, mixed> $attachments
     * @return list<Attachment>
     */
    private static function validateAttachments(array $attachments): array
    {
        $result = [];

        foreach ($attachments as $attachment) {
            if (!$attachment instanceof Attachment) {
                throw new InvalidMessageException('Attachments must contain only Attachment instances');
            }

            $result[] = $attachment;
        }

        return $result;
    }

    /**
     * @param array<array-key, mixed> $headers
     * @return array<string, string>
     */
    private static function validateHeaders(array $headers): array
    {
        $result = [];

        foreach ($headers as $name => $value) {
            if (!is_string($name) || !is_string($value)) {
                throw new InvalidMessageException('Header names and values must be strings');
            }

            if (preg_match('/^[A-Za-z0-9!#$%&\'*+\-.^_`|~]+$/D', $name) !== 1) {
                throw new InvalidMessageException('Invalid header name: ' . $name);
            }

            $lower = strtolower($name);

            if (isset(self::RESERVED_HEADERS[$lower])
                || str_starts_with($lower, 'content-')
                || str_starts_with($lower, 'dkim-')
            ) {
                throw new InvalidMessageException('Header is reserved and cannot be overridden: ' . $name);
            }

            if (preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
                throw new InvalidMessageException('Header value contains forbidden characters: ' . $name);
            }

            $result[$name] = $value;
        }

        return $result;
    }

    private static function normalizeMessageId(?string $messageId): ?string
    {
        if ($messageId === null) {
            return null;
        }

        if (preg_match('/[\x00-\x20\x7F]/', $messageId) === 1) {
            throw new InvalidMessageException('Invalid Message-ID');
        }

        $normalized = trim($messageId);

        if (str_starts_with($normalized, '<') && str_ends_with($normalized, '>')) {
            $normalized = substr($normalized, 1, -1);
        }

        if ($normalized === '' || preg_match('/[\x00-\x20\x7F<>]/', $normalized) === 1) {
            throw new InvalidMessageException('Invalid Message-ID');
        }

        $atPosition = strrpos($normalized, '@');

        if ($atPosition === false || $atPosition === 0 || $atPosition === strlen($normalized) - 1) {
            throw new InvalidMessageException('Invalid Message-ID');
        }

        return '<' . $normalized . '>';
    }

    /**
     * @param array{from?: Address, sender?: ?Address, to?: list<Address>, cc?: list<Address>, bcc?: list<Address>, replyTo?: list<Address>, subject?: string, textBody?: ?string, htmlBody?: ?string, attachments?: list<Attachment>, headers?: array<string, string>, messageId?: ?string, date?: ?DateTimeImmutable} $changes
     */
    private function copy(array $changes): self
    {
        return new self(
            from: $changes['from'] ?? $this->from,
            to: $changes['to'] ?? $this->to,
            subject: $changes['subject'] ?? $this->subject,
            textBody: array_key_exists('textBody', $changes) ? $changes['textBody'] : $this->textBody,
            htmlBody: array_key_exists('htmlBody', $changes) ? $changes['htmlBody'] : $this->htmlBody,
            cc: $changes['cc'] ?? $this->cc,
            bcc: $changes['bcc'] ?? $this->bcc,
            replyTo: $changes['replyTo'] ?? $this->replyTo,
            sender: array_key_exists('sender', $changes) ? $changes['sender'] : $this->sender,
            attachments: $changes['attachments'] ?? $this->attachments,
            headers: $changes['headers'] ?? $this->headers,
            messageId: array_key_exists('messageId', $changes) ? $changes['messageId'] : $this->messageId,
            date: array_key_exists('date', $changes) ? $changes['date'] : $this->date,
        );
    }
}
