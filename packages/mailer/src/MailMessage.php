<?php

declare(strict_types=1);

namespace Renesans\Mailer;

use DateTimeImmutable;
use LogicException;
use Renesans\Mailer\Exception\InvalidMessageException;
use Renesans\Mailer\Exception\TemplateRenderException;
use Renesans\Mailer\Template\TemplateRendererInterface;
use Throwable;

/**
 * Fluent message definition whose subject and bodies are rendered from templates
 * (inline string templates or PHP files depending on the configured renderer).
 *
 * HTML templates are escaped by default (`{{ user.name }}`); use `{{ value | raw }}`
 * for trusted HTML. Text and subject templates are rendered without HTML escaping.
 */
final class MailMessage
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

    private ?string $subjectTemplate = null;

    private ?string $htmlTemplate = null;

    private ?string $textTemplate = null;

    /**
     * @var array<string, mixed>
     */
    private array $data = [];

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

    private ?Mailer $mailer = null;

    public function __construct(
        private readonly ?Address $defaultFrom = null,
        ?Mailer $mailer = null,
    ) {
        $this->mailer = $mailer;
    }

    public static function make(?Address $defaultFrom = null, ?Mailer $mailer = null): self
    {
        return new self($defaultFrom, $mailer);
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

    public function subjectTemplate(string $template): self
    {
        $this->subjectTemplate = $template;

        return $this;
    }

    public function htmlTemplate(string $template): self
    {
        $this->htmlTemplate = $template;

        return $this;
    }

    public function textTemplate(string $template): self
    {
        $this->textTemplate = $template;

        return $this;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function data(array $data): self
    {
        $this->data = array_merge($this->data, $data);

        return $this;
    }

    public function with(string $key, mixed $value): self
    {
        $this->data[$key] = $value;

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

    public function hasRecipients(): bool
    {
        return $this->to !== [];
    }

    public function toMessage(TemplateRendererInterface $renderer, ?Address $defaultFrom = null): Message
    {
        $from = $this->from ?? $this->defaultFrom ?? $defaultFrom;

        if ($from === null) {
            throw new InvalidMessageException('MailMessage must have a From address');
        }

        if ($this->htmlTemplate === null && $this->textTemplate === null) {
            throw new InvalidMessageException('MailMessage must define a text or HTML template');
        }

        $subject = $this->subjectTemplate === null
            ? ''
            : self::renderTemplate($renderer, $this->subjectTemplate, $this->data, false, 'subject');
        $htmlBody = $this->htmlTemplate === null
            ? null
            : self::renderTemplate($renderer, $this->htmlTemplate, $this->data, true, 'HTML');
        $textBody = $this->textTemplate === null
            ? null
            : self::renderTemplate($renderer, $this->textTemplate, $this->data, false, 'text');

        return new Message(
            from: $from,
            to: $this->to,
            subject: $subject,
            textBody: $textBody,
            htmlBody: $htmlBody,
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

    public function send(?Mailer $mailer = null): Message
    {
        $target = $mailer ?? $this->mailer;

        if ($target === null) {
            throw new LogicException('MailMessage has no mailer to send with');
        }

        return $target->sendTemplate($this);
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function renderTemplate(
        TemplateRendererInterface $renderer,
        string $template,
        array $data,
        bool $escape,
        string $field,
    ): string {
        try {
            return $renderer->render($template, $data, $escape);
        } catch (Throwable $error) {
            throw new TemplateRenderException(sprintf(
                'Failed to render %s template: %s',
                $field,
                $error->getMessage(),
            ), 0, $error);
        }
    }

    private static function resolveAddress(Address|string $address, ?string $name): Address
    {
        if ($address instanceof Address) {
            return $address;
        }

        return new Address($address, $name);
    }
}
