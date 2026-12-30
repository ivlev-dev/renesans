<?php

declare(strict_types=1);

namespace Renesans\Mailer\Dkim;

use OpenSSLAsymmetricKey;
use Renesans\Mailer\Exception\DkimException;
use Renesans\Mailer\Internal\HeaderEncoder;

final class DkimSigner
{
    private readonly OpenSSLAsymmetricKey $privateKey;

    public function __construct(private readonly DkimOptions $options)
    {
        // Invalid key/certificate material is expected input; failure is reported via false.
        $key = @openssl_pkey_get_private($options->privateKey);

        if ($key === false) {
            throw new DkimException('Invalid DKIM private key');
        }

        $this->privateKey = $key;
    }

    public function getOptions(): DkimOptions
    {
        return $this->options;
    }

    public function sign(string $mime): string
    {
        $separator = strpos($mime, "\r\n\r\n");

        if ($separator === false) {
            throw new DkimException('MIME message has no header/body separator');
        }

        $headerBlock = substr($mime, 0, $separator);
        $body = substr($mime, $separator + 4);
        $parsedHeaders = $this->parseHeaders($headerBlock);
        $headersByName = [];

        foreach ($parsedHeaders as $parsedHeader) {
            $lowerName = strtolower($parsedHeader['name']);
            $headersByName[$lowerName][] = $parsedHeader;
        }

        $selectedHeaders = [];
        $selectedNames = [];

        foreach ($this->options->headers as $requestedName) {
            $lowerName = strtolower($requestedName);

            if (!isset($headersByName[$lowerName])) {
                continue;
            }

            for ($index = count($headersByName[$lowerName]) - 1; $index >= 0; $index--) {
                $selectedHeaders[] = $headersByName[$lowerName][$index];
                $selectedNames[] = $lowerName;
            }
        }

        if ($selectedHeaders === []) {
            throw new DkimException('No DKIM headers found in message');
        }

        $canonicalBody = $this->canonicalizeBody($body);
        $hashBody = $this->options->bodyLength === false
            ? $canonicalBody
            : substr($canonicalBody, 0, $this->options->bodyLength);
        $bodyHash = base64_encode(hash('sha256', $hashBody, true));

        $tags = [
            'v=1',
            'a=rsa-sha256',
            'c=' . $this->options->headerCanonicalization->value . '/' . $this->options->bodyCanonicalization->value,
            'd=' . $this->options->domain,
            's=' . $this->options->selector,
            'q=dns/txt',
        ];

        if ($this->options->timestamp !== null) {
            $tags[] = 't=' . $this->options->timestamp;
        }

        if ($this->options->expiration !== null) {
            $tags[] = 'x=' . $this->options->expiration;
        }

        $tags[] = 'h=' . implode(':', $selectedNames);

        if ($this->options->bodyLength !== false) {
            $tags[] = 'l=' . $this->options->bodyLength;
        }

        $tags[] = 'bh=' . $bodyHash;

        $folded = HeaderEncoder::foldHeader('DKIM-Signature', implode('; ', $tags) . ';', 78) . "\r\n b=";
        $dataToSign = '';

        foreach ($selectedHeaders as $selectedHeader) {
            $dataToSign .= $this->canonicalizeHeader($selectedHeader['raw']) . "\r\n";
        }

        $signatureHeaderCanonical = $this->canonicalizeHeader($folded);
        $dataToSign .= $signatureHeaderCanonical;
        $signature = '';

        if (!openssl_sign($dataToSign, $signature, $this->privateKey, OPENSSL_ALGO_SHA256)) {
            throw new DkimException('Unable to create DKIM signature');
        }

        $encodedSignature = base64_encode($signature);
        $signatureLength = strlen($encodedSignature);
        $finalHeader = $folded . substr($encodedSignature, 0, 75);

        for ($offset = 75; $offset < $signatureLength; $offset += 75) {
            $finalHeader .= "\r\n " . substr($encodedSignature, $offset, 75);
        }

        return $finalHeader . "\r\n" . $mime;
    }

    /**
     * @return list<array{name: string, raw: string}>
     */
    private function parseHeaders(string $headerBlock): array
    {
        $lines = explode("\r\n", $headerBlock);
        $parsed = [];
        $currentRaw = null;
        $currentName = '';

        foreach ($lines as $line) {
            if ($line !== '' && ($line[0] === ' ' || $line[0] === "\t")) {
                if ($currentRaw === null) {
                    throw new DkimException('Malformed MIME header folding');
                }

                $currentRaw .= "\r\n" . $line;

                continue;
            }

            if ($currentRaw !== null) {
                $parsed[] = ['name' => $currentName, 'raw' => $currentRaw];
            }

            $colon = strpos($line, ':');

            if ($colon === false) {
                throw new DkimException('Malformed MIME header');
            }

            $name = trim(substr($line, 0, $colon));

            if ($name === '') {
                throw new DkimException('Malformed MIME header name');
            }

            $currentRaw = $line;
            $currentName = $name;
        }

        $parsed[] = ['name' => $currentName, 'raw' => $currentRaw];

        return $parsed;
    }

    private function canonicalizeHeader(string $rawHeader): string
    {
        if ($this->options->headerCanonicalization === DkimCanonicalization::Simple) {
            return $rawHeader;
        }

        $colon = strpos($rawHeader, ':');

        if ($colon === false) {
            throw new DkimException('Malformed header for DKIM canonicalization');
        }

        $name = strtolower(trim(substr($rawHeader, 0, $colon)));
        $value = substr($rawHeader, $colon + 1);

        if (str_contains($value, "\r\n")) {
            $value = preg_replace('/\r\n(?=[ \t])/', '', $value) ?? $value;
        }

        if (str_contains($value, "\t") || str_contains($value, '  ')) {
            $value = preg_replace('/[ \t]+/', ' ', $value) ?? $value;
        }

        $value = trim($value, " \t");

        return $name . ':' . $value;
    }

    private function canonicalizeBody(string $body): string
    {
        $normalized = HeaderEncoder::normalizeCrlf($body);

        if ($this->options->bodyCanonicalization === DkimCanonicalization::Simple) {
            $stripped = str_ends_with($normalized, "\r\n")
                ? (preg_replace('/(?:\r\n)+$/', '', $normalized) ?? $normalized)
                : $normalized;

            if ($stripped === '') {
                return "\r\n";
            }

            return $stripped . "\r\n";
        }

        $collapsed = str_contains($normalized, "\t") || str_contains($normalized, '  ')
            ? (preg_replace('/[ \t]+/', ' ', $normalized) ?? $normalized)
            : $normalized;
        $hasTrailingWhitespace = str_contains($collapsed, " \r\n")
            || str_contains($collapsed, "\t\r\n")
            || str_ends_with($collapsed, ' ')
            || str_ends_with($collapsed, "\t");
        $trimmed = $hasTrailingWhitespace
            ? (preg_replace('/ (?=\r\n|$)/', '', $collapsed) ?? $collapsed)
            : $collapsed;
        $stripped = str_ends_with($trimmed, "\r\n")
            ? (preg_replace('/(?:\r\n)+$/', '', $trimmed) ?? $trimmed)
            : $trimmed;

        if ($stripped === '') {
            return "\r\n";
        }

        return $stripped . "\r\n";
    }
}
