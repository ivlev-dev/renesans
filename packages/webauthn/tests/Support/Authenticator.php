<?php

declare(strict_types=1);

namespace Renesans\WebAuthn\Tests\Support;

use OpenSSLAsymmetricKey;
use OpenSSLCertificate;
use Renesans\WebAuthn\CborByteString;
use Renesans\WebAuthn\CborEncoder;
use Renesans\WebAuthn\CborMap;
use Renesans\WebAuthn\CoseKey;
use Renesans\WebAuthn\Internal\Base64Url;
use RuntimeException;

final class Authenticator
{
    /**
     * @var array<int, TestKey>
     */
    private static array $keys = [];

    /**
     * @var array{private: OpenSSLAsymmetricKey, n: string, e: string}|null
     */
    private static ?array $rsaMaterial = null;

    public static function key(int $alg = -7): TestKey
    {
        if (isset(self::$keys[$alg])) {
            return self::$keys[$alg];
        }

        $key = match ($alg) {
            -7 => self::ecKey(-7, 'prime256v1', 1, 32),
            -35 => self::ecKey(-35, 'secp384r1', 2, 48),
            -36 => self::ecKey(-36, 'secp521r1', 3, 66),
            -8 => self::ed25519Key(),
            -257, -258, -259 => self::rsaKey($alg),
            default => throw new RuntimeException('Unsupported test key algorithm.'),
        };

        self::$keys[$alg] = $key;

        return $key;
    }

    public static function sign(TestKey $key, string $data): string
    {
        if ($key->alg === -8) {
            $secret = $key->privateKey;
            if (!is_string($secret) || $secret === '') {
                throw new RuntimeException('Ed25519 test key must contain a secret key string.');
            }

            return sodium_crypto_sign_detached($data, $secret);
        }

        if (!$key->privateKey instanceof OpenSSLAsymmetricKey) {
            throw new RuntimeException('OpenSSL test key is invalid.');
        }

        return self::opensslSign($key->privateKey, $data, $key->alg);
    }

    public static function opensslSign(OpenSSLAsymmetricKey $privateKey, string $data, int $alg = -7): string
    {
        $digest = CoseKey::opensslAlgorithm($alg);

        if ($digest === null) {
            throw new RuntimeException('Unsupported OpenSSL signing algorithm.');
        }

        $signature = '';

        if (!openssl_sign($data, $signature, $privateKey, $digest)) {
            throw new RuntimeException('OpenSSL signing failed.');
        }

        return $signature;
    }

    public static function coseKeyBytes(TestKey $key): string
    {
        return CoseKey::fromArray($key->coseKey)->toCbor();
    }

    public static function authDataRegistration(
        TestKey $key,
        string $rpId,
        string $credentialId,
        int $flags = 0x45,
        int $signCount = 0,
        string $aaguidHex = '00112233445566778899aabbccddeeff',
        ?string $extensionsCbor = null,
    ): string {
        $aaguid = hex2bin($aaguidHex);

        if ($aaguid === false || strlen($aaguid) !== 16) {
            throw new RuntimeException('AAGUID must be 16 bytes.');
        }

        if ($extensionsCbor !== null) {
            $flags |= 0x80;
        }

        return hash('sha256', $rpId, true)
            . chr($flags & 0xFF)
            . pack('N', $signCount)
            . $aaguid
            . pack('n', strlen($credentialId))
            . $credentialId
            . self::coseKeyBytes($key)
            . ($extensionsCbor ?? '');
    }

    public static function authDataAuthentication(
        string $rpId,
        int $flags = 0x05,
        int $signCount = 0,
        ?string $extensionsCbor = null,
    ): string {
        if ($extensionsCbor !== null) {
            $flags |= 0x80;
        }

        return hash('sha256', $rpId, true)
            . chr($flags & 0xFF)
            . pack('N', $signCount)
            . ($extensionsCbor ?? '');
    }

    /**
     * @param array<string, mixed> $extra
     */
    public static function clientData(
        string $type,
        string $challenge,
        string $origin = 'https://example.com',
        bool $crossOrigin = false,
        array $extra = [],
    ): string {
        return json_encode(
            array_merge([
                'type' => $type,
                'challenge' => $challenge,
                'origin' => $origin,
                'crossOrigin' => $crossOrigin,
            ], $extra),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
        );
    }

    /**
     * @param array<int|string, mixed> $attStmt
     */
    public static function attestationObject(string $fmt, array $attStmt, string $authData): string
    {
        return (new CborEncoder())->encode([
            'fmt' => $fmt,
            'attStmt' => new CborMap($attStmt),
            'authData' => new CborByteString($authData),
        ]);
    }

    public static function noneAttestation(string $authData): string
    {
        return self::attestationObject('none', [], $authData);
    }

    public static function packedSelfAttestation(TestKey $key, string $authData, string $clientDataJson): string
    {
        $signature = self::sign($key, $authData . hash('sha256', $clientDataJson, true));

        return self::attestationObject('packed', [
            'alg' => $key->alg,
            'sig' => new CborByteString($signature),
        ], $authData);
    }

    /**
     * @return array{attestationObject: string, leafPem: string, privateKey: OpenSSLAsymmetricKey}
     */
    public static function packedX5cAttestation(
        TestKey $key,
        string $authData,
        string $clientDataJson,
        int $leafAlg = -7,
    ): array {
        $leaf = match ($leafAlg) {
            -7 => self::ecKey(-7, 'prime256v1', 1, 32),
            -35 => self::ecKey(-35, 'secp384r1', 2, 48),
            -36 => self::ecKey(-36, 'secp521r1', 3, 66),
            default => self::ecKey(-7, 'prime256v1', 1, 32),
        };

        $privateKey = $leaf->privateKey;
        if (!$privateKey instanceof OpenSSLAsymmetricKey) {
            throw new RuntimeException('Attestation leaf private key must be an OpenSSL key.');
        }

        $csr = openssl_csr_new(['commonName' => 'WebAuthn Test Attestation'], $privateKey, ['digest_alg' => 'sha256']);
        if (!$csr instanceof \OpenSSLCertificateSigningRequest) {
            throw new RuntimeException('Unable to create test attestation certificate request.');
        }
        $certificate = openssl_csr_sign($csr, null, $privateKey, 1, ['digest_alg' => 'sha256']);
        $pem = '';

        if (!$certificate instanceof OpenSSLCertificate || !openssl_x509_export($certificate, $pem)) {
            throw new RuntimeException('Unable to create test attestation certificate.');
        }

        $leafPem = $pem;
        $der = self::pemBodyToDer($leafPem);
        $signature = self::opensslSign($privateKey, $authData . hash('sha256', $clientDataJson, true), $leafAlg);

        return [
            'attestationObject' => self::attestationObject('packed', [
                'alg' => $leafAlg,
                'sig' => new CborByteString($signature),
                'x5c' => [new CborByteString($der)],
            ], $authData),
            'leafPem' => $leafPem,
            'privateKey' => $privateKey,
        ];
    }

    /**
     * @param list<string> $transports
     * @return array{clientDataJSON: string, attestationObject: string, transports: list<string>}
     */
    public static function registrationResponse(
        string $credentialId,
        string $clientDataJson,
        string $attestationObject,
        array $transports = [],
    ): array {
        return [
            'clientDataJSON' => Base64Url::encode($clientDataJson),
            'attestationObject' => Base64Url::encode($attestationObject),
            'transports' => $transports,
        ];
    }

    /**
     * @return array{clientDataJSON: string, authenticatorData: string, signature: string, credentialId: string, userHandle: string|null}
     */
    public static function authenticationResponse(
        string $credentialId,
        string $clientDataJson,
        string $authData,
        TestKey $key,
        ?string $userHandle = null,
    ): array {
        $signature = self::sign($key, $authData . hash('sha256', $clientDataJson, true));

        return [
            'clientDataJSON' => Base64Url::encode($clientDataJson),
            'authenticatorData' => Base64Url::encode($authData),
            'signature' => Base64Url::encode($signature),
            'credentialId' => Base64Url::encode($credentialId),
            'userHandle' => $userHandle === null ? null : Base64Url::encode($userHandle),
        ];
    }

    private static function ecKey(int $alg, string $curve, int $crv, int $length): TestKey
    {
        $resource = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => $curve,
        ]);

        if (!$resource instanceof OpenSSLAsymmetricKey) {
            throw new RuntimeException('Unable to generate EC test key.');
        }

        $details = openssl_pkey_get_details($resource);
        $ec = $details === false ? null : ($details['ec'] ?? null);
        $publicPem = $details === false ? null : ($details['key'] ?? null);

        if (!is_array($ec) || !isset($ec['x'], $ec['y']) || !is_string($ec['x']) || !is_string($ec['y']) || !is_string($publicPem)) {
            throw new RuntimeException('Unable to read EC test key details.');
        }

        $x = str_pad($ec['x'], $length, "\x00", STR_PAD_LEFT);
        $y = str_pad($ec['y'], $length, "\x00", STR_PAD_LEFT);

        return new TestKey($alg, $resource, [
            1 => 2,
            3 => $alg,
            -1 => $crv,
            -2 => substr($x, -$length),
            -3 => substr($y, -$length),
        ], $publicPem);
    }

    private static function ed25519Key(): TestKey
    {
        $pair = sodium_crypto_sign_keypair();
        $public = sodium_crypto_sign_publickey($pair);
        $secret = sodium_crypto_sign_secretkey($pair);
        $pem = CoseKey::fromArray([1 => 1, 3 => -8, -1 => 6, -2 => $public])->publicKeyPem();

        return new TestKey(-8, $secret, [
            1 => 1,
            3 => -8,
            -1 => 6,
            -2 => $public,
        ], $pem);
    }

    private static function rsaKey(int $alg): TestKey
    {
        if (self::$rsaMaterial === null) {
            $resource = openssl_pkey_new([
                'private_key_type' => OPENSSL_KEYTYPE_RSA,
                'private_key_bits' => 2048,
            ]);

            if (!$resource instanceof OpenSSLAsymmetricKey) {
                throw new RuntimeException('Unable to generate RSA test key.');
            }

            $details = openssl_pkey_get_details($resource);
            $rsa = $details === false ? null : ($details['rsa'] ?? null);

            if (!is_array($rsa) || !isset($rsa['n'], $rsa['e']) || !is_string($rsa['n']) || !is_string($rsa['e'])) {
                throw new RuntimeException('Unable to read RSA test key details.');
            }

            self::$rsaMaterial = ['private' => $resource, 'n' => $rsa['n'], 'e' => $rsa['e']];
        }

        $material = self::$rsaMaterial;

        return new TestKey($alg, $material['private'], [
            1 => 3,
            3 => $alg,
            -1 => $material['n'],
            -2 => $material['e'],
        ], CoseKey::fromArray([1 => 3, 3 => $alg, -1 => $material['n'], -2 => $material['e']])->publicKeyPem());
    }

    private static function pemBodyToDer(string $pem): string
    {
        $body = preg_replace('/-----BEGIN CERTIFICATE-----|-----END CERTIFICATE-----|\s+/', '', $pem);
        $der = base64_decode($body ?? '', true);

        if ($der === false) {
            throw new RuntimeException('Unable to decode PEM certificate.');
        }

        return $der;
    }
}
