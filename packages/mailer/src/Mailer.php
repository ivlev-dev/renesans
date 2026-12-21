<?php

declare(strict_types=1);

namespace Renesans\Mailer;

use Renesans\Mailer\Dkim\DkimSigner;
use Renesans\Mailer\Template\StringTemplateRenderer;
use Renesans\Mailer\Template\TemplateRendererInterface;
use Renesans\Mailer\Transport\TransportInterface;

final class Mailer
{
    private readonly MessageRenderer $renderer;

    private readonly TemplateRendererInterface $templateRenderer;

    public function __construct(
        private readonly TransportInterface $transport,
        private readonly ?Address $defaultFrom = null,
        private readonly ?DkimSigner $signer = null,
        ?MessageRenderer $renderer = null,
        ?TemplateRendererInterface $templateRenderer = null,
    ) {
        $this->renderer = $renderer ?? new MessageRenderer();
        $this->templateRenderer = $templateRenderer ?? new StringTemplateRenderer();
    }

    public function send(Message|MessageBuilder $message): void
    {
        $resolved = $message instanceof MessageBuilder
            ? $message->build($this->defaultFrom)
            : $message;

        $this->transport->send($resolved, $this->render($resolved));
    }

    /**
     * Render a template-based message into an immutable Message without sending it.
     */
    public function renderMessage(MailMessage $message): Message
    {
        return $message->toMessage($this->templateRenderer, $this->defaultFrom);
    }

    /**
     * Render a template-based message, send it through the transport and return
     * the rendered Message.
     */
    public function sendTemplate(MailMessage $message): Message
    {
        $resolved = $this->renderMessage($message);
        $this->send($resolved);

        return $resolved;
    }

    public function template(): MailMessage
    {
        return new MailMessage($this->defaultFrom, $this);
    }

    public function newMailMessage(): MailMessage
    {
        return $this->template();
    }

    public function render(Message $message): string
    {
        $mime = $this->renderer->render($message);

        if ($this->signer !== null) {
            return $this->signer->sign($mime);
        }

        return $mime;
    }

    public function transport(): TransportInterface
    {
        return $this->transport;
    }

    public function message(): MessageBuilder
    {
        return new MessageBuilder($this->defaultFrom, $this);
    }

    public function newMessage(): MessageBuilder
    {
        return $this->message();
    }

    public function getDefaultFrom(): ?Address
    {
        return $this->defaultFrom;
    }

    public function getRenderer(): MessageRenderer
    {
        return $this->renderer;
    }

    public function getTemplateRenderer(): TemplateRendererInterface
    {
        return $this->templateRenderer;
    }

    public function getSigner(): ?DkimSigner
    {
        return $this->signer;
    }
}
