<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

use InvalidArgumentException;
use OpenSSLAsymmetricKey;
use Renesans\Quic\QuicException;
use Renesans\Quic\Transport\TransportParameters;

/**
 * Client-side TLS 1.3 1-RTT handshake state machine for QUIC CRYPTO streams.
 */
final class Tls13Client
{
    private readonly HandshakeBuffer $buffer;

    private readonly Transcript $transcript;

    private string $state = 'start';

    private ?X25519KeyPair $keyPair = null;

    private ?string $sessionId = null;

    private ?string $clientHandshakeSecret = null;

    private ?string $serverHandshakeSecret = null;

    private ?string $masterSecret = null;

    private ?TrafficSecrets $handshakeSecrets = null;

    private ?TrafficSecrets $applicationSecrets = null;

    private ?CertificateMessage $serverCertificate = null;

    private ?TransportParameters $peerTransportParameters = null;

    private ?CertificateRequest $clientCertificateRequest = null;

    private readonly ?string $clientCertificateDer;

    private bool $complete = false;

    public function __construct(
        private readonly ?string $alpn = 'h3',
        private readonly string $quicTransportParameters = '',
        private readonly ?CertificateValidator $certificateValidator = null,
        private readonly ?string $serverName = null,
        private readonly OpenSSLAsymmetricKey|string|null $clientPrivateKey = null,
        ?string $clientCertificatePem = null,
        private readonly int $clientSignatureScheme = CertificateVerify::ECDSA_SECP256R1_SHA256,
    ) {
        if ($this->alpn === '') {
            throw new InvalidArgumentException('ALPN protocol must not be empty');
        }

        if ($this->certificateValidator !== null && ($this->serverName === null || \trim($this->serverName) === '')) {
            throw new InvalidArgumentException('Server name is required when certificate validation is enabled');
        }

        if (($this->clientPrivateKey === null) !== ($clientCertificatePem === null)) {
            throw new InvalidArgumentException('Both client private key and client certificate must be provided');
        }

        if ($this->clientPrivateKey !== null) {
            TlsSignature::parameters($this->clientSignatureScheme);
        }

        $this->clientCertificateDer = $clientCertificatePem === null ? null : X509::derFromPem($clientCertificatePem);
        $this->buffer = new HandshakeBuffer();
        $this->transcript = new Transcript();
    }

    public function start(): HandshakeOutput
    {
        if ($this->state !== 'start') {
            throw new QuicException('TLS client handshake already started');
        }

        $this->keyPair = X25519::generate();
        $this->sessionId = \random_bytes(32);
        $extensions = [
            Tls13Extensions::supportedVersionsClient(),
            Tls13Extensions::supportedGroups(),
            Tls13Extensions::signatureAlgorithms([
                CertificateVerify::ECDSA_SECP256R1_SHA256,
                CertificateVerify::ECDSA_SECP384R1_SHA384,
                CertificateVerify::ED25519,
                CertificateVerify::RSA_PSS_RSAE_SHA256,
                CertificateVerify::RSA_PSS_RSAE_SHA384,
                CertificateVerify::RSA_PSS_PSS_SHA256,
                CertificateVerify::RSA_PSS_PSS_SHA384,
            ]),
            Tls13Extensions::keyShareClient($this->keyPair->publicKey),
        ];

        if ($this->alpn !== null) {
            $extensions[] = Tls13Extensions::alpn([$this->alpn]);
        }

        if ($this->serverName !== null) {
            $extensions[] = Tls13Extensions::serverName($this->serverName);
        }

        $extensions[] = Tls13Extensions::quicTransportParameters($this->quicTransportParameters);

        $hello = new ClientHello(
            random: \random_bytes(32),
            sessionId: $this->sessionId,
            extensions: $extensions,
        );
        $message = $hello->toMessage();
        $this->transcript->update($message->encode());
        $this->state = 'server_hello';

        return new HandshakeOutput(EncryptionLevel::INITIAL, [$message]);
    }

    /**
     * @return list<HandshakeOutput>
     */
    public function receive(string $cryptoData): array
    {
        if ($this->state === 'start') {
            throw new QuicException('TLS client handshake has not been started');
        }

        $outputs = [];

        foreach ($this->buffer->push($cryptoData) as $message) {
            if ($this->state === 'complete') {
                throw new QuicException('Unexpected TLS handshake message after completion');
            }

            if ($this->state === 'server_hello') {
                $this->handleServerHello($message);

                continue;
            }

            if ($this->state === 'encrypted_extensions') {
                $this->handleEncryptedExtensions($message);

                continue;
            }

            if ($this->state === 'after_encrypted_extensions') {
                if ($message->type === HandshakeType::CERTIFICATE_REQUEST) {
                    $this->handleCertificateRequest($message);
                } else {
                    $this->handleCertificate($message);
                }

                continue;
            }

            if ($this->state === 'certificate_verify') {
                $this->handleCertificateVerify($message);

                continue;
            }

            if ($this->state === 'finished') {
                $this->handleServerFinished($message, $outputs);

                continue;
            }

            throw new QuicException('Unexpected TLS client handshake state');
        }

        return $outputs;
    }

    public function isComplete(): bool
    {
        return $this->complete;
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

    public function serverCertificate(): ?CertificateMessage
    {
        return $this->serverCertificate;
    }

    public function peerTransportParameters(): ?TransportParameters
    {
        return $this->peerTransportParameters;
    }

    public function transcriptHash(): string
    {
        return $this->transcript->hash();
    }

    private function handleServerHello(HandshakeMessage $message): void
    {
        if ($message->type !== HandshakeType::SERVER_HELLO) {
            throw new QuicException('Expected ServerHello, received ' . $message->type->name);
        }

        $hello = ServerHello::fromMessage($message);

        if ($hello->selectedVersion() !== ExtensionType::VERSION_TLS_1_3) {
            throw new QuicException('Server did not select TLS 1.3');
        }

        if ($hello->cipherSuite !== ExtensionType::TLS_AES_128_GCM_SHA256) {
            throw new QuicException('Server selected unsupported cipher suite');
        }

        if ($hello->sessionId !== $this->sessionId) {
            throw new QuicException('ServerHello session ID does not match ClientHello');
        }

        $serverKeyShare = $hello->x25519KeyShare();
        $keyPair = $this->keyPair;

        if ($serverKeyShare === null || $keyPair === null) {
            throw new QuicException('ServerHello has no X25519 key share');
        }

        $this->transcript->update($message->encode());
        $sharedSecret = $keyPair->sharedSecret($serverKeyShare);
        $earlySecret = Tls13KeySchedule::earlySecret();
        $handshakeSecret = Tls13KeySchedule::handshakeSecret($earlySecret, $sharedSecret);
        $hashAfterServerHello = $this->transcript->hash();
        $clientHandshakeSecret = Tls13KeySchedule::clientHandshakeTrafficSecret($handshakeSecret, $hashAfterServerHello);
        $serverHandshakeSecret = Tls13KeySchedule::serverHandshakeTrafficSecret($handshakeSecret, $hashAfterServerHello);
        $this->clientHandshakeSecret = $clientHandshakeSecret;
        $this->serverHandshakeSecret = $serverHandshakeSecret;
        $this->handshakeSecrets = new TrafficSecrets(
            $clientHandshakeSecret,
            $serverHandshakeSecret,
            Tls13KeySchedule::packetKeys($clientHandshakeSecret),
            Tls13KeySchedule::packetKeys($serverHandshakeSecret),
        );
        $this->masterSecret = Tls13KeySchedule::masterSecret($handshakeSecret);
        $this->state = 'encrypted_extensions';
    }

    private function handleEncryptedExtensions(HandshakeMessage $message): void
    {
        if ($message->type !== HandshakeType::ENCRYPTED_EXTENSIONS) {
            throw new QuicException('Expected EncryptedExtensions, received ' . $message->type->name);
        }

        $extensions = EncryptedExtensions::fromMessage($message);

        if ($this->alpn !== null && $extensions->alpnProtocols() !== [$this->alpn]) {
            throw new QuicException('Server did not select expected ALPN protocol');
        }

        $serverTransportParameters = $extensions->extension(ExtensionType::QUIC_TRANSPORT_PARAMETERS);

        if ($serverTransportParameters === null) {
            throw new QuicException('EncryptedExtensions has no quic_transport_parameters extension');
        }

        $this->peerTransportParameters = TransportParameters::decode($serverTransportParameters);
        $this->transcript->update($message->encode());
        $this->state = 'after_encrypted_extensions';
    }

    private function handleCertificateRequest(HandshakeMessage $message): void
    {
        $request = CertificateRequest::fromMessage($message);

        if ($request->context !== '') {
            throw new QuicException('TLS 1.3 handshake CertificateRequest context must be empty');
        }

        $algorithms = $request->signatureAlgorithms();

        if ($this->clientCertificateDer !== null && !\in_array($this->clientSignatureScheme, $algorithms, true)) {
            throw new QuicException('Server CertificateRequest does not offer configured client signature scheme');
        }

        $this->clientCertificateRequest = $request;
        $this->transcript->update($message->encode());
    }

    private function handleCertificate(HandshakeMessage $message): void
    {
        if ($message->type !== HandshakeType::CERTIFICATE) {
            throw new QuicException('Expected Certificate, received ' . $message->type->name);
        }

        $certificate = CertificateMessage::fromMessage($message);

        if ($certificate->entries === []) {
            throw new QuicException('Server Certificate message is empty');
        }

        if ($this->certificateValidator !== null) {
            $serverName = $this->serverName;

            if ($serverName === null) {
                throw new QuicException('Server name is required for certificate validation');
            }

            $this->certificateValidator->validate($certificate, $serverName);
        }

        $this->serverCertificate = $certificate;
        $this->transcript->update($message->encode());
        $this->state = 'certificate_verify';
    }

    private function handleCertificateVerify(HandshakeMessage $message): void
    {
        if ($message->type !== HandshakeType::CERTIFICATE_VERIFY) {
            throw new QuicException('Expected CertificateVerify, received ' . $message->type->name);
        }

        $certificateVerify = CertificateVerify::fromMessage($message);
        $certificate = $this->serverCertificate;

        if ($certificate === null) {
            throw new QuicException('Certificate message missing before CertificateVerify');
        }

        if (!CertificateVerifier::verify($certificate, $certificateVerify, $this->transcript->hash(), true)) {
            throw new QuicException('Server CertificateVerify signature verification failed');
        }

        $this->transcript->update($message->encode());
        $this->state = 'finished';
    }

    /**
     * @param list<HandshakeOutput> $outputs
     */
    private function handleServerFinished(HandshakeMessage $message, array &$outputs): void
    {
        if ($message->type !== HandshakeType::FINISHED) {
            throw new QuicException('Expected server Finished, received ' . $message->type->name);
        }

        $finished = Finished::fromMessage($message);
        $serverSecret = $this->serverHandshakeSecret;

        if ($serverSecret === null) {
            throw new QuicException('Server handshake traffic secret is unavailable');
        }

        if (!Tls13KeySchedule::verifyFinished($serverSecret, $this->transcript->hash(), $finished->verifyData)) {
            throw new QuicException('Server Finished verification failed');
        }

        $this->transcript->update($message->encode());
        $masterSecret = $this->masterSecret;

        if ($masterSecret === null) {
            throw new QuicException('Master secret is unavailable');
        }

        $hashAfterServerFinished = $this->transcript->hash();
        $clientApplicationSecret = Tls13KeySchedule::clientApplicationTrafficSecret($masterSecret, $hashAfterServerFinished);
        $serverApplicationSecret = Tls13KeySchedule::serverApplicationTrafficSecret($masterSecret, $hashAfterServerFinished);
        $this->applicationSecrets = new TrafficSecrets(
            $clientApplicationSecret,
            $serverApplicationSecret,
            Tls13KeySchedule::packetKeys($clientApplicationSecret),
            Tls13KeySchedule::packetKeys($serverApplicationSecret),
        );

        $clientSecret = $this->clientHandshakeSecret;

        if ($clientSecret === null) {
            throw new QuicException('Client handshake traffic secret is unavailable');
        }

        $clientFlight = [];

        if ($this->clientCertificateRequest !== null) {
            $certificateMessage = new CertificateMessage(
                $this->clientCertificateDer === null
                    ? []
                    : [new CertificateEntry($this->clientCertificateDer)],
                $this->clientCertificateRequest->context,
            );
            $certificateHandshakeMessage = $certificateMessage->toMessage();
            $this->transcript->update($certificateHandshakeMessage->encode());
            $clientFlight[] = $certificateHandshakeMessage;

            if ($this->clientCertificateDer !== null) {
                $privateKey = $this->clientPrivateKey;

                if ($privateKey === null) {
                    throw new QuicException('Client private key is not configured');
                }

                $clientCertificateVerify = CertificateSigner::sign(
                    $this->transcript->hash(),
                    $privateKey,
                    $this->clientSignatureScheme,
                    false,
                );
                $clientCertificateVerifyMessage = $clientCertificateVerify->toMessage();
                $this->transcript->update($clientCertificateVerifyMessage->encode());
                $clientFlight[] = $clientCertificateVerifyMessage;
            }
        }

        $finishedHash = $this->clientCertificateRequest === null
            ? $hashAfterServerFinished
            : $this->transcript->hash();
        $clientFinished = new Finished(
            Tls13KeySchedule::finishedVerifyData($clientSecret, $finishedHash),
        );
        $clientFinishedMessage = $clientFinished->toMessage();
        $this->transcript->update($clientFinishedMessage->encode());
        $clientFlight[] = $clientFinishedMessage;
        $outputs[] = new HandshakeOutput(EncryptionLevel::HANDSHAKE, $clientFlight);
        $this->complete = true;
        $this->state = 'complete';
    }
}
