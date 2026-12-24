<?php

declare(strict_types=1);

namespace Renesans\Mailer\Transport;

use InvalidArgumentException;

final readonly class SmtpOptions
{
    public string $host;

    public int $port;

    public SmtpEncryption $encryption;

    public ?string $username;

    public ?string $password;

    public SmtpAuthMethod $authMethod;

    public float $timeout;

    public ?string $heloDomain;

    public bool $verifyPeer;

    public bool $verifyPeerName;

    public ?string $caFile;

    public ?string $peerName;

    public bool $allowSelfSigned;

    public int $maxResponseLineBytes;

    public ?int $maxMessageBytes;

    public bool $allowInsecureAuth;

    public function __construct(
        string $host,
        int $port = 25,
        SmtpEncryption $encryption = SmtpEncryption::None,
        ?string $username = null,
        ?string $password = null,
        SmtpAuthMethod $authMethod = SmtpAuthMethod::Auto,
        float $timeout = 10.0,
        ?string $heloDomain = null,
        bool $verifyPeer = true,
        bool $verifyPeerName = true,
        ?string $caFile = null,
        ?string $peerName = null,
        bool $allowSelfSigned = false,
        int $maxResponseLineBytes = 4096,
        ?int $maxMessageBytes = null,
        bool $allowInsecureAuth = false,
    ) {
        $host = trim($host);

        if ($host === '' || preg_match('/[\x00-\x20\x7F]/', $host) === 1) {
            throw new InvalidArgumentException('SMTP host must be a non-empty hostname');
        }

        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException('SMTP port must be between 1 and 65535');
        }

        if (!is_finite($timeout) || $timeout <= 0.0) {
            throw new InvalidArgumentException('SMTP timeout must be a positive finite number');
        }

        if ($maxResponseLineBytes < 16) {
            throw new InvalidArgumentException('SMTP max response line bytes must be at least 16');
        }

        if ($maxMessageBytes !== null && $maxMessageBytes <= 0) {
            throw new InvalidArgumentException('SMTP max message bytes must be positive');
        }

        if ($heloDomain !== null) {
            $heloDomain = trim($heloDomain);

            if ($heloDomain === '' || preg_match('/[\x00-\x20\x7F]/', $heloDomain) === 1) {
                throw new InvalidArgumentException('SMTP HELO domain must be a valid token');
            }
        }

        if ($username !== null) {
            if ($username === '' || preg_match('/[\r\n\x00]/', $username) === 1) {
                throw new InvalidArgumentException('SMTP username must not be empty or contain control characters');
            }

            if ($authMethod !== SmtpAuthMethod::None && $password === null) {
                throw new InvalidArgumentException('SMTP password is required when username is set');
            }
        } elseif ($authMethod === SmtpAuthMethod::Plain || $authMethod === SmtpAuthMethod::Login) {
            throw new InvalidArgumentException('SMTP username is required for the selected auth method');
        }

        if ($password !== null && preg_match('/[\r\n\x00]/', $password) === 1) {
            throw new InvalidArgumentException('SMTP password must not contain control characters');
        }

        if ($caFile !== null && (!is_file($caFile) || !is_readable($caFile))) {
            throw new InvalidArgumentException('SMTP CA file is not readable');
        }

        if ($peerName !== null) {
            $peerName = trim($peerName);

            if ($peerName === '' || preg_match('/[\x00-\x20\x7F]/', $peerName) === 1) {
                throw new InvalidArgumentException('SMTP peer name must be valid');
            }
        }

        $this->host = $host;
        $this->port = $port;
        $this->encryption = $encryption;
        $this->username = $username;
        $this->password = $password;
        $this->authMethod = $authMethod;
        $this->timeout = $timeout;
        $this->heloDomain = $heloDomain;
        $this->verifyPeer = $verifyPeer;
        $this->verifyPeerName = $verifyPeerName;
        $this->caFile = $caFile;
        $this->peerName = $peerName;
        $this->allowSelfSigned = $allowSelfSigned;
        $this->maxResponseLineBytes = $maxResponseLineBytes;
        $this->maxMessageBytes = $maxMessageBytes;
        $this->allowInsecureAuth = $allowInsecureAuth;
    }
}
