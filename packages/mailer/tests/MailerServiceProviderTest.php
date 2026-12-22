<?php

declare(strict_types=1);

namespace Renesans\Mailer\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Renesans\Application\Application;
use Renesans\Config\Config;
use Renesans\Config\Env;
use Renesans\Mailer\Address;
use Renesans\Mailer\Dkim\DkimCanonicalization;
use Renesans\Mailer\Dkim\DkimSigner;
use Renesans\Mailer\Exception\MailerException;
use Renesans\Mailer\Mailer;
use Renesans\Bindings\Mailer\MailerServiceProvider;
use Renesans\Mailer\MessageRenderer;
use Renesans\Mailer\Transport\LogTransport;
use Renesans\Mailer\Transport\MemoryTransport;
use Renesans\Mailer\Transport\NullTransport;
use Renesans\Mailer\Transport\SmtpAuthMethod;
use Renesans\Mailer\Transport\SmtpEncryption;
use Renesans\Mailer\Transport\SmtpTransport;
use Renesans\Mailer\Transport\TransportInterface;
use Stringable;
use Throwable;

final class MailerServiceProviderTest extends TestCase
{
    private static ?string $privateKeyPem = null;

    /**
     * @var list<string>
     */
    private array $paths = [];

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) {
            if (is_dir($path)) {
                $entries = scandir($path);

                if ($entries !== false) {
                    foreach ($entries as $entry) {
                        if ($entry === '.' || $entry === '..') {
                            continue;
                        }

                        $child = $path . '/' . $entry;

                        if (is_dir($child)) {
                            @rmdir($child);
                        } else {
                            @unlink($child);
                        }
                    }
                }

                @rmdir($path);
            }
        }

        $this->paths = [];
    }

    private function tempDirectory(): string
    {
        $path = sys_get_temp_dir() . '/renesans-mailer-provider-' . bin2hex(random_bytes(8));
        mkdir($path, 0777, true);
        $this->paths[] = $path;

        return $path;
    }

    private function privateKeyPem(): string
    {
        if (self::$privateKeyPem !== null) {
            return self::$privateKeyPem;
        }

        $key = openssl_pkey_new([
            'private_key_bits' => 1024,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);

        if ($key === false) {
            self::fail('Unable to generate RSA test key');
        }

        $pem = '';

        if (!openssl_pkey_export($key, $pem)) {
            self::fail('Unable to export RSA test key');
        }

        self::$privateKeyPem = $pem;

        return $pem;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function app(array $config = []): Application
    {
        $app = new Application($this->tempDirectory(), new Config($config), new Env());
        $app->register(new MailerServiceProvider());
        $app->boot();

        return $app;
    }

    #[Test]
    public function registersDefaultsWithoutConfiguration(): void
    {
        $app = $this->app();

        $mailer = $app->get(Mailer::class);
        self::assertInstanceOf(Mailer::class, $mailer);
        self::assertSame($mailer, $app->get(Mailer::class));
        self::assertInstanceOf(LogTransport::class, $mailer->transport());
        self::assertSame($mailer->transport(), $app->get(TransportInterface::class));
        self::assertInstanceOf(MessageRenderer::class, $mailer->getRenderer());
        self::assertSame($mailer->getRenderer(), $app->get(MessageRenderer::class));
        $defaultFrom = $mailer->getDefaultFrom();
        self::assertInstanceOf(Address::class, $defaultFrom);
        self::assertSame('no-reply@example.com', $defaultFrom->email);
        self::assertNull($defaultFrom->name);
        self::assertNull($mailer->getSigner());

        $mailer->message()
            ->to('user@example.com')
            ->subject('Default')
            ->text('Body')
            ->send();

        $app->shutdown();
    }

    #[Test]
    public function buildsMemoryTransportConfiguredFromAndDkimSigner(): void
    {
        $app = $this->app([
            'mailer' => [
                'driver' => 'memory',
                'from' => [
                    'address' => 'sender@example.com',
                    'name' => 'Sender Name',
                ],
                'dkim' => [
                    'domain' => 'example.com',
                    'selector' => 'mail',
                    'private_key' => $this->privateKeyPem(),
                    'headers' => ['From', 'To', 'Subject'],
                    'header_canonicalization' => 'simple',
                    'body_canonicalization' => 'relaxed',
                    'body_length' => 10,
                    'timestamp' => 1_700_000_000,
                    'expiration' => 1_700_086_400,
                ],
            ],
        ]);

        $mailer = $app->get(Mailer::class);
        self::assertInstanceOf(Mailer::class, $mailer);
        $transport = $mailer->transport();
        self::assertInstanceOf(MemoryTransport::class, $transport);
        self::assertSame($transport, $app->get(TransportInterface::class));
        $defaultFrom = $mailer->getDefaultFrom();
        self::assertInstanceOf(Address::class, $defaultFrom);
        self::assertSame('sender@example.com', $defaultFrom->email);
        self::assertSame('Sender Name', $defaultFrom->name);

        $signer = $mailer->getSigner();
        self::assertInstanceOf(DkimSigner::class, $signer);
        $options = $signer->getOptions();
        self::assertSame('example.com', $options->domain);
        self::assertSame('mail', $options->selector);
        self::assertSame(['From', 'To', 'Subject'], $options->headers);
        self::assertSame(DkimCanonicalization::Simple, $options->headerCanonicalization);
        self::assertSame(DkimCanonicalization::Relaxed, $options->bodyCanonicalization);
        self::assertSame(10, $options->bodyLength);
        self::assertSame(1_700_000_000, $options->timestamp);
        self::assertSame(1_700_086_400, $options->expiration);

        $mailer->message()
            ->to('user@example.com')
            ->subject('Signed')
            ->text('Body')
            ->send();

        self::assertSame(1, $transport->count());
        $mime = $transport->lastRendered();
        self::assertNotNull($mime);
        self::assertStringContainsString('DKIM-Signature:', $mime);
        self::assertStringContainsString('d=example.com', $mime);
        self::assertStringContainsString('l=10', $mime);

        $app->shutdown();
    }

    #[Test]
    public function supportsMemoryArrayNullAndLogDriversWithOptions(): void
    {
        foreach (['memory', 'array'] as $driver) {
            $app = $this->app(['mailer' => ['driver' => $driver]]);
            $mailer = $app->get(Mailer::class);
            self::assertInstanceOf(MemoryTransport::class, $mailer->transport());
            $app->shutdown();
        }

        $app = $this->app(['mailer' => ['driver' => 'null']]);
        $mailer = $app->get(Mailer::class);
        self::assertInstanceOf(NullTransport::class, $mailer->transport());
        $app->shutdown();

        $logger = new class () extends AbstractLogger {
            /**
             * @var list<array{level: mixed, message: string, context: array<array-key, mixed>}>
             */
            public array $records = [];

            /**
             * @param array<array-key, mixed> $context
             */
            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = [
                    'level' => $level,
                    'message' => (string) $message,
                    'context' => $context,
                ];
            }
        };
        $app = $this->app([
            'mail' => [
                'mailer' => 'log',
                'from' => [
                    'address' => 'legacy@example.com',
                    'name' => 'Legacy',
                ],
                'log' => [
                    'level' => 'warning',
                    'max_body_bytes' => 5,
                    'include_body' => true,
                    'logger' => $logger,
                ],
            ],
        ]);
        $mailer = $app->get(Mailer::class);
        self::assertInstanceOf(LogTransport::class, $mailer->transport());
        self::assertInstanceOf(Address::class, $mailer->getDefaultFrom());
        self::assertSame('legacy@example.com', $mailer->getDefaultFrom()->email);
        self::assertSame('Legacy', $mailer->getDefaultFrom()->name);

        $mailer->message()
            ->to('user@example.com')
            ->subject('Log')
            ->text('hello world')
            ->send();

        self::assertCount(1, $logger->records);
        self::assertSame('warning', $logger->records[0]['level']);
        self::assertSame('Mail sent', $logger->records[0]['message']);
        $context = $logger->records[0]['context'];
        self::assertSame('hello', $context['body']);
        self::assertSame(11, $context['body_bytes']);
        self::assertSame('legacy@example.com', $context['from']);

        $app->shutdown();
    }

    #[Test]
    public function supportsSmtpOptionsAndTlsConfiguration(): void
    {
        $app = $this->app([
            'mailer' => [
                'driver' => 'smtp',
                'smtp' => [
                    'host' => 'smtp.example.com',
                    'port' => 587,
                    'encryption' => 'starttls',
                    'auth_method' => 'plain',
                    'username' => 'smtp-user',
                    'password' => 'smtp-password',
                    'timeout' => 12.5,
                    'helo_domain' => 'app.example.com',
                    'max_response_line_bytes' => 2048,
                    'max_message_bytes' => 4096,
                    'tls' => [
                        'verify_peer' => false,
                        'verify_peer_name' => false,
                        'allow_self_signed' => true,
                        'peer_name' => 'smtp.example.com',
                    ],
                ],
            ],
        ]);

        $transport = $app->get(TransportInterface::class);
        self::assertInstanceOf(SmtpTransport::class, $transport);
        $options = $transport->getOptions();
        self::assertSame('smtp.example.com', $options->host);
        self::assertSame(587, $options->port);
        self::assertSame(SmtpEncryption::StartTls, $options->encryption);
        self::assertSame(SmtpAuthMethod::Plain, $options->authMethod);
        self::assertSame('smtp-user', $options->username);
        self::assertSame('smtp-password', $options->password);
        self::assertSame(12.5, $options->timeout);
        self::assertSame('app.example.com', $options->heloDomain);
        self::assertFalse($options->verifyPeer);
        self::assertFalse($options->verifyPeerName);
        self::assertTrue($options->allowSelfSigned);
        self::assertSame('smtp.example.com', $options->peerName);
        self::assertSame(2048, $options->maxResponseLineBytes);
        self::assertSame(4096, $options->maxMessageBytes);
        self::assertSame($app->get(MessageRenderer::class), $app->get(Mailer::class)->getRenderer());

        $app->shutdown();
    }

    #[Test]
    public function supportsTransportAndServiceOverrides(): void
    {
        $transport = new MemoryTransport();
        $app = $this->app([
            'mailer' => [
                'transport' => $transport,
                'from' => 'Custom <custom@example.com>',
            ],
        ]);
        $mailer = $app->get(Mailer::class);
        self::assertSame($transport, $mailer->transport());
        self::assertSame($transport, $app->get(TransportInterface::class));
        $defaultFrom = $mailer->getDefaultFrom();
        self::assertInstanceOf(Address::class, $defaultFrom);
        self::assertSame('Custom', $defaultFrom->name);
        self::assertSame('custom@example.com', $defaultFrom->email);
        $app->shutdown();

        $customTransport = new MemoryTransport();
        $customRenderer = new class () extends MessageRenderer {
            public function render(\Renesans\Mailer\Message $message): string
            {
                return "X-Custom: yes\r\n\r\n" . $message->textBody;
            }
        };
        $path = $this->tempDirectory();
        $app = new Application($path, new Config([
            'mailer' => [
                'driver' => 'smtp',
                'transport' => 'app.custom_transport',
            ],
        ]), new Env());
        $app->getContainer()->value('app.custom_transport', $customTransport);
        $app->getContainer()->value(TransportInterface::class, $customTransport);
        $app->getContainer()->value(MessageRenderer::class, $customRenderer);
        $app->register(new MailerServiceProvider());
        $app->boot();

        $mailer = $app->get(Mailer::class);
        self::assertInstanceOf(Mailer::class, $mailer);
        self::assertSame($customTransport, $mailer->transport());
        self::assertSame($customRenderer, $mailer->getRenderer());
        $mailer->message()->to('user@example.com')->subject('Custom')->text('Body')->send();
        self::assertStringStartsWith('X-Custom: yes', (string) $customTransport->lastRendered());
        $app->shutdown();
    }

    #[Test]
    public function supportsDisabledDkimAndPreRegisteredSigner(): void
    {
        $app = $this->app([
            'mailer' => [
                'driver' => 'null',
                'dkim' => false,
            ],
        ]);
        $mailer = $app->get(Mailer::class);
        self::assertInstanceOf(NullTransport::class, $mailer->transport());
        self::assertNull($mailer->getSigner());
        $app->shutdown();

        $signer = new DkimSigner(new \Renesans\Mailer\Dkim\DkimOptions(
            'example.com',
            'mail',
            $this->privateKeyPem(),
        ));
        $path = $this->tempDirectory();
        $app = new Application($path, new Config(['mailer' => ['driver' => 'memory']]), new Env());
        $app->getContainer()->value(DkimSigner::class, $signer);
        $app->register(new MailerServiceProvider());
        $app->boot();
        $mailer = $app->get(Mailer::class);
        self::assertInstanceOf(Mailer::class, $mailer);
        self::assertSame($signer, $mailer->getSigner());
        $app->shutdown();
    }

    #[Test]
    public function rejectsInvalidConfiguration(): void
    {
        $cases = [
            ['mailer' => 'invalid'],
            ['mail' => 'invalid'],
            ['mailer' => ['driver' => 123]],
            ['mailer' => ['driver' => '']],
            ['mailer' => ['driver' => 'unknown']],
            ['mailer' => ['transport' => 123]],
            ['mailer' => ['transport' => 'missing.transport']],
            ['mailer' => ['transport' => TransportInterface::class]],
            ['mailer' => ['from' => 123]],
            ['mailer' => ['from' => '']],
            ['mailer' => ['from' => ['address' => 'not-an-email']]],
            ['mailer' => ['from' => ['address' => '']]],
            ['mailer' => ['from' => ['address' => 'a@example.com', 'name' => 123]]],
            ['mailer' => ['driver' => 'memory', 'dkim' => 'invalid']],
            ['mailer' => ['driver' => 'memory', 'dkim' => ['enabled' => 'yes']]],
            ['mailer' => ['driver' => 'memory', 'dkim' => ['domain' => 'example.com']]],
            ['mailer' => ['driver' => 'memory', 'dkim' => ['domain' => 'bad domain', 'selector' => 'mail', 'private_key' => 'key']]],
            ['mailer' => ['driver' => 'memory', 'dkim' => ['domain' => 'example.com', 'selector' => 'mail', 'private_key' => 'not-a-key']]],
            ['mailer' => ['driver' => 'log', 'log' => 'invalid']],
            ['mailer' => ['driver' => 'log', 'log' => ['level' => 'verbose']]],
            ['mailer' => ['driver' => 'log', 'log' => ['level' => 123]]],
            ['mailer' => ['driver' => 'log', 'log' => ['max_body_bytes' => '5']]],
            ['mailer' => ['driver' => 'log', 'log' => ['include_body' => 'yes']]],
            ['mailer' => ['driver' => 'log', 'log' => ['logger' => 123]]],
            ['mailer' => ['driver' => 'log', 'log' => ['logger' => 'missing.logger']]],
            ['mailer' => ['driver' => 'smtp', 'smtp' => 'invalid']],
            ['mailer' => ['driver' => 'smtp', 'smtp' => ['host' => '']]],
            ['mailer' => ['driver' => 'smtp', 'smtp' => ['port' => '25']]],
            ['mailer' => ['driver' => 'smtp', 'smtp' => ['port' => 0]]],
            ['mailer' => ['driver' => 'smtp', 'smtp' => ['encryption' => 'bad']]],
            ['mailer' => ['driver' => 'smtp', 'smtp' => ['auth_method' => 'bad']]],
            ['mailer' => ['driver' => 'smtp', 'smtp' => ['timeout' => '10']]],
            ['mailer' => ['driver' => 'smtp', 'smtp' => ['tls' => 'invalid']]],
            ['mailer' => ['driver' => 'smtp', 'smtp' => ['tls' => ['verify_peer' => 'yes']]]],
            ['mailer' => ['driver' => 'smtp', 'smtp' => ['tls' => ['allow_self_signed' => 1]]]],
            ['mailer' => ['driver' => 'smtp', 'smtp' => ['ca_file' => '/nonexistent/ca.pem']]],
            ['mailer' => ['driver' => 'smtp', 'smtp' => ['max_response_line_bytes' => '2048']]],
            ['mailer' => ['driver' => 'smtp', 'smtp' => ['max_message_bytes' => '4096']]],
        ];

        foreach ($cases as $config) {
            $app = new Application($this->tempDirectory(), new Config($config), new Env());
            $app->register(new MailerServiceProvider());

            try {
                $app->boot();
                $app->get(Mailer::class);
                $app->get(TransportInterface::class);
                $app->get(DkimSigner::class);
                self::fail('Expected MailerException for config: ' . json_encode($config));
            } catch (MailerException) {
                $this->addToAssertionCount(1);
            } finally {
                if (!$app->isShutdown()) {
                    try {
                        $app->shutdown();
                    } catch (Throwable) {
                    }
                }
            }
        }
    }
}
