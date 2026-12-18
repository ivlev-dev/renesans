<?php

declare(strict_types=1);

namespace Renesans\Mailer;

use DateTimeImmutable;
use LogicException;
use Renesans\Mailer\Exception\InvalidMessageException;

final class MessageBuilder
{
    private ?Address $from = null;

    private ?Address $sender = null;

    /**
     * @var list<Address>
     */
    private array $to = [];

    /**
     * @var list<Address>
     */
    private array $cc = [];

    /**
     * @var list<Address>
     */
    private array $bcc = [];

    /**
     * @var list<Address>
     */
    private array $replyTo = [];

    private string $subject = '';

    private ?string $textBody = null;

    private ?string $htmlBody = null;

    /**
     * @var list<Attachment>
     */
    private array $attachments = [];

    /**
     * @var array<string, string>
     */
    private array $headers = [];

    private ?string $messageId = null;

    private ?DateTimeImmutable $date = null;

    public function __construct(
        private readonly ?Address $defaultFrom = null,
        private ?Mailer $mailer = null,
    ) {
    }

    public function from(Address|string $address, ?string $name = null): self
    {
        $this->from = self::resolveAddress($address, $name);

        return $this;
    }

    public function sender(Address|string $address, ?string $name = null): self
    {
        $this->sender = self::resolveAddress($address, $name);

        return $this;
    }

    public function to(Address|string $address, ?string $name = null): self
    {
        $this->to[] = self::resolveAddress($address, $name);

        return $this;
    }

    public function cc(Address|string $address, ?string $name = null): self
    {
        $this->cc[] = self::resolveAddress($address, $name);

        return $this;
    }

    public function bcc(Address|string $address, ?string $name = null): self
    {
        $this->bcc[] = self::resolveAddress($address, $name);

        return $this;
    }

    public function replyTo(Address|string $address, ?string $name = null): self
    {
        $this->replyTo[] = self::resolveAddress($address, $name);

        return $this;
    }

    public function subject(string $subject): self
    {
        $this->subject = $subject;

        return $this;
    }

    public function text(string $text): self
    {
        $this->textBody = $text;

        return $this;
    }

    public function html(string $html): self
    {
        $this->htmlBody = $html;

        return $this;
    }

    public function attach(Attachment $attachment): self
    {
        $this->attachments[] = $attachment;

        return $this;
    }

    public function attachFile(
        string $path,
        ?string $filename = null,
        ?string $contentType = null,
        string $disposition = 'attachment',
        ?string $contentId = null,
    ): self {
        return $this->attach(Attachment::fromFile($path, $filename, $contentType, $disposition, $contentId));
    }

    public function attachData(
        string $data,
        string $filename,
        ?string $contentType = null,
        string $disposition = 'attachment',
        ?string $contentId = null,
    ): self {
        return $this->attach(Attachment::fromString($data, $filename, $contentType, $disposition, $contentId));
    }

    public function header(string $name, string $value): self
    {
        $this->headers[$name] = $value;

        return $this;
    }

    public function messageId(?string $messageId): self
    {
        $this->messageId = $messageId;

        return $this;
    }

    public function date(?DateTimeImmutable $date): self
    {
        $this->date = $date;

        return $this;
    }

    public function withMailer(Mailer $mailer): self
    {
        $this->mailer = $mailer;

        return $this;
    }

    public function build(?Address $defaultFrom = null): Message
    {
        $from = $this->from ?? $this->defaultFrom ?? $defaultFrom;

        if ($from === null) {
            throw new InvalidMessageException('Message must have a From address');
        }

        return new Message(
            from: $from,
            to: $this->to,
            subject: $this->subject,
            textBody: $this->textBody,
            htmlBody: $this->htmlBody,
            cc: $this->cc,
            bcc: $this->bcc,
            replyTo: $this->replyTo,
            sender: $this->sender,
            attachments: $this->attachments,
            headers: $this->headers,
            messageId: $this->messageId,
            date: $this->date,
        );
    }

    public function send(?Mailer $mailer = null): void
    {
        $target = $mailer ?? $this->mailer;

        if ($target === null) {
            throw new LogicException('MessageBuilder has no mailer to send with');
        }

        $target->send($this);
    }

    private static function resolveAddress(Address|string $address, ?string $name): Address
    {
        if ($address instanceof Address) {
            return $address;
        }

        return new Address($address, $name);
    }
}
