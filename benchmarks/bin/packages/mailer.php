<?php

declare(strict_types=1);

use Psr\Log\NullLogger;
use Renesans\Mailer\Address;
use Renesans\Mailer\Attachment;
use Renesans\Mailer\Dkim\DkimCanonicalization;
use Renesans\Mailer\Dkim\DkimOptions;
use Renesans\Mailer\Dkim\DkimSigner;
use Renesans\Mailer\Message;
use Renesans\Mailer\MessageBuilder;
use Renesans\Mailer\MessageRenderer;
use Renesans\Mailer\Tests\Support\SmtpTestServer;
use Renesans\Mailer\Transport\LogTransport;
use Renesans\Mailer\Transport\MemoryTransport;
use Renesans\Mailer\Transport\SmtpOptions;
use Renesans\Mailer\Transport\SmtpTransport;

ini_set('display_errors', '0');
error_reporting(E_ALL);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 3) . '/vendor/autoload.php';

$quick = in_array('--quick', $argv, true);
$budget = $quick ? 0.12 : 0.4;
$warmup = 100;

$emit = static function (array $record): void {
    echo json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
};

$runBench = static function (string $name, string $package, string $notes, callable $operation) use ($budget, $warmup, $emit): void {
    try {
        for ($i = 0; $i < $warmup; $i++) {
            $operation();
        }

        $ops = 0;
        $elapsedNs = 0;
        $chunk = 32;

        while ($elapsedNs < (int) ($budget * 1_000_000_000)) {
            $start = hrtime(true);

            for ($i = 0; $i < $chunk; $i++) {
                $operation();
            }

            $elapsedNs += hrtime(true) - $start;
            $ops += $chunk;
            $chunk = min($chunk * 2, 8192);
        }

        $seconds = $elapsedNs / 1_000_000_000;
        $emit([
            'benchmark' => $name,
            'package' => $package,
            'ops' => $ops,
            'seconds' => $seconds,
            'ops_per_sec' => $seconds > 0.0 ? $ops / $seconds : 0.0,
            'rtt_avg_ms' => null,
            'rtt_p99_ms' => null,
            'memory_peak_bytes' => memory_get_peak_usage(true),
            'notes' => $notes,
        ]);
    } catch (Throwable $error) {
        $emit([
            'benchmark' => $name,
            'package' => $package,
            'skipped' => true,
            'reason' => $error::class . ': ' . $error->getMessage(),
            'notes' => $notes,
        ]);
    }
};

$renderer = new MessageRenderer();
$date = new DateTimeImmutable('2026-01-02 03:04:05 +0000');
$from = new Address('sender@example.com', 'Sender Name');
$to = new Address('recipient@example.com', 'Recipient');

$simpleMessage = new Message(
    from: $from,
    to: [$to],
    subject: 'Simple subject',
    textBody: "Hello world\r\nThis is a simple plain text message.",
    messageId: '<simple@example.com>',
    date: $date,
);

$alternativeMessage = new Message(
    from: $from,
    to: [$to],
    cc: [new Address('copy@example.com')],
    subject: 'Alternative subject Привет',
    textBody: "Plain text part\r\nWith unicode: Привет мир",
    htmlBody: '<html><body><p>HTML part</p><a href="https://example.com/reset?token=abc">reset</a></body></html>',
    messageId: '<alternative@example.com>',
    date: $date,
);

$attachmentMessage = new Message(
    from: $from,
    to: [$to],
    subject: 'Attachments',
    textBody: 'See attached files',
    attachments: [
        Attachment::fromString(str_repeat('binary-data-', 512), 'report.bin', 'application/octet-stream'),
        Attachment::fromString(str_repeat('text-content-', 512), 'notes.txt', 'text/plain'),
    ],
    messageId: '<attachments@example.com>',
    date: $date,
);

$largeAsciiMessage = new Message(
    from: $from,
    to: [$to],
    subject: 'Large ASCII',
    textBody: str_repeat("Large body line with ascii characters only.\r\n", 800),
    messageId: '<large-ascii@example.com>',
    date: $date,
);

$largeQuotedPrintableMessage = new Message(
    from: $from,
    to: [$to],
    subject: 'Large unicode',
    textBody: str_repeat("Большое тело письма с юникодом и спецсимволами = <tag>.\r\n", 400),
    messageId: '<large-qp@example.com>',
    date: $date,
);

$runBench('mailer_render_text_simple', 'mailer', 'MessageRenderer simple text message', static function () use ($renderer, $simpleMessage): void {
    $renderer->render($simpleMessage);
});

$runBench('mailer_render_multipart_alternative', 'mailer', 'MessageRenderer multipart/alternative text+html', static function () use ($renderer, $alternativeMessage): void {
    $renderer->render($alternativeMessage);
});

$runBench('mailer_render_attachments_2', 'mailer', 'MessageRenderer text + 2 base64 attachments', static function () use ($renderer, $attachmentMessage): void {
    $renderer->render($attachmentMessage);
});

$runBench('mailer_render_large_7bit', 'mailer', 'MessageRenderer large 7bit ASCII body', static function () use ($renderer, $largeAsciiMessage): void {
    $renderer->render($largeAsciiMessage);
});

$runBench('mailer_render_large_quoted_printable', 'mailer', 'MessageRenderer large UTF-8 quoted-printable body', static function () use ($renderer, $largeQuotedPrintableMessage): void {
    $renderer->render($largeQuotedPrintableMessage);
});

$runBench('mailer_address_validate_format', 'mailer', 'Address validation + ASCII format', static function (): void {
    $address = new Address('User.Name+tag@Example.COM', 'John Doe');
    $address->format();
});

$runBench('mailer_address_unicode_format', 'mailer', 'Address validation + encoded-word format', static function (): void {
    $address = new Address('ivan@example.com', 'Иван Иванов');
    $address->format();
});

$privateKey = openssl_pkey_new([
    'private_key_bits' => 2048,
    'private_key_type' => OPENSSL_KEYTYPE_RSA,
]);

if ($privateKey === false) {
    throw new RuntimeException('Unable to generate RSA key');
}

$privatePem = '';

if (!openssl_pkey_export($privateKey, $privatePem)) {
    throw new RuntimeException('Unable to export RSA key');
}

$dkimSigner = new DkimSigner(new DkimOptions(
    'example.com',
    'mail',
    $privatePem,
    headers: ['From', 'To', 'Subject', 'Date', 'Message-ID', 'MIME-Version', 'Content-Type', 'X-Custom'],
    headerCanonicalization: DkimCanonicalization::Relaxed,
    bodyCanonicalization: DkimCanonicalization::Relaxed,
));

$dkimMime = "From: Sender <sender@example.com>\r\n"
    . "To: recipient@example.com\r\n"
    . "Subject: DKIM benchmark\r\n"
    . "Date: Fri, 02 Jan 2026 03:04:05 +0000\r\n"
    . "Message-ID: <dkim@example.com>\r\n"
    . "MIME-Version: 1.0\r\n"
    . "Content-Type: text/plain; charset=UTF-8\r\n"
    . "X-Custom: value\r\n"
    . "\r\n"
    . "Hello DKIM world\r\nSecond line\r\n";

$runBench('mailer_dkim_sign_rsa2048', 'mailer', 'DkimSigner::sign RSA-2048 relaxed/relaxed 8 headers', static function () use ($dkimSigner, $dkimMime): void {
    $dkimSigner->sign($dkimMime);
});

$memoryTransport = new MemoryTransport();
$runBench('mailer_memory_transport_send', 'mailer', 'MemoryTransport::send with pre-rendered MIME', static function () use ($memoryTransport, $simpleMessage): void {
    $memoryTransport->send($simpleMessage, "Subject: cached\r\n\r\nbody");
});

$logTransport = new LogTransport(new NullLogger());
$runBench('mailer_log_transport_send', 'mailer', 'LogTransport::send with NullLogger and pre-rendered MIME', static function () use ($logTransport, $simpleMessage): void {
    $logTransport->send($simpleMessage, "Subject: cached\r\n\r\nbody");
});

$runBench('mailer_message_builder_build', 'mailer', 'MessageBuilder chain + build', static function (): void {
    (new MessageBuilder(new Address('sender@example.com', 'Sender')))
        ->to('recipient@example.com', 'Recipient')
        ->cc('copy@example.com')
        ->subject('Builder subject')
        ->text('Plain body')
        ->html('<p>HTML body</p>')
        ->attachData('attachment', 'file.txt', 'text/plain')
        ->header('X-Custom', 'value')
        ->build();
});

$smtpServer = new SmtpTestServer();

try {
    $smtpTransport = new SmtpTransport(new SmtpOptions('127.0.0.1', $smtpServer->port, timeout: 5.0));
    $smtpMessage = new Message(
        from: new Address('sender@example.com'),
        to: [new Address('recipient@example.com')],
        subject: 'SMTP benchmark',
        textBody: 'Hello SMTP',
        messageId: '<smtp@example.com>',
        date: $date,
    );

    $runBench('mailer_smtp_transport_send', 'mailer', 'SmtpTransport sync fallback to local fake SMTP server', static function () use ($smtpTransport, $smtpMessage): void {
        $smtpTransport->send($smtpMessage);
    });
} finally {
    $smtpServer->cleanup();
}
