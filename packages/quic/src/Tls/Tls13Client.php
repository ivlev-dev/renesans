<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

use InvalidArgumentException;
use OpenSSLAsymmetricKey;
use Renesans\Quic\Crypto\PacketKeys;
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

    private ?string $clientApplicationSecret = null;

    private ?string $serverApplicationSecret = null;

    private bool $keyUpdateRequested = false;

    private ?string $resumptionMasterSecret = null;

    private ?ClientResumptionTicket $newResumptionTicket = null;

    private bool $resumed = false;

    private bool $earlyDataOffered = false;

    private ?bool $earlyDataAccepted = null;

    private ?PacketKeys $earlyKeys = null;

    private ?string $clientHpKey = null;

    private ?string $serverHpKey = null;

    private readonly ?string $clientCertificateDer;

    private bool $complete = false;

    private ?string $earlySecret = null;

    private readonly ?CertificateValidator $certificateValidator;

    public function __construct(
        private readonly ?string $alpn = 'h3',
        private readonly string $quicTransportParameters = '',
        ?CertificateValidator $certificateValidator = null,
        private readonly ?string $serverName = null,
        private readonly OpenSSLAsymmetricKey|string|null $clientPrivateKey = null,
        ?string $clientCertificatePem = null,
        private readonly int $clientSignatureScheme = CertificateVerify::ECDSA_SECP256R1_SHA256,
        private readonly ?ClientResumptionTicket $resumptionTicket = null,
        bool $insecure = false,
    ) {
        if ($this->alpn === '') {
            throw new InvalidArgumentException('ALPN protocol must not be empty');
        }

        if ($insecure && $certificateValidator !== null) {
            throw new InvalidArgumentException('Insecure mode cannot be combined with a certificate validator');
        }

        if ($certificateValidator === null && !$insecure) {
            if ($this->serverName === null || \trim($this->serverName) === '') {
                throw new InvalidArgumentException('Server name is required when certificate validation is enabled');
            }

            $certificateValidator = CertificateValidator::fromSystemStore();
        }

        $this->certificateValidator = $certificateValidator;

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
        $randomBytes = \random_bytes(64);
        $random = \substr($randomBytes, 0, 32);
        $this->sessionId = \substr($randomBytes, 32, 32);
        $extensions = [
            Tls13Extensions::supportedVersionsClient(),
            Tls13Extensions::supportedGroups(),
            Tls13Extensions::signatureAlgorithms(TlsSignature::supportedSchemes()),
            Tls13Extensions::keyShareClient($this->keyPair->publicKey),
        ];

        if ($this->alpn !== null) {
            $extensions[] = Tls13Extensions::alpn([$this->alpn]);
        }

        if ($this->serverName !== null) {
            $extensions[] = Tls13Extensions::serverName($this->serverName);
        }

        $extensions[] = Tls13Extensions::quicTransportParameters($this->quicTransportParameters);
        $resumptionTicket = $this->resumptionTicket;

        if ($resumptionTicket !== null && $resumptionTicket->isExpired()) {
            $resumptionTicket = null;
        }

        if ($resumptionTicket !== null) {
            $extensions[] = Tls13Extensions::pskKeyExchangeModes();

            if ($resumptionTicket->maxEarlyDataSize > 0) {
                $extensions[] = Tls13Extensions::earlyData();
                $this->earlyDataOffered = true;
            }

            $zeroBinder = \str_repeat("\0", 32);
            $extensions[] = PreSharedKey::clientExtension(
                $resumptionTicket->ticket,
                $zeroBinder,
                $resumptionTicket->obfuscatedAge(),
            );
            $placeholderHello = new ClientHello(
                random: $random,
                sessionId: $this->sessionId,
                extensions: $extensions,
            );
            $placeholderBytes = $placeholderHello->encode();
            $bindersFieldLength = 3 + \strlen($zeroBinder);
            $truncatedLength = \strlen($placeholderBytes) - $bindersFieldLength;

            if ($truncatedLength <= 0) {
                throw new QuicException('Invalid PreSharedKey binders length');
            }

            $truncated = \substr($placeholderBytes, 0, $truncatedLength);
            $earlySecret = Tls13KeySchedule::earlySecret($resumptionTicket->psk);
            $this->earlySecret = $earlySecret;
            $binder = Tls13KeySchedule::binderWithEarlySecret($earlySecret, $truncated);
            $finalBytes = $truncated
                . \substr($placeholderBytes, $truncatedLength, 3)
                . $binder;
            $message = new HandshakeMessage(HandshakeType::CLIENT_HELLO, \substr($finalBytes, 4));
        } else {
            $hello = new ClientHello(
                random: $random,
                sessionId: $this->sessionId,
                extensions: $extensions,
            );
            $message = $hello->toMessage();
        }

        $this->transcript->update($message->encode());

        if ($this->earlyDataOffered && $resumptionTicket !== null) {
            $earlySecret = $this->earlySecret ?? Tls13KeySchedule::earlySecret($resumptionTicket->psk);
            $earlyTrafficSecret = Tls13KeySchedule::earlyTrafficSecretWithEarlySecret(
                $earlySecret,
                $this->transcript->hash(),
            );
            $this->earlyKeys = Tls13KeySchedule::packetKeys($earlyTrafficSecret);
        }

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

        try {
            $messages = $this->buffer->push($cryptoData);
        } catch (\InvalidArgumentException|\ValueError $exception) {
            throw new QuicException($exception->getMessage(), 0x132);
        }

        try {
            foreach ($messages as $message) {
                if ($this->state === 'complete') {
                    if ($message->type === HandshakeType::KEY_UPDATE) {
                        $this->processPeerKeyUpdate(KeyUpdate::fromMessage($message));

                        continue;
                    }

                    if ($message->type === HandshakeType::NEW_SESSION_TICKET) {
                        $this->processNewSessionTicket(NewSessionTicket::fromMessage($message));

                        continue;
                    }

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

                if ($this->state === 'resumed_after_encrypted_extensions') {
                    if ($message->type === HandshakeType::CERTIFICATE_REQUEST) {
                        $this->handleCertificateRequest($message);
                        $this->state = 'finished';
                    } else {
                        $this->handleServerFinished($message, $outputs);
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
        } catch (\InvalidArgumentException|\ValueError $exception) {
            throw new QuicException($exception->getMessage(), 0x132);
        }

        return $outputs;
    }

    public function isComplete(): bool
    {
        return $this->complete;
    }

    public function createKeyUpdateMessage(bool $requestPeerUpdate = false): HandshakeMessage
    {
        if (!$this->complete) {
            throw new QuicException('Cannot send KeyUpdate before handshake completion');
        }

        return (new KeyUpdate($requestPeerUpdate))->toMessage();
    }

    public function rotateSendApplicationSecret(): void
    {
        if ($this->clientApplicationSecret === null) {
            throw new QuicException('Client application traffic secret is unavailable');
        }

        $this->clientApplicationSecret = Tls13KeySchedule::nextTrafficSecret($this->clientApplicationSecret);
        $this->refreshApplicationSecrets();
    }

    public function nextPeerApplicationKeys(): ?PacketKeys
    {
        if ($this->serverApplicationSecret === null) {
            return null;
        }

        $secret = Tls13KeySchedule::nextTrafficSecret($this->serverApplicationSecret);

        if ($this->serverHpKey === null) {
            return Tls13KeySchedule::packetKeys($secret);
        }

        return Tls13KeySchedule::updatedPacketKeys($secret, $this->serverHpKey);
    }

    public function consumeKeyUpdateRequest(): bool
    {
        $requested = $this->keyUpdateRequested;
        $this->keyUpdateRequested = false;

        return $requested;
    }

    private function processPeerKeyUpdate(KeyUpdate $update): void
    {
        if ($this->serverApplicationSecret === null) {
            throw new QuicException('Server application traffic secret is unavailable');
        }

        $this->serverApplicationSecret = Tls13KeySchedule::nextTrafficSecret($this->serverApplicationSecret);
        $this->refreshApplicationSecrets();

        if ($update->requestPeerUpdate) {
            $this->keyUpdateRequested = true;
        }
    }

    private function refreshApplicationSecrets(): void
    {
        $clientSecret = $this->clientApplicationSecret;
        $serverSecret = $this->serverApplicationSecret;

        if ($clientSecret === null || $serverSecret === null) {
            return;
        }

        if ($this->clientHpKey === null || $this->serverHpKey === null) {
            $clientKeys = Tls13KeySchedule::packetKeys($clientSecret);
            $serverKeys = Tls13KeySchedule::packetKeys($serverSecret);
            $this->clientHpKey = $clientKeys->hpKey;
            $this->serverHpKey = $serverKeys->hpKey;
        } else {
            $clientKeys = Tls13KeySchedule::updatedPacketKeys($clientSecret, $this->clientHpKey);
            $serverKeys = Tls13KeySchedule::updatedPacketKeys($serverSecret, $this->serverHpKey);
        }

        $this->applicationSecrets = new TrafficSecrets(
            $clientSecret,
            $serverSecret,
            $clientKeys,
            $serverKeys,
        );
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

    public function resumptionTicket(): ?ClientResumptionTicket
    {
        return $this->newResumptionTicket;
    }

    public function offersEarlyData(): bool
    {
        return $this->earlyDataOffered;
    }

    /**
     * Returns null until EncryptedExtensions is processed for a client that
     * offered early data; true if the server accepted it, false if rejected.
     */
    public function earlyDataAccepted(): ?bool
    {
        return $this->earlyDataAccepted;
    }

    public function earlyKeys(): ?PacketKeys
    {
        return $this->earlyKeys;
    }

    private function processNewSessionTicket(NewSessionTicket $ticket): void
    {
        $resumptionMasterSecret = $this->resumptionMasterSecret;

        if ($resumptionMasterSecret === null) {
            throw new QuicException('Resumption master secret is unavailable');
        }

        $psk = Tls13KeySchedule::resumptionPsk($resumptionMasterSecret, $ticket->nonce);
        $issuedAt = \time();
        $this->newResumptionTicket = new ClientResumptionTicket(
            $ticket->ticket,
            $psk,
            $ticket->maxEarlyDataSize(),
            $this->peerTransportParameters,
            $ticket->ageAdd,
            $issuedAt + $ticket->lifetime,
            $issuedAt,
        );
    }

    private function handleServerHello(HandshakeMessage $message): void
    {
        if ($message->type !== HandshakeType::SERVER_HELLO) {
            throw new QuicException('Expected ServerHello, received ' . $message->type->name);
        }

        $hello = ServerHello::fromMessage($message);

        if ($hello->legacyVersion !== ServerHello::LEGACY_VERSION) {
            throw new QuicException('ServerHello legacy version must be TLS 1.2');
        }

        if ($hello->compressionMethod !== 0) {
            throw new QuicException('ServerHello compression method must be null');
        }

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
        $selectedPsk = $hello->extension(ExtensionType::PRE_SHARED_KEY);

        if ($selectedPsk !== null) {
            $resumptionTicket = $this->resumptionTicket;

            if ($resumptionTicket === null || $selectedPsk !== pack('n', 0)) {
                throw new QuicException('Server selected an unexpected PSK identity');
            }

            $this->resumed = true;
            $earlySecret = $this->earlySecret ?? Tls13KeySchedule::earlySecret($resumptionTicket->psk);
        } else {
            $this->resumed = false;
            $earlySecret = Tls13KeySchedule::earlySecret();
        }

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

        $earlyData = $extensions->extension(ExtensionType::EARLY_DATA);

        if ($earlyData !== null) {
            if ($earlyData !== '') {
                throw new QuicException('EncryptedExtensions early_data extension must be empty');
            }

            if (!$this->earlyDataOffered || !$this->resumed) {
                throw new QuicException('Server accepted early_data that was not offered');
            }

            $this->earlyDataAccepted = true;
        } elseif ($this->earlyDataOffered) {
            $this->earlyDataAccepted = false;
        }

        $serverTransportParameters = $extensions->extension(ExtensionType::QUIC_TRANSPORT_PARAMETERS);

        if ($serverTransportParameters === null) {
            throw new QuicException('EncryptedExtensions has no quic_transport_parameters extension');
        }

        $this->peerTransportParameters = TransportParameters::decode($serverTransportParameters, 'server');
        $this->transcript->update($message->encode());
        $this->state = $this->resumed ? 'resumed_after_encrypted_extensions' : 'after_encrypted_extensions';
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
        $this->clientApplicationSecret = $clientApplicationSecret;
        $this->serverApplicationSecret = $serverApplicationSecret;
        $this->refreshApplicationSecrets();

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
        $this->resumptionMasterSecret = Tls13KeySchedule::resumptionMasterSecret($masterSecret, $this->transcript->hash());
        $clientFlight[] = $clientFinishedMessage;
        $outputs[] = new HandshakeOutput(EncryptionLevel::HANDSHAKE, $clientFlight);
        $this->complete = true;
        $this->state = 'complete';
    }
}
