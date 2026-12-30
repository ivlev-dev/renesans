<?php

declare(strict_types=1);

namespace Renesans\Mailer\Tests;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Mailer\Address;
use Renesans\Mailer\Attachment;
use Renesans\Mailer\Dkim\DkimCanonicalization;
use Renesans\Mailer\Dkim\DkimOptions;
use Renesans\Mailer\Dkim\DkimSigner;
use Renesans\Mailer\Exception\DkimException;
use Renesans\Mailer\Mailer;
use Renesans\Mailer\Message;
use Renesans\Mailer\MessageRenderer;
use Renesans\Mailer\Transport\MemoryTransport;

final class DkimSignerTest extends TestCase
{
    /**
     * @var array{private: string, public: string, object: \OpenSSLAsymmetricKey}|null
     */
    private static ?array $keyPair = null;

    #[Test]
    public function signsMessageWithRelaxedRelaxedAndVerifiesCryptographically(): void
    {
        $keyPair = self::keyPair();
        $options = new DkimOptions('example.com', 'mail', $keyPair['private']);
        $signer = new DkimSigner($options);
        $mime = self::renderSampleMessage();
        $signed = $signer->sign($mime);

        self::assertStringStartsWith('DKIM-Signature: ', $signed);
        self::assertNotEmpty($mime);
        self::assertStringEndsWith($mime, $signed);
        self::assertCrlfOnly($signed);

        $result = self::verifyDkim($signed, $keyPair['public']);
        self::assertTrue($result['valid']);
        self::assertSame('relaxed/relaxed', $result['tags']['c']);
        self::assertSame('rsa-sha256', $result['tags']['a']);
        self::assertSame('example.com', $result['tags']['d']);
        self::assertSame('mail', $result['tags']['s']);
        self::assertSame('dns/txt', $result['tags']['q']);
        self::assertSame('1', $result['tags']['v']);
        self::assertSame('from:to:subject:date:message-id:mime-version:content-type', $result['tags']['h']);
        self::assertSame($options, $signer->getOptions());

        $dkimHeader = self::firstHeaderRaw($signed, 'DKIM-Signature');
        self::assertNotNull($dkimHeader);

        foreach (explode("\r\n", $dkimHeader) as $line) {
            self::assertLessThanOrEqual(78, strlen($line));
        }
    }

    #[Test]
    public function supportsAllCanonicalizationCombinations(): void
    {
        $keyPair = self::keyPair();
        $mime = self::renderSampleMessage();
        $combinations = [
            [DkimCanonicalization::Simple, DkimCanonicalization::Simple],
            [DkimCanonicalization::Simple, DkimCanonicalization::Relaxed],
            [DkimCanonicalization::Relaxed, DkimCanonicalization::Simple],
            [DkimCanonicalization::Relaxed, DkimCanonicalization::Relaxed],
        ];

        foreach ($combinations as [$headerCanon, $bodyCanon]) {
            $options = new DkimOptions(
                'example.com',
                'selector1',
                $keyPair['private'],
                headerCanonicalization: $headerCanon,
                bodyCanonicalization: $bodyCanon,
            );
            $signed = (new DkimSigner($options))->sign($mime);
            $result = self::verifyDkim($signed, $keyPair['public']);

            self::assertTrue($result['valid'], $headerCanon->value . '/' . $bodyCanon->value);
            self::assertSame($headerCanon->value . '/' . $bodyCanon->value, $result['tags']['c']);
        }
    }

    #[Test]
    public function verifiesHeadersWithFoldingAndTrailingWhitespace(): void
    {
        $keyPair = self::keyPair();
        $mime = "From: Sender <sender@example.com>\r\n"
            . "To: to@example.com\r\n"
            . "Subject:   Folded\r\n\t subject  \t value   \r\n"
            . "Date: Fri, 02 Jan 2026 03:04:05 +0000\r\n"
            . "Message-ID: <manual@example.com>\r\n"
            . "MIME-Version: 1.0\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\n"
            . "X-Odd:   value   with   spaces\t\r\n"
            . "\r\n"
            . "Body line with trailing spaces   \r\n"
            . "Second\tline  \r\n"
            . "\r\n"
            . "\r\n";

        foreach ([DkimCanonicalization::Simple, DkimCanonicalization::Relaxed] as $headerCanon) {
            $options = new DkimOptions(
                'example.com',
                'mail',
                $keyPair['private'],
                headers: ['From', 'Subject', 'Date', 'Message-ID', 'X-Odd'],
                headerCanonicalization: $headerCanon,
                bodyCanonicalization: DkimCanonicalization::Relaxed,
            );
            $signed = (new DkimSigner($options))->sign($mime);
            $result = self::verifyDkim($signed, $keyPair['public']);

            self::assertTrue($result['valid']);
            self::assertSame('from:subject:date:message-id:x-odd', $result['tags']['h']);
        }
    }

    #[Test]
    public function emptyBodyIsCanonicalizedAsSingleCrlf(): void
    {
        $keyPair = self::keyPair();
        $mime = "From: sender@example.com\r\n"
            . "To: to@example.com\r\n"
            . "Subject: Empty\r\n"
            . "Date: Fri, 02 Jan 2026 03:04:05 +0000\r\n"
            . "Message-ID: <empty@example.com>\r\n"
            . "MIME-Version: 1.0\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\n"
            . "\r\n";

        foreach ([DkimCanonicalization::Simple, DkimCanonicalization::Relaxed] as $bodyCanon) {
            $options = new DkimOptions(
                'example.com',
                'mail',
                $keyPair['private'],
                bodyCanonicalization: $bodyCanon,
            );
            $signed = (new DkimSigner($options))->sign($mime);
            $result = self::verifyDkim($signed, $keyPair['public']);

            self::assertTrue($result['valid']);
            self::assertSame(base64_encode(hash('sha256', "\r\n", true)), $result['tags']['bh']);
        }
    }

    #[Test]
    public function bodyCanonicalizationDifferenceChangesBodyHash(): void
    {
        $keyPair = self::keyPair();
        $mime = "From: sender@example.com\r\nTo: to@example.com\r\nSubject: s\r\n"
            . "Date: Fri, 02 Jan 2026 03:04:05 +0000\r\nMessage-ID: <b@example.com>\r\n"
            . "MIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\n"
            . "hello   world  \r\n\r\n\r\n";

        $simple = (new DkimSigner(new DkimOptions(
            'example.com',
            'mail',
            $keyPair['private'],
            bodyCanonicalization: DkimCanonicalization::Simple,
        )))->sign($mime);
        $relaxed = (new DkimSigner(new DkimOptions(
            'example.com',
            'mail',
            $keyPair['private'],
            bodyCanonicalization: DkimCanonicalization::Relaxed,
        )))->sign($mime);

        $simpleResult = self::verifyDkim($simple, $keyPair['public']);
        $relaxedResult = self::verifyDkim($relaxed, $keyPair['public']);

        self::assertTrue($simpleResult['valid']);
        self::assertTrue($relaxedResult['valid']);
        self::assertNotSame($simpleResult['tags']['bh'], $relaxedResult['tags']['bh']);
        self::assertSame(
            base64_encode(hash('sha256', "hello   world  \r\n", true)),
            $simpleResult['tags']['bh'],
        );
        self::assertSame(
            base64_encode(hash('sha256', "hello world\r\n", true)),
            $relaxedResult['tags']['bh'],
        );
    }

    #[Test]
    public function supportsCustomHeaderListBodyLengthAndTimestamps(): void
    {
        $keyPair = self::keyPair();
        $options = new DkimOptions(
            'example.com',
            'mail',
            $keyPair['private'],
            headers: ['From', 'Subject'],
            bodyLength: 5,
            timestamp: 1767323045,
            expiration: 1767326645,
        );
        $message = new Message(
            from: new Address('sender@example.com'),
            to: [new Address('to@example.com')],
            subject: 'body length',
            textBody: 'Hello world',
            messageId: '<length@example.com>',
            date: new DateTimeImmutable('2026-01-02 03:04:05 +0000'),
        );
        $signed = (new DkimSigner($options))->sign((new MessageRenderer())->render($message));
        $result = self::verifyDkim($signed, $keyPair['public']);

        self::assertTrue($result['valid']);
        self::assertSame('from:subject', $result['tags']['h']);
        self::assertSame('5', $result['tags']['l']);
        self::assertSame('1767323045', $result['tags']['t']);
        self::assertSame('1767326645', $result['tags']['x']);
        self::assertSame(base64_encode(hash('sha256', 'Hello', true)), $result['tags']['bh']);
    }

    #[Test]
    public function acceptsPrivateKeyFromFileAndObject(): void
    {
        $keyPair = self::keyPair();
        $path = tempnam(sys_get_temp_dir(), 'mailer-dkim-');

        if ($path === false) {
            self::fail('Unable to create temp key file');
        }

        file_put_contents($path, $keyPair['private']);

        try {
            $fromFile = new DkimOptions('example.com', 'mail', $path);
            $fromObject = new DkimOptions('example.com', 'mail', $keyPair['object']);
            $mime = self::renderSampleMessage();

            self::assertTrue(self::verifyDkim((new DkimSigner($fromFile))->sign($mime), $keyPair['public'])['valid']);
            self::assertTrue(self::verifyDkim((new DkimSigner($fromObject))->sign($mime), $keyPair['public'])['valid']);
        } finally {
            @unlink($path);
        }
    }

    #[Test]
    public function rejectsInvalidPrivateKeysAndOptions(): void
    {
        $keyPair = self::keyPair();
        $cases = [
            fn () => new DkimOptions('example.com', 'mail', 'not a key'),
            fn () => new DkimOptions('example.com', 'mail', '/nonexistent/key.pem'),
            fn () => new DkimOptions('bad domain', 'mail', $keyPair['private']),
            fn () => new DkimOptions('example.com', 'bad selector', $keyPair['private']),
            fn () => new DkimOptions('example.com', 'mail', $keyPair['private'], headers: []),
            fn () => new DkimOptions('example.com', 'mail', $keyPair['private'], headers: ['Bad Header']),
            fn () => new DkimOptions('example.com', 'mail', $keyPair['private'], bodyLength: -1),
            fn () => new DkimOptions('example.com', 'mail', $keyPair['private'], timestamp: 0),
            fn () => new DkimOptions('example.com', 'mail', $keyPair['private'], expiration: -5),
            fn () => new DkimOptions(
                'example.com',
                'mail',
                $keyPair['private'],
                timestamp: 100,
                expiration: 100,
            ),
        ];

        foreach ($cases as $case) {
            try {
                $case();
                self::fail('Expected DkimException');
            } catch (DkimException) {
                self::addToAssertionCount(1);
            }
        }

        $ecKey = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => 'prime256v1',
        ]);
        $ecPem = '';
        self::assertNotFalse($ecKey);
        self::assertTrue(openssl_pkey_export($ecKey, $ecPem));

        $this->expectException(DkimException::class);
        new DkimOptions('example.com', 'mail', $ecPem);
    }

    #[Test]
    public function signerRejectsMessagesWithoutHeadersSeparatorOrMatchingHeaders(): void
    {
        $keyPair = self::keyPair();
        $signer = new DkimSigner(new DkimOptions('example.com', 'mail', $keyPair['private']));

        try {
            $signer->sign('no separator here');
            self::fail('Expected DkimException');
        } catch (DkimException) {
            self::addToAssertionCount(1);
        }

        try {
            $signer->sign("X-Unknown: value\r\n\r\nbody");
            self::fail('Expected DkimException');
        } catch (DkimException) {
            self::addToAssertionCount(1);
        }
    }

    #[Test]
    public function mailerSendsSignedMimeAndMemoryTransportKeepsIt(): void
    {
        $keyPair = self::keyPair();
        $signer = new DkimSigner(new DkimOptions('example.com', 'mail', $keyPair['private']));
        $transport = new MemoryTransport();
        $mailer = new Mailer($transport, new Address('sender@example.com'), $signer);

        $mailer->message()
            ->to('to@example.com')
            ->bcc('hidden@example.com')
            ->subject('Signed mail')
            ->text('Signed body')
            ->attach(Attachment::fromString('data', 'file.txt', 'text/plain'))
            ->send();

        $mime = $transport->lastRendered();
        self::assertNotNull($mime);
        self::assertStringStartsWith('DKIM-Signature: ', $mime);
        self::assertTrue(self::verifyDkim($mime, $keyPair['public'])['valid']);
        self::assertStringNotContainsString('hidden@example.com', $mime);

        $message = $transport->last();
        self::assertNotNull($message);
        self::assertSame('hidden@example.com', $message->bcc[0]->email);
        $rerendered = $mailer->render($message);
        self::assertStringStartsWith('DKIM-Signature: ', $rerendered);
        self::assertTrue(self::verifyDkim($rerendered, $keyPair['public'])['valid']);
    }

    #[Test]
    public function relaxedBodyCanonicalizationHandlesWhitespaceOnlyLinesAndLeadingSpaces(): void
    {
        $keyPair = self::keyPair();
        $body = "  leading   text  \r\n \t \r\n  second   line \t\r\n\r\n";
        $mime = "From: sender@example.com\r\n"
            . "To: to@example.com\r\n"
            . "Subject: Whitespace\r\n"
            . "Date: Fri, 02 Jan 2026 03:04:05 +0000\r\n"
            . "Message-ID: <whitespace@example.com>\r\n"
            . "MIME-Version: 1.0\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\n"
            . "\r\n"
            . $body;
        $options = new DkimOptions(
            'example.com',
            'mail',
            $keyPair['private'],
            bodyCanonicalization: DkimCanonicalization::Relaxed,
        );
        $signed = (new DkimSigner($options))->sign($mime);
        $result = self::verifyDkim($signed, $keyPair['public']);

        self::assertTrue($result['valid']);
        self::assertSame(
            base64_encode(hash('sha256', " leading text\r\n\r\n second line\r\n", true)),
            $result['tags']['bh'],
        );
    }

    #[Test]
    public function signsDuplicateHeadersInRfc6376BottomUpOrder(): void
    {
        $keyPair = self::keyPair();
        $mime = "Received: from first.example by mx.example\r\n"
            . "Received: from second.example by mx.example\r\n"
            . "From: sender@example.com\r\n"
            . "To: to@example.com\r\n"
            . "Subject: First subject\r\n"
            . "Subject: Second subject\r\n"
            . "Date: Fri, 02 Jan 2026 03:04:05 +0000\r\n"
            . "Message-ID: <duplicate@example.com>\r\n"
            . "MIME-Version: 1.0\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\n"
            . "\r\n"
            . "Body\r\n";
        $signer = new DkimSigner(new DkimOptions(
            'example.com',
            'mail',
            $keyPair['private'],
            headers: ['From', 'Subject', 'Received'],
        ));

        $signed = $signer->sign($mime);
        $result = self::verifyDkim($signed, $keyPair['public']);

        self::assertTrue($result['valid']);
        self::assertSame('from:subject:subject:received:received', $result['tags']['h']);
        self::assertStringEndsWith($mime, $signed);
    }

    private static function renderSampleMessage(): string
    {
        $message = new Message(
            from: new Address('sender@example.com', 'Sender Name'),
            to: [new Address('to@example.com', 'Recipient')],
            cc: [new Address('cc@example.com')],
            subject: 'DKIM test Привет',
            textBody: "Hello   world  \r\nSecond line\r\n\r\n",
            htmlBody: '<p>HTML body</p>',
            attachments: [Attachment::fromString('file content', 'file.txt', 'text/plain')],
            messageId: '<sample@example.com>',
            date: new DateTimeImmutable('2026-01-02 03:04:05 +0000'),
        );

        return (new MessageRenderer())->render($message);
    }

    /**
     * @return array{private: string, public: string, object: \OpenSSLAsymmetricKey}
     */
    private static function keyPair(): array
    {
        if (self::$keyPair !== null) {
            return self::$keyPair;
        }

        $key = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);

        if ($key === false) {
            self::fail('Unable to generate RSA key');
        }

        $privatePem = '';

        if (!openssl_pkey_export($key, $privatePem)) {
            self::fail('Unable to export private key');
        }

        $details = openssl_pkey_get_details($key);

        if ($details === false || !isset($details['key']) || !is_string($details['key'])) {
            self::fail('Unable to extract public key');
        }

        self::$keyPair = ['private' => $privatePem, 'public' => $details['key'], 'object' => $key];

        return self::$keyPair;
    }

    /**
     * @return array{valid: bool, tags: array<string, string>}
     */
    private static function verifyDkim(string $signedMime, string $publicKey): array
    {
        $separator = strpos($signedMime, "\r\n\r\n");
        self::assertNotFalse($separator);
        $headerBlock = substr($signedMime, 0, $separator);
        $body = substr($signedMime, $separator + 4);
        $headers = self::parseRawHeaders($headerBlock);
        $dkimRaw = null;

        foreach ($headers as $header) {
            if (strcasecmp($header['name'], 'DKIM-Signature') === 0) {
                $dkimRaw = $header['raw'];
                break;
            }
        }

        self::assertNotNull($dkimRaw);
        $colon = strpos($dkimRaw, ':');
        self::assertNotFalse($colon);
        $value = substr($dkimRaw, $colon + 1);
        $unfolded = preg_replace('/\r\n(?=[ \t])/', '', $value) ?? $value;
        $tags = [];

        foreach (explode(';', $unfolded) as $part) {
            $part = trim($part);

            if ($part === '') {
                continue;
            }

            $equals = strpos($part, '=');
            self::assertNotFalse($equals);
            $tags[trim(substr($part, 0, $equals))] = trim(substr($part, $equals + 1));
        }

        $canon = $tags['c'] ?? 'simple/simple';
        [$headerCanon, $bodyCanon] = explode('/', $canon);

        $canonicalBody = self::canonicalizeBody($body, $bodyCanon);
        $bodyForHash = isset($tags['l']) ? substr($canonicalBody, 0, (int) $tags['l']) : $canonicalBody;
        $bodyHashValid = base64_encode(hash('sha256', $bodyForHash, true)) === ($tags['bh'] ?? '');
        $dataToSign = '';
        $headerNames = explode(':', $tags['h'] ?? '');
        $usedHeaders = [];

        foreach ($headerNames as $headerName) {
            $found = null;

            for ($index = count($headers) - 1; $index >= 0; $index--) {
                if (isset($usedHeaders[$index])) {
                    continue;
                }

                if (strcasecmp($headers[$index]['name'], $headerName) === 0) {
                    $found = $headers[$index]['raw'];
                    $usedHeaders[$index] = true;
                    break;
                }
            }

            self::assertNotNull($found, 'Signed header not found: ' . $headerName);
            $dataToSign .= self::canonicalizeHeader($found, $headerCanon) . "\r\n";
        }

        $bPosition = strrpos($dkimRaw, 'b=');
        self::assertNotFalse($bPosition);
        $unsignedDkimHeader = substr($dkimRaw, 0, $bPosition + 2);
        $dataToSign .= self::canonicalizeHeader($unsignedDkimHeader, $headerCanon);
        $valid = openssl_verify(
            $dataToSign,
            base64_decode($tags['b'] ?? '', true) ?: '',
            $publicKey,
            OPENSSL_ALGO_SHA256,
        ) === 1;

        return ['valid' => $valid && $bodyHashValid, 'tags' => $tags];
    }

    /**
     * @return list<array{name: string, raw: string}>
     */
    private static function parseRawHeaders(string $headerBlock): array
    {
        $headers = [];
        $current = null;

        foreach (explode("\r\n", $headerBlock) as $line) {
            if ($line !== '' && ($line[0] === ' ' || $line[0] === "\t")) {
                self::assertNotNull($current);
                $current['raw'] .= "\r\n" . $line;

                continue;
            }

            if ($current !== null) {
                $headers[] = $current;
            }

            $colon = strpos($line, ':');
            self::assertNotFalse($colon);
            $current = [
                'name' => trim(substr($line, 0, $colon)),
                'raw' => $line,
            ];
        }

        $headers[] = $current;

        return $headers;
    }

    private static function canonicalizeHeader(string $raw, string $canonicalization): string
    {
        if ($canonicalization === 'simple') {
            return $raw;
        }

        $colon = strpos($raw, ':');
        self::assertNotFalse($colon);
        $name = strtolower(trim(substr($raw, 0, $colon)));
        $value = substr($raw, $colon + 1);
        $value = preg_replace('/\r\n(?=[ \t])/', '', $value) ?? $value;
        $value = preg_replace('/[ \t]+/', ' ', $value) ?? $value;
        $value = trim($value, " \t");

        return $name . ':' . $value;
    }

    private static function canonicalizeBody(string $body, string $canonicalization): string
    {
        $normalized = preg_replace('/\r\n|\r|\n/', "\r\n", $body) ?? $body;

        if ($canonicalization === 'simple') {
            $stripped = preg_replace('/(?:\r\n)+$/', '', $normalized) ?? $normalized;

            return $stripped === '' ? "\r\n" : $stripped . "\r\n";
        }

        $processed = [];

        foreach (explode("\r\n", $normalized) as $line) {
            $line = preg_replace('/[ \t]+/', ' ', $line) ?? $line;
            $processed[] = rtrim($line, " \t");
        }

        $stripped = preg_replace('/(?:\r\n)+$/', '', implode("\r\n", $processed)) ?? '';

        return $stripped === '' ? "\r\n" : $stripped . "\r\n";
    }

    private static function firstHeaderRaw(string $mime, string $name): ?string
    {
        $separator = strpos($mime, "\r\n\r\n");
        self::assertNotFalse($separator);
        $headers = self::parseRawHeaders(substr($mime, 0, $separator));

        foreach ($headers as $header) {
            if (strcasecmp($header['name'], $name) === 0) {
                return $header['raw'];
            }
        }

        return null;
    }

    private static function assertCrlfOnly(string $value): void
    {
        $withoutCrlf = str_replace("\r\n", '', $value);
        self::assertStringNotContainsString("\n", $withoutCrlf);
        self::assertStringNotContainsString("\r", $withoutCrlf);
    }
}
