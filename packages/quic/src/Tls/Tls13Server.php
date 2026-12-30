<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

use InvalidArgumentException;
use OpenSSLAsymmetricKey;
use Renesans\Quic\Crypto\PacketKeys;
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

    private ?string $clientApplicationSecret = null;

    private ?string $serverApplicationSecret = null;

    private bool $keyUpdateRequested = false;

    private ?string $resumptionMasterSecret = null;

    private ?PacketKeys $earlyKeys = null;

    private ?string $clientHpKey = null;

    private ?string $serverHpKey = null;

    private bool $earlyDataAccepted = false;

    private int $earlyDataLimit = 0;

    private int $nextTicketNonce = 0;

    /** @var list<string> */
    private readonly array $certificateDers;

    private string $certificateRequestContext = '';


    /**
     * @param OpenSSLAsymmetricKey|string $privateKey PEM or OpenSSL private key
     * @param string|list<string> $certificate
     */
    public function __construct(
        private readonly OpenSSLAsymmetricKey|string $privateKey,
        string|array $certificate,
        private readonly int $signatureScheme = CertificateVerify::ECDSA_SECP256R1_SHA256,
        private readonly ?string $alpn = 'h3',
        private readonly string $quicTransportParameters = '',
        private readonly ?CertificateValidator $clientCertificateValidator = null,
        private readonly ?ServerTicketStore $ticketStore = null,
    ) {
        $certificates = \is_array($certificate) ? $certificate : [$certificate];
        $ders = [];

        foreach ($certificates as $entry) {
            if (!self::isString($entry) || $entry === '') {
                continue;
            }

            if (\str_contains($entry, '-----BEGIN CERTIFICATE-----')) {
                foreach (X509::dersFromPem($entry) as $der) {
                    $ders[] = $der;
                }
            } else {
                $ders[] = $entry;
            }
        }

        $this->certificateDers = $ders;

        if ($this->certificateDers === [] || $this->certificateDers[0] === '') {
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
        } catch (\InvalidArgumentException|\ValueError $exception) {
            throw new QuicException($exception->getMessage(), 0x132);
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

    public function createKeyUpdateMessage(bool $requestPeerUpdate = false): HandshakeMessage
    {
        if (!$this->complete) {
            throw new QuicException('Cannot send KeyUpdate before handshake completion');
        }

        return (new KeyUpdate($requestPeerUpdate))->toMessage();
    }

    public function rotateSendApplicationSecret(): void
    {
        if ($this->serverApplicationSecret === null) {
            throw new QuicException('Server application traffic secret is unavailable');
        }

        $this->serverApplicationSecret = Tls13KeySchedule::nextTrafficSecret($this->serverApplicationSecret);
        $this->refreshApplicationSecrets();
    }

    public function nextPeerApplicationKeys(): ?PacketKeys
    {
        if ($this->clientApplicationSecret === null) {
            return null;
        }

        $secret = Tls13KeySchedule::nextTrafficSecret($this->clientApplicationSecret);

        if ($this->clientHpKey === null) {
            return Tls13KeySchedule::packetKeys($secret);
        }

        return Tls13KeySchedule::updatedPacketKeys($secret, $this->clientHpKey);
    }

    public function consumeKeyUpdateRequest(): bool
    {
        $requested = $this->keyUpdateRequested;
        $this->keyUpdateRequested = false;

        return $requested;
    }

    public function earlyKeys(): ?PacketKeys
    {
        return $this->earlyKeys;
    }

    public function isEarlyDataAccepted(): bool
    {
        return $this->earlyDataAccepted;
    }

    public function earlyDataLimit(): int
    {
        return $this->earlyDataLimit;
    }

    private function processPeerKeyUpdate(KeyUpdate $update): void
    {
        if ($this->clientApplicationSecret === null) {
            throw new QuicException('Client application traffic secret is unavailable');
        }

        $this->clientApplicationSecret = Tls13KeySchedule::nextTrafficSecret($this->clientApplicationSecret);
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

        $this->peerTransportParameters = TransportParameters::decode($clientTransportParameters, 'client');
        $selected = $this->selectResumptionPsk($hello, $message);
        $selectedPsk = $selected['psk'] ?? null;
        $selectedTicket = $selected['ticket'] ?? null;
        $selectedMaxEarlyData = $selected['maxEarlyData'] ?? 0;

        if ($selectedPsk === null && !\in_array($this->signatureScheme, $hello->signatureAlgorithms(), true)) {
            throw new QuicException('ClientHello does not offer configured signature scheme');
        }
        $earlyDataExtension = $hello->extension(ExtensionType::EARLY_DATA);
        $earlyDataOffered = $earlyDataExtension !== null;

        if ($earlyDataOffered && $earlyDataExtension !== '') {
            throw new QuicException('ClientHello early_data extension must be empty');
        }

        $this->transcript->update($message->encode());
        $acceptEarlyData = false;

        if ($selectedTicket !== null && $earlyDataOffered && $selectedMaxEarlyData > 0) {
            $acceptEarlyData = $this->ticketStore?->consumeEarlyData($selectedTicket) ?? false;
        }

        $selectedEarlySecret = $selected['earlySecret'] ?? null;

        if ($acceptEarlyData && $selectedPsk !== null) {
            $earlyTrafficSecret = Tls13KeySchedule::earlyTrafficSecretWithEarlySecret(
                $selectedEarlySecret ?? Tls13KeySchedule::earlySecret($selectedPsk),
                $this->transcript->hash(),
            );
            $this->earlyKeys = Tls13KeySchedule::packetKeys($earlyTrafficSecret);
            $this->earlyDataAccepted = true;
            $this->earlyDataLimit = $selectedMaxEarlyData;
        }

        $serverKey = X25519::generate();
        $sharedSecret = $serverKey->sharedSecret($clientKeyShare);
        $earlySecret = $selectedEarlySecret ?? Tls13KeySchedule::earlySecret($selectedPsk);
        $handshakeSecret = Tls13KeySchedule::handshakeSecret($earlySecret, $sharedSecret);

        $serverHello = new ServerHello(
            random: \random_bytes(32),
            sessionId: $hello->sessionId,
            cipherSuite: ExtensionType::TLS_AES_128_GCM_SHA256,
            compressionMethod: 0,
            extensions: $selectedPsk === null
                ? [
                    Tls13Extensions::supportedVersionsServer(),
                    Tls13Extensions::keyShareServer($serverKey->publicKey),
                ]
                : [
                    Tls13Extensions::supportedVersionsServer(),
                    Tls13Extensions::keyShareServer($serverKey->publicKey),
                    PreSharedKey::serverSelection(0),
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

        if ($acceptEarlyData) {
            $encryptedExtensionsList[] = Tls13Extensions::earlyData();
        }

        $encryptedExtensionsList[] = Tls13Extensions::quicTransportParameters($this->quicTransportParameters);

        $encryptedExtensionsMessage = new EncryptedExtensions($encryptedExtensionsList)->toMessage();
        $this->transcript->update($encryptedExtensionsMessage->encode());
        $handshakeMessages = [$encryptedExtensionsMessage];

        if ($selectedPsk === null) {
            if ($this->clientCertificateValidator !== null) {
                $certificateRequestMessage = CertificateRequest::default()->toMessage();
                $this->certificateRequestContext = '';
                $this->transcript->update($certificateRequestMessage->encode());
                $handshakeMessages[] = $certificateRequestMessage;
            }

            $certificateEntries = [];

            foreach ($this->certificateDers as $der) {
                $certificateEntries[] = new CertificateEntry($der);
            }

            $certificateMessage = new CertificateMessage($certificateEntries)->toMessage();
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
        } elseif ($this->clientCertificateValidator !== null) {
            $certificateRequestMessage = CertificateRequest::default()->toMessage();
            $this->certificateRequestContext = '';
            $this->transcript->update($certificateRequestMessage->encode());
            $handshakeMessages[] = $certificateRequestMessage;
        }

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
        $this->clientApplicationSecret = $clientApplicationSecret;
        $this->serverApplicationSecret = $serverApplicationSecret;
        $this->refreshApplicationSecrets();

        $outputs[] = new HandshakeOutput(EncryptionLevel::HANDSHAKE, $handshakeMessages);

        if ($this->clientCertificateValidator !== null) {
            $this->state = 'client_certificate';
        } else {
            $this->state = 'client_finished';
        }
    }

    public function issueNewSessionTicket(int $lifetime = 86_400, int $ageAdd = 0, int $maxEarlyData = 0): NewSessionTicket
    {
        if (!$this->complete) {
            throw new QuicException('Cannot issue session ticket before handshake completion');
        }

        $resumptionMasterSecret = $this->resumptionMasterSecret;

        if ($resumptionMasterSecret === null) {
            throw new QuicException('Resumption master secret is unavailable');
        }

        if ($lifetime < 0 || $lifetime > 604_800) {
            throw new QuicException('Session ticket lifetime must not exceed 7 days');
        }

        $nonce = \pack('N', $this->nextTicketNonce++);
        $ticket = \random_bytes(32);
        $psk = Tls13KeySchedule::resumptionPsk($resumptionMasterSecret, $nonce);
        $extensions = [];

        if ($maxEarlyData > 0) {
            $extensions[] = new TlsExtension(ExtensionType::EARLY_DATA, \pack('N', $maxEarlyData));
        }

        $this->ticketStore?->store($ticket, $psk, $lifetime, $maxEarlyData, $ageAdd);

        return new NewSessionTicket($lifetime, $ageAdd, $nonce, $ticket, $extensions);
    }

    /**
     * @return array{psk: string, maxEarlyData: int, ticket: string, earlySecret: string}|null
     */
    private function selectResumptionPsk(ClientHello $hello, HandshakeMessage $message): ?array
    {
        $data = $hello->extension(ExtensionType::PRE_SHARED_KEY);

        if ($data === null || $this->ticketStore === null) {
            return null;
        }

        if (!\in_array(1, $hello->pskKeyExchangeModes(), true)) {
            return null;
        }

        $parsed = PreSharedKey::parse($data);
        $messageBytes = $message->encode();
        $truncatedLength = \strlen($messageBytes) - $parsed['bindersFieldLength'];

        if ($truncatedLength <= 0) {
            throw new QuicException('Invalid PreSharedKey binders length');
        }

        $truncated = \substr($messageBytes, 0, $truncatedLength);

        foreach ($parsed['identities'] as $index => $identity) {
            $entry = $this->ticketStore->get($identity['ticket']);

            if ($entry === null) {
                continue;
            }

            $binder = $parsed['binders'][$index] ?? null;

            if ($binder === null) {
                throw new QuicException('Invalid TLS 1.3 PSK binder');
            }

            $expectedAge = (((\time() - $entry['issuedAt']) * 1000 + $entry['ageAdd']) & 0xFFFF_FFFF);
            $difference = \abs($identity['age'] - $expectedAge);
            $difference = \min($difference, 0x1_0000_0000 - $difference);

            if ($difference > 120_000) {
                continue;
            }

            $earlySecret = Tls13KeySchedule::earlySecret($entry['psk']);

            if (!\hash_equals(Tls13KeySchedule::binderWithEarlySecret($earlySecret, $truncated), $binder)) {
                throw new QuicException('Invalid TLS 1.3 PSK binder');
            }

            return [
                'psk' => $entry['psk'],
                'maxEarlyData' => $entry['maxEarlyData'],
                'ticket' => $identity['ticket'],
                'earlySecret' => $earlySecret,
            ];
        }

        return null;
    }

    private function handleClientCertificate(HandshakeMessage $message): void
    {
        if ($message->type !== HandshakeType::CERTIFICATE) {
            throw new QuicException('Expected client Certificate, received ' . $message->type->name);
        }

        $certificate = CertificateMessage::fromMessage($message);

        if ($certificate->requestContext !== $this->certificateRequestContext) {
            throw new QuicException('Client Certificate request context mismatch');
        }

        if ($certificate->entries === []) {
            throw new QuicException('Client Certificate message is empty');
        }

        $validator = $this->clientCertificateValidator;

        if ($validator === null) {
            throw new \LogicException('Client certificate validator is not configured');
        }

        $validator->validateChain($certificate, purpose: 'client');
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
        $masterSecret = $this->masterSecret;

        if ($masterSecret === null) {
            throw new QuicException('Master secret is unavailable');
        }

        $this->resumptionMasterSecret = Tls13KeySchedule::resumptionMasterSecret($masterSecret, $this->transcript->hash());
        $this->complete = true;
        $this->state = 'complete';
    }

    private static function isString(mixed $value): bool
    {
        return \is_string($value);
    }
}
