<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

use InvalidArgumentException;
use OpenSSLAsymmetricKey;
use Renesans\Quic\QuicException;
use Renesans\Quic\Transport\TransportParameters;

/**
 * Server-side TLS 1.3 1-RTT handshake state machine for QUIC CRYPTO streams.
 * Supports TLS_AES_128_GCM_SHA256 with X25519 and ECDSA/Ed25519 certificates.
 */
final class Tls13Server
{
    private readonly HandshakeBuffer $buffer;

    private readonly Transcript $transcript;

    private string $state = 'client_hello';

    private ?string $clientHandshakeSecret = null;

    private ?string $masterSecret = null;

    private ?TrafficSecrets $handshakeSecrets = null;

    private ?TrafficSecrets $applicationSecrets = null;

    private bool $complete = false;

    private ?TransportParameters $peerTransportParameters = null;

    private ?CertificateMessage $clientCertificate = null;

    private readonly string $certificateDer;

    /**
     * @param OpenSSLAsymmetricKey|string $privateKey PEM or OpenSSL private key
     */
    public function __construct(
        private readonly OpenSSLAsymmetricKey|string $privateKey,
        string $certificate,
        private readonly int $signatureScheme = CertificateVerify::ECDSA_SECP256R1_SHA256,
        private readonly ?string $alpn = 'h3',
        private readonly string $quicTransportParameters = '',
        private readonly ?CertificateValidator $clientCertificateValidator = null,
    ) {
        $this->certificateDer = \str_contains($certificate, '-----BEGIN CERTIFICATE-----')
            ? X509::derFromPem($certificate)
            : $certificate;

        if ($this->certificateDer === '') {
            throw new InvalidArgumentException('Server certificate must not be empty');
        }

        if ($this->signatureScheme < 0 || $this->signatureScheme > 0xFFFF) {
            throw new InvalidArgumentException('Signature scheme must be an unsigned 16-bit integer');
        }

        if ($this->alpn === '') {
            throw new InvalidArgumentException('ALPN protocol must not be empty');
        }

        $this->buffer = new HandshakeBuffer();
        $this->transcript = new Transcript();
    }

    /**
     * @return list<HandshakeOutput>
     */
    public function receive(string $cryptoData): array
    {
        $outputs = [];

        foreach ($this->buffer->push($cryptoData) as $message) {
            if ($this->state === 'complete') {
                throw new QuicException('Unexpected TLS handshake message after completion');
            }

            if ($this->state === 'client_hello') {
                $this->handleClientHello($message, $outputs);

                continue;
            }

            if ($this->state === 'client_certificate') {
                $this->handleClientCertificate($message);

                continue;
            }

            if ($this->state === 'client_certificate_verify') {
                $this->handleClientCertificateVerify($message);

                continue;
            }

            if ($this->state === 'client_finished') {
                $this->handleClientFinished($message);

                continue;
            }

            throw new QuicException('Unexpected TLS server handshake state');
        }

        return $outputs;
    }

    public function isComplete(): bool
    {
        return $this->complete;
    }

    public function peerTransportParameters(): ?TransportParameters
    {
        return $this->peerTransportParameters;
    }

    public function clientCertificate(): ?CertificateMessage
    {
        return $this->clientCertificate;
    }

    public function handshakeSecrets(): ?TrafficSecrets
    {
        return $this->handshakeSecrets;
    }

    public function applicationSecrets(): ?TrafficSecrets
    {
        return $this->applicationSecrets;
    }

    public function masterSecret(): ?string
    {
        return $this->masterSecret;
    }

    public function transcriptHash(): string
    {
        return $this->transcript->hash();
    }

    /**
     * @param list<HandshakeOutput> $outputs
     */
    private function handleClientHello(HandshakeMessage $message, array &$outputs): void
    {
        if ($message->type !== HandshakeType::CLIENT_HELLO) {
            throw new QuicException('Expected ClientHello, received ' . $message->type->name);
        }

        $hello = ClientHello::fromMessage($message);

        if (!\in_array(ExtensionType::VERSION_TLS_1_3, $hello->supportedVersions(), true)) {
            throw new QuicException('Client does not support TLS 1.3');
        }

        if (!\in_array(ExtensionType::TLS_AES_128_GCM_SHA256, $hello->cipherSuites, true)) {
            throw new QuicException('Client does not offer TLS_AES_128_GCM_SHA256');
        }

        $clientKeyShare = $hello->x25519KeyShare();

        if ($clientKeyShare === null) {
            throw new QuicException('ClientHello has no X25519 key share');
        }

        if ($this->alpn !== null && !\in_array($this->alpn, $hello->alpnProtocols(), true)) {
            throw new QuicException('ClientHello does not offer ALPN protocol ' . $this->alpn);
        }

        $clientTransportParameters = $hello->extension(ExtensionType::QUIC_TRANSPORT_PARAMETERS);

        if ($clientTransportParameters === null) {
            throw new QuicException('ClientHello has no quic_transport_parameters extension');
        }

        $this->peerTransportParameters = TransportParameters::decode($clientTransportParameters);
        $this->transcript->update($message->encode());
        $serverKey = X25519::generate();
        $sharedSecret = $serverKey->sharedSecret($clientKeyShare);
        $earlySecret = Tls13KeySchedule::earlySecret();
        $handshakeSecret = Tls13KeySchedule::handshakeSecret($earlySecret, $sharedSecret);

        $serverHello = new ServerHello(
            random: \random_bytes(32),
            sessionId: $hello->sessionId,
            cipherSuite: ExtensionType::TLS_AES_128_GCM_SHA256,
            compressionMethod: 0,
            extensions: [
                Tls13Extensions::supportedVersionsServer(),
                Tls13Extensions::keyShareServer($serverKey->publicKey),
            ],
        );
        $serverHelloMessage = $serverHello->toMessage();
        $this->transcript->update($serverHelloMessage->encode());
        $hashAfterServerHello = $this->transcript->hash();

        $clientHandshakeSecret = Tls13KeySchedule::clientHandshakeTrafficSecret($handshakeSecret, $hashAfterServerHello);
        $serverHandshakeSecret = Tls13KeySchedule::serverHandshakeTrafficSecret($handshakeSecret, $hashAfterServerHello);
        $this->clientHandshakeSecret = $clientHandshakeSecret;
        $this->handshakeSecrets = new TrafficSecrets(
            $clientHandshakeSecret,
            $serverHandshakeSecret,
            Tls13KeySchedule::packetKeys($clientHandshakeSecret),
            Tls13KeySchedule::packetKeys($serverHandshakeSecret),
        );
        $outputs[] = new HandshakeOutput(EncryptionLevel::INITIAL, [$serverHelloMessage]);

        $encryptedExtensionsList = [];

        if ($this->alpn !== null) {
            $encryptedExtensionsList[] = Tls13Extensions::alpn([$this->alpn]);
        }

        $encryptedExtensionsList[] = Tls13Extensions::quicTransportParameters($this->quicTransportParameters);

        $encryptedExtensionsMessage = new EncryptedExtensions($encryptedExtensionsList)->toMessage();
        $this->transcript->update($encryptedExtensionsMessage->encode());
        $handshakeMessages = [$encryptedExtensionsMessage];

        if ($this->clientCertificateValidator !== null) {
            $certificateRequestMessage = CertificateRequest::default()->toMessage();
            $this->transcript->update($certificateRequestMessage->encode());
            $handshakeMessages[] = $certificateRequestMessage;
        }

        $certificateMessage = new CertificateMessage([new CertificateEntry($this->certificateDer)])->toMessage();
        $this->transcript->update($certificateMessage->encode());
        $handshakeMessages[] = $certificateMessage;
        $certificateVerify = CertificateSigner::sign(
            $this->transcript->hash(),
            $this->privateKey,
            $this->signatureScheme,
            true,
        );
        $certificateVerifyMessage = $certificateVerify->toMessage();
        $this->transcript->update($certificateVerifyMessage->encode());
        $handshakeMessages[] = $certificateVerifyMessage;
        $serverFinished = new Finished(
            Tls13KeySchedule::finishedVerifyData($serverHandshakeSecret, $this->transcript->hash()),
        );
        $serverFinishedMessage = $serverFinished->toMessage();
        $this->transcript->update($serverFinishedMessage->encode());
        $handshakeMessages[] = $serverFinishedMessage;

        $masterSecret = Tls13KeySchedule::masterSecret($handshakeSecret);
        $this->masterSecret = $masterSecret;
        $hashAfterServerFinished = $this->transcript->hash();
        $clientApplicationSecret = Tls13KeySchedule::clientApplicationTrafficSecret($masterSecret, $hashAfterServerFinished);
        $serverApplicationSecret = Tls13KeySchedule::serverApplicationTrafficSecret($masterSecret, $hashAfterServerFinished);
        $this->applicationSecrets = new TrafficSecrets(
            $clientApplicationSecret,
            $serverApplicationSecret,
            Tls13KeySchedule::packetKeys($clientApplicationSecret),
            Tls13KeySchedule::packetKeys($serverApplicationSecret),
        );

        $outputs[] = new HandshakeOutput(EncryptionLevel::HANDSHAKE, $handshakeMessages);
        $this->state = $this->clientCertificateValidator !== null ? 'client_certificate' : 'client_finished';
    }

    private function handleClientCertificate(HandshakeMessage $message): void
    {
        if ($message->type !== HandshakeType::CERTIFICATE) {
            throw new QuicException('Expected client Certificate, received ' . $message->type->name);
        }

        $certificate = CertificateMessage::fromMessage($message);

        if ($certificate->entries === []) {
            throw new QuicException('Client Certificate message is empty');
        }

        $validator = $this->clientCertificateValidator;

        if ($validator === null) {
            throw new \LogicException('Client certificate validator is not configured');
        }

        $validator->validateChain($certificate);
        $this->clientCertificate = $certificate;
        $this->transcript->update($message->encode());
        $this->state = 'client_certificate_verify';
    }

    private function handleClientCertificateVerify(HandshakeMessage $message): void
    {
        if ($message->type !== HandshakeType::CERTIFICATE_VERIFY) {
            throw new QuicException('Expected client CertificateVerify, received ' . $message->type->name);
        }

        $certificate = $this->clientCertificate;

        if ($certificate === null) {
            throw new QuicException('Client Certificate is missing before CertificateVerify');
        }

        $certificateVerify = CertificateVerify::fromMessage($message);

        if (!CertificateVerifier::verify($certificate, $certificateVerify, $this->transcript->hash(), false)) {
            throw new QuicException('Client CertificateVerify verification failed');
        }

        $this->transcript->update($message->encode());
        $this->state = 'client_finished';
    }

    private function handleClientFinished(HandshakeMessage $message): void
    {
        if ($message->type !== HandshakeType::FINISHED) {
            throw new QuicException('Expected client Finished, received ' . $message->type->name);
        }

        $finished = Finished::fromMessage($message);
        $clientSecret = $this->clientHandshakeSecret;

        if ($clientSecret === null) {
            throw new QuicException('Handshake traffic secret is not available');
        }

        if (!Tls13KeySchedule::verifyFinished($clientSecret, $this->transcript->hash(), $finished->verifyData)) {
            throw new QuicException('Client Finished verification failed');
        }

        $this->transcript->update($message->encode());
        $this->complete = true;
        $this->state = 'complete';
    }
}
