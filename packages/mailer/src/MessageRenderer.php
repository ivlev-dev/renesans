<?php

declare(strict_types=1);

namespace Renesans\Mailer;

use DateTimeImmutable;
use Renesans\Mailer\Internal\HeaderEncoder;

class MessageRenderer
{
    public function render(Message $message): string
    {
        $body = $this->buildBody($message);
        $headers = $this->buildHeaders($message, $body['headers']);

        return $headers . "\r\n\r\n" . $body['body'];
    }

    /**
     * @return array{headers: list<string>, body: string}
     */
    private function buildBody(Message $message): array
    {
        $alternativeBoundary = null;
        $mainHeaders = [];
        $mainBody = '';

        if ($message->textBody !== null && $message->htmlBody !== null) {
            $alternativeBoundary = $this->generateBoundary();
            $parts = [];

            $textPart = $this->buildTextPart($message->textBody, 'text/plain');
            $parts[] = implode("\r\n", $textPart['headers']) . "\r\n\r\n" . $textPart['body'];
            $htmlPart = $this->buildTextPart($message->htmlBody, 'text/html');
            $parts[] = implode("\r\n", $htmlPart['headers']) . "\r\n\r\n" . $htmlPart['body'];

            $mainHeaders = ['Content-Type: multipart/alternative; boundary="' . $alternativeBoundary . '"'];
            $mainBody = $this->buildMultipart($alternativeBoundary, $parts);
        } elseif ($message->textBody !== null) {
            $textPart = $this->buildTextPart($message->textBody, 'text/plain');
            $mainHeaders = $textPart['headers'];
            $mainBody = $textPart['body'];
        } else {
            $htmlPart = $this->buildTextPart($message->htmlBody ?? '', 'text/html');
            $mainHeaders = $htmlPart['headers'];
            $mainBody = $htmlPart['body'];
        }

        if ($message->attachments === []) {
            return [
                'headers' => $mainHeaders,
                'body' => $mainBody,
            ];
        }

        $mixedBoundary = $this->generateBoundary();
        $parts = [implode("\r\n", $mainHeaders) . "\r\n\r\n" . $mainBody];

        foreach ($message->attachments as $attachment) {
            $parts[] = $this->buildAttachmentPart($attachment);
        }

        return [
            'headers' => [
                'Content-Type: multipart/mixed; boundary="' . $mixedBoundary . '"',
            ],
            'body' => $this->buildMultipart($mixedBoundary, $parts),
        ];
    }

    /**
     * @param list<string> $contentHeaders
     */
    private function buildHeaders(Message $message, array $contentHeaders): string
    {
        $date = $message->date ?? new DateTimeImmutable();
        $messageId = $message->messageId ?? $this->generateMessageId($message);
        $headers = [];

        $headers[] = 'Date: ' . $date->format('D, d M Y H:i:s O');
        $headers[] = 'Message-ID: ' . $messageId;
        $headers[] = HeaderEncoder::foldHeader('From', $message->from->format());

        if ($message->sender !== null) {
            $headers[] = HeaderEncoder::foldHeader('Sender', $message->sender->format());
        }

        $headers[] = HeaderEncoder::foldHeader('To', $this->formatAddressList($message->to));

        if ($message->cc !== []) {
            $headers[] = HeaderEncoder::foldHeader('Cc', $this->formatAddressList($message->cc));
        }

        if ($message->replyTo !== []) {
            $headers[] = HeaderEncoder::foldHeader('Reply-To', $this->formatAddressList($message->replyTo));
        }

        $headers[] = HeaderEncoder::foldHeader('Subject', HeaderEncoder::encodeSubject($message->subject));

        foreach ($message->headers as $name => $value) {
            $headers[] = HeaderEncoder::foldHeader($name, $value);
        }

        $headers[] = 'MIME-Version: 1.0';

        foreach ($contentHeaders as $contentHeader) {
            $headers[] = $contentHeader;
        }

        return implode("\r\n", $headers);
    }

    /**
     * @param list<Address> $addresses
     */
    private function formatAddressList(array $addresses): string
    {
        $count = count($addresses);

        if ($count === 1) {
            return $addresses[0]->format();
        }

        $formatted = [];

        foreach ($addresses as $address) {
            $formatted[] = $address->format();
        }

        return implode(', ', $formatted);
    }

    /**
     * @return array{headers: list<string>, body: string}
     */
    private function buildTextPart(string $content, string $subtype): array
    {
        if (HeaderEncoder::isSevenBit($content)) {
            $encoding = '7bit';
            $encoded = HeaderEncoder::normalizeCrlf($content);
        } else {
            $encoding = 'quoted-printable';
            $encoded = HeaderEncoder::encodeQuotedPrintable($content);
        }

        return [
            'headers' => [
                'Content-Type: ' . $subtype . '; charset=UTF-8',
                'Content-Transfer-Encoding: ' . $encoding,
            ],
            'body' => $encoded,
        ];
    }

    private function buildAttachmentPart(Attachment $attachment): string
    {
        $content = $attachment->content();
        $filename = $attachment->filename;

        if (HeaderEncoder::isAsciiFilename($filename)) {
            $escaped = HeaderEncoder::escapeQuotedString($filename);
            $nameParameter = 'name="' . $escaped . '"';
            $filenameParameter = 'filename="' . $escaped . '"';
        } else {
            $encodedFilename = rawurlencode($filename);
            $nameParameter = "name*=UTF-8''" . $encodedFilename;
            $filenameParameter = "filename*=UTF-8''" . $encodedFilename;
        }

        $headers = [
            'Content-Type: ' . $attachment->contentType . '; ' . $nameParameter,
            'Content-Disposition: ' . $attachment->disposition . '; ' . $filenameParameter,
        ];

        if ($attachment->contentId !== null) {
            $headers[] = 'Content-ID: <' . $attachment->contentId . '>';
        }

        $headers[] = 'Content-Transfer-Encoding: base64';

        return implode("\r\n", $headers) . "\r\n\r\n" . HeaderEncoder::encodeBase64($content);
    }

    /**
     * @param list<string> $parts
     */
    private function buildMultipart(string $boundary, array $parts): string
    {
        $output = '';

        foreach ($parts as $part) {
            $output .= '--' . $boundary . "\r\n" . $part . "\r\n";
        }

        return $output . '--' . $boundary . "--\r\n";
    }

    private function generateBoundary(): string
    {
        return '=_renesans_' . bin2hex(random_bytes(16));
    }

    private function generateMessageId(Message $message): string
    {
        $email = $message->from->email;
        $atPosition = strrpos($email, '@');
        $domain = $atPosition === false ? 'localhost' : strtolower(substr($email, $atPosition + 1));

        if ($domain === '' || preg_match('/[^A-Za-z0-9.\-]/', $domain) === 1) {
            $domain = 'localhost';
        }

        return '<' . bin2hex(random_bytes(16)) . '@' . $domain . '>';
    }

}
