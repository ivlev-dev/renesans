<?php

declare(strict_types=1);

namespace Renesans\Mailer\Transport;

use LogicException;
use Renesans\Coroutine\Coroutine;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Mailer\Exception\SmtpException;
use Renesans\Mailer\Exception\TransportException;
use Renesans\Mailer\Internal\HeaderEncoder;
use Renesans\Mailer\Internal\SmtpConnection;
use Renesans\Mailer\Internal\SmtpResponse;
use Renesans\Mailer\Message;
use Renesans\Mailer\MessageRenderer;
use Throwable;
use Time\Duration;

final class SmtpTransport implements TransportInterface
{
    private readonly MessageRenderer $renderer;

    private readonly EventLoop $loop;

    public function __construct(
        private readonly SmtpOptions $options,
        ?MessageRenderer $renderer = null,
        ?EventLoop $loop = null,
    ) {
        $this->renderer = $renderer ?? new MessageRenderer();
        $this->loop = $loop ?? Loop::get();
    }

    public function getOptions(): SmtpOptions
    {
        return $this->options;
    }

    public function send(Message $message, ?string $mime = null): void
    {
        $mime ??= $this->renderer->render($message);
        $this->assertMessageSize($mime);

        if (Coroutine::getCurrent() !== null) {
            $this->sendInternal($message, $mime);

            return;
        }

        if ($this->loop->isRunning()) {
            throw new LogicException(
                'SmtpTransport::send() cannot be called outside a coroutine while the event loop is running',
            );
        }

        $coroutine = Coroutine::createOn($this->loop, function () use ($message, $mime): void {
            $this->sendInternal($message, $mime);
        });
        $future = $coroutine->getFuture();

        while (!$future->isSettled()) {
            $this->loop->runOnce(Duration::fromMicroseconds(100));
        }

        $future->await();
    }

    private function sendInternal(Message $message, string $mime): void
    {
        $this->assertAuthIsAllowed();

        $connection = null;

        try {
            $connection = SmtpConnection::connect($this->options);
            $this->expect($connection->readResponse('greeting'), [220], 'greeting');
            $capabilities = $this->sayHello($connection);

            if ($this->options->encryption === SmtpEncryption::StartTls) {
                if (!$this->hasCapability($capabilities, 'starttls')) {
                    throw new SmtpException('SMTP server does not advertise STARTTLS', null, 'STARTTLS');
                }

                $this->command($connection, 'STARTTLS', [220], 'STARTTLS');
                $connection->enableTls('STARTTLS');
                $capabilities = $this->sayHello($connection);
            }

            if ($this->options->username !== null && $this->options->authMethod !== SmtpAuthMethod::None) {
                $this->authenticate($connection, $capabilities);
            }

            $this->assertServerSizeLimit($capabilities, $mime);

            $envelopeFrom = ($message->sender ?? $message->from)->email;
            $this->command($connection, 'MAIL FROM:<' . $envelopeFrom . '>', [250], 'MAIL FROM');

            foreach ([$message->to, $message->cc, $message->bcc] as $recipients) {
                foreach ($recipients as $recipient) {
                    $address = '<' . $recipient->email . '>';
                    $this->command(
                        $connection,
                        'RCPT TO:' . $address,
                        [250, 251, 252],
                        'RCPT TO',
                        $address,
                    );
                }
            }

            $this->command($connection, 'DATA', [354], 'DATA');
            $connection->write($this->dotStuff($mime), 'DATA');
            $this->expect($connection->readResponse('DATA'), [250], 'DATA');
            $this->quitQuietly($connection);
        } finally {
            $connection?->close();
        }
    }

    private function assertAuthIsAllowed(): void
    {
        if (
            $this->options->encryption !== SmtpEncryption::None
            || $this->options->allowInsecureAuth
            || $this->options->username === null
            || $this->options->authMethod === SmtpAuthMethod::None
        ) {
            return;
        }

        throw new SmtpException(
            'SMTP AUTH over an unencrypted connection is not allowed; use STARTTLS/TLS or set allowInsecureAuth to true',
            null,
            'AUTH',
        );
    }

    /**
     * @return list<string>
     */
    private function sayHello(SmtpConnection $connection): array
    {
        $domain = $this->options->heloDomain ?? $this->defaultHeloDomain();
        $connection->writeLine('EHLO ' . $domain, 'EHLO');
        $response = $connection->readResponse('EHLO');

        if ($response->code === 250) {
            $capabilities = [];

            foreach (array_slice($response->lines, 1) as $line) {
                $trimmed = trim($line);

                if ($trimmed !== '') {
                    $capabilities[] = strtolower($trimmed);
                }
            }

            return $capabilities;
        }

        if (in_array($response->code, [500, 502, 504], true)) {
            $connection->writeLine('HELO ' . $domain, 'HELO');
            $this->expect($connection->readResponse('HELO'), [250], 'HELO');

            return [];
        }

        $this->expect($response, [250], 'EHLO');

        return [];
    }

    /**
     * @param list<string> $capabilities
     */
    private function authenticate(SmtpConnection $connection, array $capabilities): void
    {
        $mechanisms = $this->authMechanisms($capabilities);

        if ($mechanisms === null) {
            throw new SmtpException('SMTP server does not advertise AUTH', null, 'AUTH');
        }

        $method = $this->selectAuthMechanism($this->options->authMethod, $mechanisms);

        if ($method === null) {
            return;
        }

        $username = $this->options->username;

        if ($username === null) {
            return;
        }

        $password = $this->options->password ?? '';

        if ($method === 'PLAIN') {
            $payload = base64_encode("\0" . $username . "\0" . $password);
            $connection->writeLine('AUTH PLAIN ' . $payload, 'AUTH');
            $response = $connection->readResponse('AUTH');

            if ($response->code === 334) {
                $connection->writeLine($payload, 'AUTH');
                $response = $connection->readResponse('AUTH');
            }

            $this->expect($response, [235], 'AUTH');

            return;
        }

        $this->command($connection, 'AUTH LOGIN', [334], 'AUTH');
        $this->command($connection, base64_encode($username), [334], 'AUTH');
        $this->command($connection, base64_encode($password), [235], 'AUTH');
    }

    /**
     * @param list<string> $mechanisms
     */
    private function selectAuthMechanism(SmtpAuthMethod $method, array $mechanisms): ?string
    {
        if ($method === SmtpAuthMethod::None) {
            return null;
        }

        if ($method === SmtpAuthMethod::Auto) {
            if ($mechanisms === [] || in_array('PLAIN', $mechanisms, true)) {
                return 'PLAIN';
            }

            if (in_array('LOGIN', $mechanisms, true)) {
                return 'LOGIN';
            }

            throw new SmtpException('SMTP server does not support a compatible AUTH mechanism', null, 'AUTH');
        }

        $required = $method === SmtpAuthMethod::Plain ? 'PLAIN' : 'LOGIN';

        if ($mechanisms !== [] && !in_array($required, $mechanisms, true)) {
            throw new SmtpException('SMTP server does not support AUTH ' . $required, null, 'AUTH');
        }

        return $required;
    }

    /**
     * @param list<string> $capabilities
     * @return list<string>|null
     */
    private function authMechanisms(array $capabilities): ?array
    {
        foreach ($capabilities as $capability) {
            $normalized = trim(preg_replace('/=/', ' ', $capability) ?? $capability);

            if (strcasecmp($normalized, 'auth') === 0) {
                return [];
            }

            if (preg_match('/^auth\s+(.+)$/i', $normalized, $matches) === 1) {
                $tokens = preg_split('/\s+/', strtoupper(trim($matches[1]))) ?: [];
                $mechanisms = [];

                foreach ($tokens as $token) {
                    if ($token !== '' && !in_array($token, $mechanisms, true)) {
                        $mechanisms[] = $token;
                    }
                }

                return $mechanisms;
            }
        }

        return null;
    }

    /**
     * @param list<string> $capabilities
     */
    private function hasCapability(array $capabilities, string $name): bool
    {
        foreach ($capabilities as $capability) {
            $normalized = preg_replace('/=+/', ' ', $capability) ?? $capability;
            $tokens = preg_split('/\s+/', trim($normalized)) ?: [];

            if ($tokens !== [] && strcasecmp($tokens[0], $name) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $capabilities
     */
    private function assertServerSizeLimit(array $capabilities, string $mime): void
    {
        foreach ($capabilities as $capability) {
            if (preg_match('/^size\s+(\d+)$/i', trim($capability), $matches) !== 1) {
                continue;
            }

            $limit = (int) $matches[1];

            if ($limit > 0 && strlen($mime) > $limit) {
                throw new TransportException(
                    sprintf('Message size %d exceeds SMTP server limit %d bytes', strlen($mime), $limit),
                    'MAIL FROM',
                );
            }
        }
    }

    /**
     * @param list<int> $expectedCodes
     */
    private function command(
        SmtpConnection $connection,
        string $command,
        array $expectedCodes,
        string $stage,
        ?string $detail = null,
    ): SmtpResponse {
        $connection->writeLine($command, $stage);

        return $this->expect($connection->readResponse($stage), $expectedCodes, $stage, $detail);
    }

    /**
     * @param list<int> $expectedCodes
     */
    private function expect(
        SmtpResponse $response,
        array $expectedCodes,
        string $stage,
        ?string $detail = null,
    ): SmtpResponse {
        if (!in_array($response->code, $expectedCodes, true)) {
            $message = sprintf(
                'SMTP %s failed%s: %d %s',
                $stage,
                $detail === null ? '' : ' for ' . $detail,
                $response->code,
                $response->message(),
            );

            throw new SmtpException($message, $response->code, $stage);
        }

        return $response;
    }

    private function quitQuietly(SmtpConnection $connection): void
    {
        try {
            $connection->writeLine('QUIT', 'QUIT');
            $connection->readResponse('QUIT');
        } catch (Throwable) {
            // Best-effort SMTP QUIT during close; ignore transport errors.
        }
    }

    private function dotStuff(string $mime): string
    {
        $normalized = HeaderEncoder::normalizeCrlf($mime);

        if ($normalized === '') {
            return ".\r\n";
        }

        if (!str_ends_with($normalized, "\r\n")) {
            $normalized .= "\r\n";
        }

        if (str_contains($normalized, "\r\n.")) {
            $normalized = str_replace("\r\n.", "\r\n..", $normalized);
        }

        if ($normalized[0] === '.') {
            $normalized = '.' . $normalized;
        }

        return $normalized . ".\r\n";
    }

    private function assertMessageSize(string $mime): void
    {
        if ($this->options->maxMessageBytes !== null && strlen($mime) > $this->options->maxMessageBytes) {
            throw new TransportException(
                sprintf(
                    'Message size %d exceeds configured limit %d bytes',
                    strlen($mime),
                    $this->options->maxMessageBytes,
                ),
                'MAIL FROM',
            );
        }
    }

    private function defaultHeloDomain(): string
    {
        $hostname = gethostname();

        if (!is_string($hostname) || $hostname === '' || preg_match('/[\x00-\x20\x7F]/', $hostname) === 1) {
            return 'localhost';
        }

        return $hostname;
    }
}
