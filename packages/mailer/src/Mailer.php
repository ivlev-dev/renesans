<?php

declare(strict_types=1);

namespace Renesans\Mailer;

use Renesans\Mailer\Dkim\DkimSigner;
use Renesans\Mailer\Transport\TransportInterface;

final class Mailer
{
    private readonly MessageRenderer $renderer;

    public function __construct(
        private readonly TransportInterface $transport,
        private readonly ?Address $defaultFrom = null,
        private readonly ?DkimSigner $signer = null,
        ?MessageRenderer $renderer = null,
    ) {
        $this->renderer = $renderer ?? new MessageRenderer();
    }

    public function send(Message|MessageBuilder $message): void
    {
        $resolved = $message instanceof MessageBuilder
            ? $message->build($this->defaultFrom)
            : $message;

        $this->transport->send($resolved, $this->render($resolved));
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

    public function getSigner(): ?DkimSigner
    {
        return $this->signer;
    }
}
