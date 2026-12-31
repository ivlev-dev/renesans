<?php

declare(strict_types=1);

namespace Renesans\Mailer\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Coroutine\Future;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Mailer\Address;
use Renesans\Mailer\Exception\SmtpException;
use Renesans\Mailer\Exception\TransportException;
use Renesans\Mailer\Message;
use Renesans\Mailer\Tests\Support\SmtpTestServer;
use Renesans\Mailer\Transport\SmtpAuthMethod;
use Renesans\Mailer\Transport\SmtpEncryption;
use Renesans\Mailer\Transport\SmtpOptions;
use Renesans\Mailer\Transport\SmtpTransport;
use Time\Duration;

use function Renesans\Coroutine\async;

final class SmtpTransportTest extends TestCase
{
    private EventLoop $loop;

    /**
     * @var list<SmtpTestServer>
     */
    private array $servers = [];

    protected function setUp(): void
    {
        $this->loop = new EventLoop();
        Loop::set($this->loop);
    }

    protected function tearDown(): void
    {
        foreach ($this->servers as $server) {
            $server->cleanup();
        }

        $this->servers = [];
        Loop::reset();
    }

    #[Test]
    public function sendsMessageWithAuthPlainMultipleRecipientsAndDotStuffing(): void
    {
        $server = $this->startServer([
            'auth' => ['PLAIN', 'LOGIN'],
            'username' => 'user',
            'password' => 'secret',
        ]);
        $transport = new SmtpTransport(new SmtpOptions(
            host: '127.0.0.1',
            port: $server->port,
            username: 'user',
            password: 'secret',
            timeout: 2.0,
            heloDomain: 'client.test',
            allowInsecureAuth: true,
        ));
        $message = new Message(
            from: new Address('sender@example.com', 'Sender'),
            to: [new Address('to@example.com'), new Address('to2@example.com')],
            cc: [new Address('cc@example.com')],
            bcc: [new Address('hidden@example.com')],
            subject: 'SMTP test',
            textBody: ".first\r\nnormal\r\n..double\r\n.\r\nend",
        );

        $transport->send($message);

        $commands = $server->commands();
        self::assertSame('EHLO client.test', $commands[0]);
        self::assertStringStartsWith('AUTH PLAIN ', $commands[1]);
        $payload = base64_decode(substr($commands[1], strlen('AUTH PLAIN ')), true);
        self::assertSame("\0user\0secret", $payload);
        self::assertSame('MAIL FROM:<sender@example.com>', $commands[2]);
        self::assertSame('RCPT TO:<to@example.com>', $commands[3]);
        self::assertSame('RCPT TO:<to2@example.com>', $commands[4]);
        self::assertSame('RCPT TO:<cc@example.com>', $commands[5]);
        self::assertSame('RCPT TO:<hidden@example.com>', $commands[6]);
        self::assertSame('DATA', $commands[7]);
        self::assertSame('QUIT', $commands[8]);

        $data = $server->data();
        self::assertNotNull($data);
        self::assertStringContainsString("\r\n\r\n..first\r\nnormal\r\n...double\r\n..\r\nend\r\n", $data);
        self::assertStringNotContainsString('hidden@example.com', $data);
        self::assertStringNotContainsString('Bcc:', $data);
        self::assertStringContainsString('Subject: SMTP test', $data);
    }

    #[Test]
    public function usesSenderAddressInEnvelopeFrom(): void
    {
        $server = $this->startServer();
        $transport = new SmtpTransport(new SmtpOptions('127.0.0.1', $server->port, timeout: 2.0, heloDomain: 'client.test'));
        $message = new Message(
            from: new Address('from@example.com'),
            sender: new Address('bounce@example.com'),
            to: [new Address('to@example.com')],
            textBody: 'body',
        );

        $transport->send($message);

        self::assertContains('MAIL FROM:<bounce@example.com>', $server->commands());
        self::assertStringContainsString('Sender: bounce@example.com', (string) $server->data());
    }

    #[Test]
    public function authenticatesWithLoginWhenOnlyLoginIsAdvertised(): void
    {
        $server = $this->startServer([
            'auth' => ['LOGIN'],
            'username' => 'login-user',
            'password' => 'login-pass',
        ]);
        $transport = new SmtpTransport(new SmtpOptions(
            host: '127.0.0.1',
            port: $server->port,
            username: 'login-user',
            password: 'login-pass',
            timeout: 2.0,
            heloDomain: 'client.test',
            allowInsecureAuth: true,
        ));

        $transport->send(self::simpleMessage());

        $commands = $server->commands();
        self::assertSame('AUTH LOGIN', $commands[1]);
        self::assertSame(base64_encode('login-user'), $commands[2]);
        self::assertSame(base64_encode('login-pass'), $commands[3]);
        self::assertSame('MAIL FROM:<sender@example.com>', $commands[4]);
    }

    #[Test]
    public function supportsExplicitLoginAuthMethod(): void
    {
        $server = $this->startServer([
            'auth' => ['PLAIN', 'LOGIN'],
            'username' => 'user',
            'password' => 'pass',
        ]);
        $transport = new SmtpTransport(new SmtpOptions(
            host: '127.0.0.1',
            port: $server->port,
            username: 'user',
            password: 'pass',
            authMethod: SmtpAuthMethod::Login,
            timeout: 2.0,
            heloDomain: 'client.test',
            allowInsecureAuth: true,
        ));

        $transport->send(self::simpleMessage());

        self::assertContains('AUTH LOGIN', $server->commands());
    }

    #[Test]
    public function supportsAuthPlainChallengeResponse(): void
    {
        $server = $this->startServer([
            'auth' => ['PLAIN'],
            'username' => 'user',
            'password' => 'pass',
            'plain_challenge' => true,
        ]);
        $transport = new SmtpTransport(new SmtpOptions(
            host: '127.0.0.1',
            port: $server->port,
            username: 'user',
            password: 'pass',
            authMethod: SmtpAuthMethod::Plain,
            timeout: 2.0,
            heloDomain: 'client.test',
            allowInsecureAuth: true,
        ));

        $transport->send(self::simpleMessage());

        $commands = $server->commands();
        self::assertStringStartsWith('AUTH PLAIN ', $commands[1]);
        self::assertSame(base64_encode("\0user\0pass"), $commands[2]);
        self::assertSame('MAIL FROM:<sender@example.com>', $commands[3]);
    }

    #[Test]
    public function rejectsPlaintextAuthByDefault(): void
    {
        $password = 'SuperSecretPassword123';
        $server = $this->startServer([
            'auth' => ['PLAIN', 'LOGIN'],
            'username' => 'user',
            'password' => $password,
        ]);
        $options = new SmtpOptions(
            host: '127.0.0.1',
            port: $server->port,
            username: 'user',
            password: $password,
            timeout: 2.0,
            heloDomain: 'client.test',
        );
        self::assertFalse($options->allowInsecureAuth);

        $transport = new SmtpTransport($options);

        try {
            $transport->send(self::simpleMessage());
            self::fail('Expected SmtpException');
        } catch (SmtpException $error) {
            self::assertSame('AUTH', $error->getStage());
            self::assertNull($error->getResponseCode());
            self::assertStringContainsString('unencrypted connection', $error->getMessage());
            self::assertStringContainsString('allowInsecureAuth', $error->getMessage());
            self::assertStringNotContainsString($password, $error->getMessage());
        }

        self::assertSame([], $server->commands());
        self::assertNull($server->data());
    }

    #[Test]
    public function allowsPlaintextAuthWithExplicitOptIn(): void
    {
        $server = $this->startServer([
            'auth' => ['PLAIN'],
            'username' => 'user',
            'password' => 'pass',
        ]);
        $transport = new SmtpTransport(new SmtpOptions(
            host: '127.0.0.1',
            port: $server->port,
            username: 'user',
            password: 'pass',
            timeout: 2.0,
            heloDomain: 'client.test',
            allowInsecureAuth: true,
        ));

        self::assertTrue($transport->getOptions()->allowInsecureAuth);
        $transport->send(self::simpleMessage());

        $commands = $server->commands();
        self::assertStringStartsWith('AUTH PLAIN ', $commands[1]);
        self::assertContains('MAIL FROM:<sender@example.com>', $commands);
        self::assertNotNull($server->data());
    }

    #[Test]
    public function authFailureThrowsSmtpExceptionWithoutLeakingPassword(): void
    {
        $password = 'SuperSecretPassword123';
        $server = $this->startServer([
            'auth' => ['PLAIN'],
            'auth_fail' => true,
        ]);
        $transport = new SmtpTransport(new SmtpOptions(
            host: '127.0.0.1',
            port: $server->port,
            username: 'user',
            password: $password,
            timeout: 2.0,
            heloDomain: 'client.test',
            allowInsecureAuth: true,
        ));

        try {
            $transport->send(self::simpleMessage());
            self::fail('Expected SmtpException');
        } catch (SmtpException $error) {
            self::assertSame(535, $error->getResponseCode());
            self::assertSame('AUTH', $error->getStage());
            self::assertStringContainsString('535', $error->getMessage());
            self::assertStringNotContainsString($password, $error->getMessage());
            self::assertStringNotContainsString(base64_encode("\0user\0" . $password), $error->getMessage());
            self::assertStringNotContainsString(base64_encode($password), $error->getMessage());
        }

        self::assertNotContains('MAIL FROM:<sender@example.com>', $server->commands());
    }

    #[Test]
    public function doesNotAuthenticateWithoutUsernameOrWithAuthMethodNone(): void
    {
        $server = $this->startServer(['auth' => ['PLAIN'], 'auth_fail' => true]);
        $transport = new SmtpTransport(new SmtpOptions(
            host: '127.0.0.1',
            port: $server->port,
            timeout: 2.0,
            heloDomain: 'client.test',
        ));
        $transport->send(self::simpleMessage());
        self::assertSame([], array_values(array_filter(
            $server->commands(),
            static fn (string $command): bool => str_starts_with($command, 'AUTH'),
        )));

        $server2 = $this->startServer(['auth' => ['PLAIN'], 'auth_fail' => true]);
        $transport2 = new SmtpTransport(new SmtpOptions(
            host: '127.0.0.1',
            port: $server2->port,
            username: 'user',
            password: 'pass',
            authMethod: SmtpAuthMethod::None,
            timeout: 2.0,
            heloDomain: 'client.test',
        ));
        $transport2->send(self::simpleMessage());
        self::assertNotContains('AUTH PLAIN', array_map(
            static fn (string $command): string => substr($command, 0, 10),
            $server2->commands(),
        ));
        self::assertContains('MAIL FROM:<sender@example.com>', $server2->commands());
    }

    #[Test]
    public function throwsWhenAuthIsRequestedButNotAdvertisedOrUnsupported(): void
    {
        $server = $this->startServer(['auth' => null]);
        $transport = new SmtpTransport(new SmtpOptions(
            host: '127.0.0.1',
            port: $server->port,
            username: 'user',
            password: 'secret',
            timeout: 2.0,
            heloDomain: 'client.test',
            allowInsecureAuth: true,
        ));

        try {
            $transport->send(self::simpleMessage());
            self::fail('Expected SmtpException');
        } catch (SmtpException $error) {
            self::assertSame('AUTH', $error->getStage());
            self::assertNull($error->getResponseCode());
            self::assertStringContainsString('does not advertise AUTH', $error->getMessage());
            self::assertStringNotContainsString('secret', $error->getMessage());
        }

        $server2 = $this->startServer(['auth' => ['LOGIN']]);
        $transport2 = new SmtpTransport(new SmtpOptions(
            host: '127.0.0.1',
            port: $server2->port,
            username: 'user',
            password: 'secret',
            authMethod: SmtpAuthMethod::Plain,
            timeout: 2.0,
            heloDomain: 'client.test',
            allowInsecureAuth: true,
        ));

        try {
            $transport2->send(self::simpleMessage());
            self::fail('Expected SmtpException');
        } catch (SmtpException $error) {
            self::assertSame('AUTH', $error->getStage());
            self::assertStringContainsString('AUTH PLAIN', $error->getMessage());
        }
    }

    #[Test]
    public function reportsRecipientAndSenderErrorsWithCodeAndStage(): void
    {
        $server = $this->startServer([
            'fail_on' => 'RCPT',
            'fail_code' => 550,
            'fail_message' => '5.1.1 User unknown',
        ]);
        $transport = new SmtpTransport(new SmtpOptions(
            host: '127.0.0.1',
            port: $server->port,
            timeout: 2.0,
            heloDomain: 'client.test',
        ));

        try {
            $transport->send(self::simpleMessage());
            self::fail('Expected SmtpException');
        } catch (SmtpException $error) {
            self::assertSame(550, $error->getResponseCode());
            self::assertSame('RCPT TO', $error->getStage());
            self::assertStringContainsString('550', $error->getMessage());
            self::assertStringContainsString('User unknown', $error->getMessage());
            self::assertStringContainsString('<to@example.com>', $error->getMessage());
        }

        self::assertNotContains('DATA', $server->commands());

        $server2 = $this->startServer([
            'fail_on' => 'MAIL',
            'fail_code' => 450,
            'fail_message' => '4.7.1 Try again later',
        ]);
        $transport2 = new SmtpTransport(new SmtpOptions(
            host: '127.0.0.1',
            port: $server2->port,
            timeout: 2.0,
            heloDomain: 'client.test',
        ));

        try {
            $transport2->send(self::simpleMessage());
            self::fail('Expected SmtpException');
        } catch (SmtpException $error) {
            self::assertSame(450, $error->getResponseCode());
            self::assertSame('MAIL FROM', $error->getStage());
            self::assertStringContainsString('Try again later', $error->getMessage());
        }
    }

    #[Test]
    public function reportsDataCompletionError(): void
    {
        $server = $this->startServer([
            'fail_on' => 'DATA_END',
            'fail_code' => 554,
            'fail_message' => '5.7.1 Message rejected',
        ]);
        $transport = new SmtpTransport(new SmtpOptions(
            host: '127.0.0.1',
            port: $server->port,
            timeout: 2.0,
            heloDomain: 'client.test',
        ));

        try {
            $transport->send(self::simpleMessage());
            self::fail('Expected SmtpException');
        } catch (SmtpException $error) {
            self::assertSame(554, $error->getResponseCode());
            self::assertSame('DATA', $error->getStage());
            self::assertStringContainsString('Message rejected', $error->getMessage());
        }
    }

    #[Test]
    public function fallsBackToHeloWhenEhloIsNotSupported(): void
    {
        $server = $this->startServer(['ehlo_fail' => 502]);
        $transport = new SmtpTransport(new SmtpOptions(
            host: '127.0.0.1',
            port: $server->port,
            timeout: 2.0,
            heloDomain: 'legacy.test',
        ));

        $transport->send(self::simpleMessage());

        $commands = $server->commands();
        self::assertSame('EHLO legacy.test', $commands[0]);
        self::assertSame('HELO legacy.test', $commands[1]);
        self::assertSame('MAIL FROM:<sender@example.com>', $commands[2]);
        self::assertNotNull($server->data());
    }

    #[Test]
    public function throwsOnEhloErrorWithoutFallback(): void
    {
        $server = $this->startServer(['ehlo_fail' => 421]);
        $transport = new SmtpTransport(new SmtpOptions(
            host: '127.0.0.1',
            port: $server->port,
            timeout: 2.0,
            heloDomain: 'client.test',
        ));

        try {
            $transport->send(self::simpleMessage());
            self::fail('Expected SmtpException');
        } catch (SmtpException $error) {
            self::assertSame(421, $error->getResponseCode());
            self::assertSame('EHLO', $error->getStage());
        }
    }

    #[Test]
    public function timesOutOnSlowServer(): void
    {
        $server = $this->startServer([
            'delay_on' => 'EHLO',
            'delay_seconds' => 1.2,
        ]);
        $transport = new SmtpTransport(new SmtpOptions(
            host: '127.0.0.1',
            port: $server->port,
            timeout: 0.15,
            heloDomain: 'client.test',
        ));
        $startedAt = microtime(true);

        try {
            $transport->send(self::simpleMessage());
            self::fail('Expected TransportException');
        } catch (TransportException $error) {
            self::assertStringContainsString('timed out', $error->getMessage());
            self::assertSame('EHLO', $error->getStage());
        }

        self::assertLessThan(1.0, microtime(true) - $startedAt);
    }

    #[Test]
    public function throwsWhenConnectionIsClosedByServer(): void
    {
        $server = $this->startServer(['close_on' => 'EHLO']);
        $transport = new SmtpTransport(new SmtpOptions(
            host: '127.0.0.1',
            port: $server->port,
            timeout: 1.0,
            heloDomain: 'client.test',
        ));

        try {
            $transport->send(self::simpleMessage());
            self::fail('Expected TransportException');
        } catch (TransportException $error) {
            self::assertSame('EHLO', $error->getStage());
            self::assertStringContainsString('closed by peer', $error->getMessage());
        }
    }

    #[Test]
    public function throwsWhenTlsConnectionIsClosedByServer(): void
    {
        $server = $this->startServer(['mode' => 'tls', 'close_on' => 'EHLO']);
        $transport = new SmtpTransport(new SmtpOptions(
            host: '127.0.0.1',
            port: $server->port,
            encryption: SmtpEncryption::Tls,
            timeout: 2.0,
            heloDomain: 'client.test',
            verifyPeer: false,
        ));

        try {
            $transport->send(self::simpleMessage());
            self::fail('Expected TransportException');
        } catch (TransportException $error) {
            self::assertSame('EHLO', $error->getStage());
            self::assertStringContainsString('closed by peer', $error->getMessage());
        }
    }

    #[Test]
    public function ignoresErrorsDuringQuit(): void
    {
        $server = $this->startServer(['close_on' => 'QUIT']);
        $transport = new SmtpTransport(new SmtpOptions(
            host: '127.0.0.1',
            port: $server->port,
            timeout: 1.0,
            heloDomain: 'client.test',
        ));

        $transport->send(self::simpleMessage());

        self::assertContains('QUIT', $server->commands());
        self::assertNotNull($server->data());
    }

    #[Test]
    public function enforcesLocalAndServerSizeLimits(): void
    {
        $server = $this->startServer(['capabilities' => ['SIZE 100']]);
        $transport = new SmtpTransport(new SmtpOptions(
            host: '127.0.0.1',
            port: $server->port,
            timeout: 1.0,
            heloDomain: 'client.test',
        ));

        try {
            $transport->send(self::simpleMessage());
            self::fail('Expected TransportException for server SIZE limit');
        } catch (TransportException $error) {
            self::assertSame('MAIL FROM', $error->getStage());
            self::assertStringContainsString('exceeds SMTP server limit', $error->getMessage());
        }

        self::assertNotContains('MAIL FROM:<sender@example.com>', $server->commands());

        $server2 = $this->startServer();
        $transport2 = new SmtpTransport(new SmtpOptions(
            host: '127.0.0.1',
            port: $server2->port,
            timeout: 1.0,
            maxMessageBytes: 10,
        ));

        try {
            $transport2->send(self::simpleMessage());
            self::fail('Expected TransportException for local limit');
        } catch (TransportException $error) {
            self::assertSame('MAIL FROM', $error->getStage());
            self::assertStringContainsString('exceeds configured limit', $error->getMessage());
        }

        self::assertSame([], $server2->commands());
    }

    #[Test]
    public function startTlsWithCaFileAndPeerNameSucceeds(): void
    {
        $server = $this->startServer([
            'mode' => 'starttls',
            'auth' => ['PLAIN'],
            'username' => 'user',
            'password' => 'pass',
        ]);
        $transport = new SmtpTransport(new SmtpOptions(
            host: '127.0.0.1',
            port: $server->port,
            encryption: SmtpEncryption::StartTls,
            username: 'user',
            password: 'pass',
            timeout: 3.0,
            heloDomain: 'client.test',
            caFile: $server->certPath(),
            peerName: 'localhost',
        ));

        $transport->send(self::simpleMessage());

        $commands = $server->commands();
        $ehloPositions = [];

        foreach ($commands as $index => $command) {
            if ($command === 'EHLO client.test') {
                $ehloPositions[] = $index;
            }
        }

        $startTlsIndex = array_search('STARTTLS', $commands, true);
        self::assertIsInt($startTlsIndex);
        self::assertCount(2, $ehloPositions);
        self::assertLessThan($startTlsIndex, $ehloPositions[0]);
        self::assertGreaterThan($startTlsIndex, $ehloPositions[1]);
        self::assertFalse($transport->getOptions()->allowInsecureAuth);
        self::assertContains('MAIL FROM:<sender@example.com>', $commands);
        self::assertNotNull($server->data());
        self::assertNotSame([], array_values(array_filter(
            $commands,
            static fn (string $command): bool => str_starts_with($command, 'AUTH '),
        )));
    }

    #[Test]
    public function startTlsRejectsSelfSignedCertificateByDefault(): void
    {
        $server = $this->startServer(['mode' => 'starttls']);
        $transport = new SmtpTransport(new SmtpOptions(
            host: '127.0.0.1',
            port: $server->port,
            encryption: SmtpEncryption::StartTls,
            timeout: 2.0,
            heloDomain: 'client.test',
        ));

        try {
            $transport->send(self::simpleMessage());
            self::fail('Expected TransportException for TLS verification failure');
        } catch (TransportException $error) {
            self::assertSame('STARTTLS', $error->getStage());
            self::assertStringContainsString('TLS handshake failed', $error->getMessage());
        }

        self::assertNotContains('MAIL FROM:<sender@example.com>', $server->commands());
    }

    #[Test]
    public function startTlsAcceptsSelfSignedWhenAllowedOrVerificationDisabled(): void
    {
        $server = $this->startServer(['mode' => 'starttls']);
        $transport = new SmtpTransport(new SmtpOptions(
            host: '127.0.0.1',
            port: $server->port,
            encryption: SmtpEncryption::StartTls,
            timeout: 3.0,
            heloDomain: 'client.test',
            verifyPeer: false,
            allowSelfSigned: true,
        ));
        $transport->send(self::simpleMessage());
        self::assertNotNull($server->data());

        $server2 = $this->startServer(['mode' => 'starttls']);
        $transport2 = new SmtpTransport(new SmtpOptions(
            host: '127.0.0.1',
            port: $server2->port,
            encryption: SmtpEncryption::StartTls,
            timeout: 3.0,
            heloDomain: 'client.test',
            peerName: 'localhost',
            allowSelfSigned: true,
        ));
        $transport2->send(self::simpleMessage());
        self::assertNotNull($server2->data());
    }

    #[Test]
    public function startTlsFailsWhenServerDoesNotAdvertiseIt(): void
    {
        $server = $this->startServer(['mode' => 'plain']);
        $transport = new SmtpTransport(new SmtpOptions(
            host: '127.0.0.1',
            port: $server->port,
            encryption: SmtpEncryption::StartTls,
            timeout: 1.0,
            heloDomain: 'client.test',
        ));

        try {
            $transport->send(self::simpleMessage());
            self::fail('Expected SmtpException');
        } catch (SmtpException $error) {
            self::assertSame('STARTTLS', $error->getStage());
            self::assertNull($error->getResponseCode());
            self::assertStringContainsString('STARTTLS', $error->getMessage());
        }
    }

    #[Test]
    public function implicitTlsConnectsAndSends(): void
    {
        $server = $this->startServer(['mode' => 'tls']);
        $transport = new SmtpTransport(new SmtpOptions(
            host: '127.0.0.1',
            port: $server->port,
            encryption: SmtpEncryption::Tls,
            timeout: 3.0,
            heloDomain: 'client.test',
            verifyPeer: false,
        ));
        $transport->send(self::simpleMessage());
        self::assertNotNull($server->data());

        $server2 = $this->startServer(['mode' => 'tls']);
        $transport2 = new SmtpTransport(new SmtpOptions(
            host: '127.0.0.1',
            port: $server2->port,
            encryption: SmtpEncryption::Tls,
            timeout: 3.0,
            heloDomain: 'client.test',
            caFile: $server2->certPath(),
            peerName: 'localhost',
        ));
        $transport2->send(self::simpleMessage());
        self::assertNotNull($server2->data());
    }

    #[Test]
    public function implicitTlsWithAuthSucceedsWithoutInsecureOptIn(): void
    {
        $server = $this->startServer([
            'mode' => 'tls',
            'auth' => ['PLAIN'],
            'username' => 'user',
            'password' => 'pass',
        ]);
        $transport = new SmtpTransport(new SmtpOptions(
            host: '127.0.0.1',
            port: $server->port,
            encryption: SmtpEncryption::Tls,
            username: 'user',
            password: 'pass',
            timeout: 3.0,
            heloDomain: 'client.test',
            caFile: $server->certPath(),
            peerName: 'localhost',
        ));

        self::assertFalse($transport->getOptions()->allowInsecureAuth);
        $transport->send(self::simpleMessage());

        $commands = $server->commands();
        self::assertStringStartsWith('AUTH PLAIN ', $commands[1]);
        self::assertContains('MAIL FROM:<sender@example.com>', $commands);
        self::assertNotNull($server->data());
    }

    #[Test]
    public function implicitTlsRejectsUntrustedCertificateByDefault(): void
    {
        $server = $this->startServer(['mode' => 'tls']);
        $transport = new SmtpTransport(new SmtpOptions(
            host: '127.0.0.1',
            port: $server->port,
            encryption: SmtpEncryption::Tls,
            timeout: 2.0,
            heloDomain: 'client.test',
        ));

        try {
            $transport->send(self::simpleMessage());
            self::fail('Expected TransportException');
        } catch (TransportException $error) {
            self::assertSame('tls', $error->getStage());
            self::assertStringContainsString('TLS handshake failed', $error->getMessage());
        }
    }

    #[Test]
    public function sendsInsideCoroutine(): void
    {
        $server = $this->startServer();
        $transport = new SmtpTransport(new SmtpOptions(
            host: '127.0.0.1',
            port: $server->port,
            timeout: 2.0,
            heloDomain: 'coroutine.test',
        ));

        $future = async(function () use ($transport): void {
            $transport->send(self::simpleMessage());
        });
        $this->awaitFuture($future);

        self::assertSame('EHLO coroutine.test', $server->commands()[0]);
        self::assertNotNull($server->data());
    }

    #[Test]
    public function connectionRefusedThrowsTransportException(): void
    {
        $server = $this->startServer();
        $port = $server->port;
        $server->stop();

        $transport = new SmtpTransport(new SmtpOptions(
            host: '127.0.0.1',
            port: $port,
            timeout: 0.5,
        ));

        try {
            $transport->send(self::simpleMessage());
            self::fail('Expected TransportException');
        } catch (TransportException $error) {
            self::assertSame('connect', $error->getStage());
        }
    }

    #[Test]
    public function validatesOptions(): void
    {
        $cases = [
            fn () => new SmtpOptions(''),
            fn () => new SmtpOptions('bad host'),
            fn () => new SmtpOptions('localhost', 0),
            fn () => new SmtpOptions('localhost', 70000),
            fn () => new SmtpOptions('localhost', timeout: 0.0),
            fn () => new SmtpOptions('localhost', timeout: NAN),
            fn () => new SmtpOptions('localhost', maxResponseLineBytes: 4),
            fn () => new SmtpOptions('localhost', maxMessageBytes: 0),
            fn () => new SmtpOptions('localhost', heloDomain: 'bad domain'),
            fn () => new SmtpOptions('localhost', username: 'user'),
            fn () => new SmtpOptions('localhost', authMethod: SmtpAuthMethod::Plain),
            fn () => new SmtpOptions('localhost', username: "bad\r\nuser", password: 'x'),
            fn () => new SmtpOptions('localhost', username: 'user', password: "bad\npass"),
            fn () => new SmtpOptions('localhost', caFile: '/nonexistent/ca.pem'),
            fn () => new SmtpOptions('localhost', peerName: 'bad name'),
        ];

        foreach ($cases as $case) {
            try {
                $case();
                self::fail('Expected InvalidArgumentException');
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    private function startServer(array $config = []): SmtpTestServer
    {
        $server = new SmtpTestServer($config);
        $this->servers[] = $server;

        return $server;
    }

    private static function simpleMessage(): Message
    {
        return new Message(
            from: new Address('sender@example.com'),
            to: [new Address('to@example.com')],
            subject: 'Test message',
            textBody: 'Hello from test',
        );
    }

    /**
     * @param Future<mixed> $future
     */
    private function awaitFuture(Future $future, float $timeout = 3.0): mixed
    {
        $deadline = hrtime(true) + (int) ($timeout * 1_000_000_000);

        while (!$future->isSettled()) {
            $now = hrtime(true);

            if ($now >= $deadline) {
                self::fail('Future was not settled in time');
            }

            $remaining = min(20_000_000, $deadline - $now);
            $this->loop->runOnce(Duration::fromNanoseconds(max(1, $remaining)));
        }

        return $future->await();
    }
}
