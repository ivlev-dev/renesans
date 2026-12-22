<?php

declare(strict_types=1);

namespace Renesans\Jwt\Tests;

use OpenSSLAsymmetricKey;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Jwt\Algorithm;
use Renesans\Jwt\Base64Url;
use Renesans\Jwt\Exception\KeyNotFoundException;
use Renesans\Jwt\Exception\SignatureException;
use Renesans\Jwt\Exception\UnsupportedAlgorithmException;
use Renesans\Jwt\JwtManager;
use Renesans\Jwt\JwtOptions;
use Renesans\Jwt\Key\EcKey;
use Renesans\Jwt\Key\EdDsaKey;
use Renesans\Jwt\Key\HmacKey;
use Renesans\Jwt\Key\KeySet;
use Renesans\Jwt\Key\RsaKey;
use Renesans\Jwt\Tests\Support\KeyFixtures;

final class TokenTest extends TestCase
{
    private const SECRET = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

    private const EXP = 4_000_000_000;

    /**
     * @return iterable<string, array{HmacKey}>
     */
    public static function hmacProvider(): iterable
    {
        yield 'HS256' => [new HmacKey(self::SECRET, 'hmac', Algorithm::HS256)];
        yield 'HS384' => [new HmacKey(self::SECRET, 'hmac', Algorithm::HS384)];
        yield 'HS512' => [new HmacKey(self::SECRET, 'hmac', Algorithm::HS512)];
    }

    #[Test]
    #[DataProvider('hmacProvider')]
    public function issuesAndValidatesHmacTokens(HmacKey $key): void
    {
        $manager = new JwtManager($key);
        $token = $manager->issue(['sub' => 'user-1', 'name' => 'Test', 'exp' => self::EXP], algorithm: $key->algorithm()?->value);

        $jwt = $manager->validate($token);

        self::assertSame($key->algorithm()?->value, $jwt->getHeader()['alg']);
        self::assertSame('JWT', $jwt->getHeader()['typ']);
        self::assertSame('hmac', $jwt->getHeader()['kid']);
        self::assertSame('user-1', $jwt->getSubject());
        self::assertSame('Test', $jwt->getClaim('name'));
        self::assertSame(['sub' => 'user-1', 'name' => 'Test'], array_intersect_key($jwt->getClaims(), ['sub' => true, 'name' => true]));
        self::assertNotNull($jwt->getIssuedAt());
        self::assertSame($token, $jwt->raw());
        self::assertSame($token, $jwt->getToken());
    }

    #[Test]
    public function usesDefaultAlgorithmAndAllowsExplicitOverride(): void
    {
        $key = new HmacKey(self::SECRET);
        $manager = new JwtManager($key);

        $defaultToken = $manager->issue(['sub' => 'a', 'exp' => self::EXP]);
        self::assertSame(Algorithm::HS256, $manager->validate($defaultToken)->getAlgorithm());

        $explicitToken = $manager->issue(['sub' => 'a', 'exp' => self::EXP], algorithm: 'HS512');
        self::assertSame(Algorithm::HS512, $manager->validate($explicitToken)->getAlgorithm());
    }

    #[Test]
    public function issuesAndValidatesRsaTokens(): void
    {
        foreach (['RS256', 'RS384', 'RS512'] as $algorithm) {
            $issuer = new JwtManager(new RsaKey(KeyFixtures::rsaPrivatePem(), 'rsa-1'));
            $validator = new JwtManager(new RsaKey(KeyFixtures::rsaPublicPem(), 'rsa-1'));

            $token = $issuer->issue(['sub' => 'rsa-user', 'exp' => self::EXP], algorithm: $algorithm);
            $jwt = $validator->validate($token);

            self::assertSame($algorithm, $jwt->getHeader()['alg']);
            self::assertSame('rsa-1', $jwt->getHeader()['kid']);
            self::assertSame('rsa-user', $jwt->getSubject());
        }
    }

    #[Test]
    public function issuesAndValidatesRsaTokensFromOpenSslObjects(): void
    {
        $private = KeyFixtures::rsaPrivateKey();
        $details = openssl_pkey_get_details($private);
        self::assertNotFalse($details);
        $public = openssl_pkey_get_public((string) $details['key']);
        self::assertInstanceOf(OpenSSLAsymmetricKey::class, $public);

        $manager = new JwtManager(new RsaKey($private));
        $token = $manager->issue(['sub' => 'rsa-object', 'exp' => self::EXP], algorithm: 'RS256');

        $validator = new JwtManager(new RsaKey($public));
        self::assertSame('rsa-object', $validator->validate($token)->getSubject());
    }

    /**
     * @return iterable<string, array{string, string, int}>
     */
    public static function ecdsaProvider(): iterable
    {
        yield 'ES256' => ['prime256v1', 'ES256', 64];
        yield 'ES384' => ['secp384r1', 'ES384', 96];
        yield 'ES512' => ['secp521r1', 'ES512', 132];
    }

    #[Test]
    #[DataProvider('ecdsaProvider')]
    public function issuesAndValidatesEcdsaTokensWithRawSignatures(string $curve, string $algorithm, int $signatureLength): void
    {
        $issuer = new JwtManager(new EcKey(KeyFixtures::ecPrivatePem($curve), 'ec-1'));
        $validator = new JwtManager(new EcKey(KeyFixtures::ecPublicPem($curve), 'ec-1'));

        $token = $issuer->issue(['sub' => 'ec-user', 'exp' => self::EXP], algorithm: $algorithm);
        $jwt = $validator->validate($token);

        self::assertSame($algorithm, $jwt->getHeader()['alg']);
        self::assertSame($signatureLength, strlen($jwt->getSignature()));
        self::assertSame('ec-user', $jwt->getSubject());
    }

    #[Test]
    public function issuesAndValidatesEdDsaTokensFromSodiumKeys(): void
    {
        $issuer = new JwtManager(new EdDsaKey(KeyFixtures::edSecretKey(), 'ed-1'));
        $validator = new JwtManager(new EdDsaKey(KeyFixtures::edPublicKey(), 'ed-1'));

        $token = $issuer->issue(['sub' => 'ed-user', 'exp' => self::EXP], algorithm: 'EdDSA');
        $jwt = $validator->validate($token);

        self::assertSame('EdDSA', $jwt->getHeader()['alg']);
        self::assertSame(64, strlen($jwt->getSignature()));
        self::assertSame('ed-user', $jwt->getSubject());
    }

    #[Test]
    public function issuesAndValidatesEdDsaTokensFromPemAndOpenSslKeys(): void
    {
        $private = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_ED25519]);
        self::assertNotFalse($private);
        $privatePem = '';
        self::assertTrue(openssl_pkey_export($private, $privatePem));
        $details = openssl_pkey_get_details($private);
        self::assertNotFalse($details);
        $publicPem = (string) $details['key'];

        $pemIssuer = new JwtManager(new EdDsaKey($privatePem));
        $openSslIssuer = new JwtManager(new EdDsaKey($private));
        $publicValidator = new JwtManager(new EdDsaKey($publicPem));

        $token = $pemIssuer->issue(['sub' => 'ed-pem', 'exp' => self::EXP], algorithm: 'EdDSA');
        self::assertSame('ed-pem', $publicValidator->validate($token)->getSubject());

        $other = $openSslIssuer->issue(['sub' => 'ed-openssl', 'exp' => self::EXP], algorithm: 'EdDSA');
        self::assertSame('ed-openssl', $publicValidator->validate($other)->getSubject());
    }

    #[Test]
    public function issuePreservesExplicitTimeClaimsAndEscapesJson(): void
    {
        $key = new HmacKey(self::SECRET);
        $manager = new JwtManager($key);
        $token = $manager->issue([
            'sub' => 'u',
            'path' => '/a/b',
            'iat' => 111,
            'nbf' => 112,
            'exp' => 9999999999,
        ]);

        $parts = explode('.', $token);
        $payload = Base64Url::decode($parts[1]);

        self::assertStringContainsString('"/a/b"', $payload);
        self::assertStringNotContainsString('\\/a\\/b', $payload);

        $jwt = $manager->validate($token);
        self::assertSame(111, $jwt->getIssuedAt());
        self::assertSame(112, $jwt->getNotBefore());
        self::assertSame(9999999999, $jwt->getExpiration());
        self::assertSame('/a/b', $jwt->getClaim('path'));
    }

    #[Test]
    public function exposesTypAndKidOptions(): void
    {
        $manager = new JwtManager(new HmacKey(self::SECRET, 'kid-1'));
        $jwt = $manager->validate($manager->issue(['sub' => 'u', 'exp' => self::EXP]));
        self::assertSame('JWT', $jwt->getHeader()['typ']);
        self::assertSame('kid-1', $jwt->getKeyId());

        $custom = new JwtManager(new HmacKey(self::SECRET, 'kid-2'), new \Renesans\Jwt\JwtOptions(typ: 'at+jwt'));
        self::assertSame('at+jwt', $custom->validate($custom->issue(['sub' => 'u', 'exp' => self::EXP]))->getHeader()['typ']);

        $withoutTyp = new JwtManager(new HmacKey(self::SECRET), new \Renesans\Jwt\JwtOptions(typ: null));
        self::assertArrayNotHasKey('typ', $withoutTyp->validate($withoutTyp->issue(['sub' => 'u', 'exp' => self::EXP]))->getHeader());
    }

    #[Test]
    public function rejectsTamperedPayload(): void
    {
        $manager = new JwtManager(new HmacKey(self::SECRET));
        $token = $manager->issue(['sub' => 'alice', 'exp' => self::EXP]);
        $parts = explode('.', $token);
        $parts[1] = Base64Url::encode('{"sub":"eve","iat":1}');

        $this->expectException(SignatureException::class);
        $manager->validate($parts[0] . '.' . $parts[1] . '.' . $parts[2]);
    }

    #[Test]
    public function rejectsTamperedSignature(): void
    {
        $manager = new JwtManager(new HmacKey(self::SECRET));
        $token = $manager->issue(['sub' => 'alice', 'exp' => self::EXP]);
        $parts = explode('.', $token);
        $signature = $parts[2];
        $signature[0] = $signature[0] === 'A' ? 'B' : 'A';
        $parts[2] = $signature;

        $this->expectException(SignatureException::class);
        $manager->validate(implode('.', $parts));
    }

    #[Test]
    public function rejectsWrongVerificationKey(): void
    {
        $token = (new JwtManager(new HmacKey(self::SECRET . '-a')))->issue(['sub' => 'alice', 'exp' => self::EXP]);

        $this->expectException(SignatureException::class);
        (new JwtManager(new HmacKey(self::SECRET . '-b')))->validate($token);
    }

    #[Test]
    public function rejectsWrongAsymmetricKey(): void
    {
        $token = (new JwtManager(new RsaKey(KeyFixtures::rsaPrivatePem())))->issue(['sub' => 'a', 'exp' => self::EXP], algorithm: 'RS256');
        $otherDetails = openssl_pkey_get_details(KeyFixtures::rsaOtherPrivateKey());
        self::assertNotFalse($otherDetails);

        $this->expectException(SignatureException::class);
        (new JwtManager(new RsaKey((string) $otherDetails['key'])))->validate($token);
    }

    #[Test]
    public function rejectsAlgNoneHeader(): void
    {
        $header = Base64Url::encode('{"alg":"none","typ":"JWT"}');
        $payload = Base64Url::encode('{"sub":"alice"}');
        $token = $header . '.' . $payload . '.' . Base64Url::encode('sig');

        $this->expectException(UnsupportedAlgorithmException::class);
        (new JwtManager(new HmacKey(self::SECRET)))->validate($token);
    }

    #[Test]
    public function rejectsUnknownAlgorithmHeader(): void
    {
        $header = Base64Url::encode('{"alg":"HS999","typ":"JWT"}');
        $payload = Base64Url::encode('{"sub":"alice"}');
        $token = $header . '.' . $payload . '.' . Base64Url::encode('sig');

        $this->expectException(UnsupportedAlgorithmException::class);
        (new JwtManager(new HmacKey(self::SECRET)))->validate($token);
    }

    #[Test]
    public function rejectsHmacTokenWhenKeySetOnlyContainsRsaKey(): void
    {
        $rsaPublic = KeyFixtures::rsaPublicPem();
        $header = Base64Url::encode('{"alg":"HS256","kid":"rsa-1","typ":"JWT"}');
        $payload = Base64Url::encode('{"sub":"alice"}');
        $signature = Base64Url::encode(hash_hmac('sha256', $header . '.' . $payload, $rsaPublic, true));
        $token = $header . '.' . $payload . '.' . $signature;

        $keys = new KeySet([new RsaKey($rsaPublic, 'rsa-1')]);

        $this->expectException(KeyNotFoundException::class);
        (new JwtManager($keys))->validate($token);
    }

    #[Test]
    public function rejectsHmacTokenWithoutKidWhenKeySetOnlyContainsRsaKey(): void
    {
        $rsaPublic = KeyFixtures::rsaPublicPem();
        $header = Base64Url::encode('{"alg":"HS256","typ":"JWT"}');
        $payload = Base64Url::encode('{"sub":"alice"}');
        $signature = Base64Url::encode(hash_hmac('sha256', $header . '.' . $payload, $rsaPublic, true));

        $keys = new KeySet([new RsaKey($rsaPublic)]);

        $this->expectException(KeyNotFoundException::class);
        (new JwtManager($keys))->validate($header . '.' . $payload . '.' . $signature);
    }

    #[Test]
    public function rejectsHmacTokenWithRsaKidWhenKeySetContainsBothKeyTypes(): void
    {
        $rsaPublic = KeyFixtures::rsaPublicPem();
        $header = Base64Url::encode('{"alg":"HS256","kid":"rsa-1","typ":"JWT"}');
        $payload = Base64Url::encode('{"sub":"alice"}');
        $signature = Base64Url::encode(hash_hmac('sha256', $header . '.' . $payload, $rsaPublic, true));
        $keys = new KeySet([
            new HmacKey(self::SECRET, 'hmac-1'),
            new RsaKey($rsaPublic, 'rsa-1'),
        ]);

        $this->expectException(KeyNotFoundException::class);
        (new JwtManager($keys))->validate($header . '.' . $payload . '.' . $signature);
    }

    #[Test]
    public function rejectsRsaTokenWhenKeySetContainsHmacKeyWithSameKid(): void
    {
        $issuer = new JwtManager(new RsaKey(KeyFixtures::rsaPrivatePem(), 'shared'));
        $token = $issuer->issue(['sub' => 'alice', 'exp' => self::EXP], algorithm: 'RS256');
        $keys = new KeySet([new HmacKey(self::SECRET, 'shared')]);

        $this->expectException(KeyNotFoundException::class);
        (new JwtManager($keys))->validate($token);
    }

    #[Test]
    public function rejectsAlgorithmConfusionInEcdsaKeySet(): void
    {
        $header = Base64Url::encode('{"alg":"HS256","kid":"ec-1","typ":"JWT"}');
        $payload = Base64Url::encode('{"sub":"alice"}');
        $signature = Base64Url::encode(hash_hmac('sha256', $header . '.' . $payload, KeyFixtures::ecPublicPem('prime256v1'), true));
        $keys = new KeySet([new EcKey(KeyFixtures::ecPublicPem('prime256v1'), 'ec-1')]);

        $this->expectException(KeyNotFoundException::class);
        (new JwtManager($keys))->validate($header . '.' . $payload . '.' . $signature);
    }

    #[Test]
    public function validatesAlternatingKidsWithoutHeaderCacheLeak(): void
    {
        $keyA = new HmacKey(self::SECRET . '-a', 'a');
        $keyB = new HmacKey(self::SECRET . '-b', 'b');
        $manager = new JwtManager(new KeySet([$keyA, $keyB]));
        $tokenA = $manager->issue(['sub' => 'a', 'exp' => self::EXP], 'a');
        $tokenB = $manager->issue(['sub' => 'b', 'exp' => self::EXP], 'b');

        self::assertSame('a', $manager->validate($tokenA)->getKeyId());
        self::assertSame('b', $manager->validate($tokenB)->getKeyId());
        self::assertSame('a', $manager->validate($tokenA)->getKeyId());
        self::assertSame(self::SECRET . '-a', $keyA->secret());
        self::assertSame(self::SECRET . '-b', $keyB->secret());
    }

    #[Test]
    public function validatesTokenAfterSwitchingTypAndKid(): void
    {
        $default = new JwtManager(new HmacKey(self::SECRET, 'one'));
        $custom = new JwtManager(new HmacKey(self::SECRET, 'two'), new \Renesans\Jwt\JwtOptions(typ: 'at+jwt'));

        self::assertSame('JWT', $default->validate($default->issue(['sub' => 'u', 'exp' => self::EXP]))->getHeader()['typ']);
        self::assertSame('at+jwt', $custom->validate($custom->issue(['sub' => 'u', 'exp' => self::EXP]))->getHeader()['typ']);

        $withoutTyp = new JwtManager(new HmacKey(self::SECRET, 'one'), new \Renesans\Jwt\JwtOptions(typ: null));
        $jwt = $withoutTyp->validate($withoutTyp->issue(['sub' => 'u', 'exp' => self::EXP]));
        self::assertArrayNotHasKey('typ', $jwt->getHeader());
        self::assertSame('one', $jwt->getKeyId());
    }

    #[Test]
    public function encodeIsAliasForIssue(): void
    {
        $manager = new JwtManager(new HmacKey(self::SECRET, 'k'));
        $token = $manager->encode(['sub' => 'alias', 'exp' => self::EXP], 'k', 'HS256');
        self::assertSame('alias', $manager->validate($token)->getSubject());
    }

    #[Test]
    public function rejectsAlgorithmMismatchWhenPinnedInOptions(): void
    {
        $key = new HmacKey(self::SECRET, 'hmac');
        $issuer = new JwtManager($key);
        $token = $issuer->issue(['sub' => 'alice', 'exp' => self::EXP], algorithm: 'HS512');
        $pinned = new JwtManager($key, new JwtOptions(algorithm: \Renesans\Jwt\Algorithm::HS256));

        $this->expectException(UnsupportedAlgorithmException::class);
        $this->expectExceptionMessage('expected HS256');
        $pinned->validate($token);
    }

    #[Test]
    public function rejectsMixedKeySetAlgorithmMismatchWhenPinned(): void
    {
        $keyA = new HmacKey(self::SECRET, 'a');
        $keyB = new HmacKey(self::SECRET, 'b');
        $issuer = new JwtManager(new KeySet([$keyA, $keyB]));
        $token = $issuer->issue(['sub' => 'alice', 'exp' => self::EXP], 'b', 'HS512');
        $pinned = new JwtManager(
            new KeySet([$keyA, $keyB]),
            new JwtOptions(algorithm: \Renesans\Jwt\Algorithm::HS256),
        );

        $this->expectException(UnsupportedAlgorithmException::class);
        $pinned->validate($token);
    }

    #[Test]
    public function rejectsTypMismatchAndMissingTypWhenConfigured(): void
    {
        $manager = new JwtManager(new HmacKey(self::SECRET));

        $token = $manager->issue(['sub' => 'alice', 'exp' => self::EXP]);
        $parts = explode('.', $token);
        $header = Base64Url::encode('{"alg":"HS256","typ":"at+jwt"}');
        $signingInput = $header . '.' . $parts[1];
        $signature = Base64Url::encode(hash_hmac('sha256', $signingInput, self::SECRET, true));
        $wrongTyp = $signingInput . '.' . $signature;

        try {
            $manager->validate($wrongTyp);
            self::fail('Expected InvalidTokenException for typ mismatch');
        } catch (\Renesans\Jwt\Exception\InvalidTokenException $exception) {
            self::assertStringContainsString('typ', $exception->getMessage());
        }

        $missingHeader = Base64Url::encode('{"alg":"HS256"}');
        $missingInput = $missingHeader . '.' . $parts[1];
        $missingSignature = Base64Url::encode(hash_hmac('sha256', $missingInput, self::SECRET, true));

        try {
            $manager->validate($missingInput . '.' . $missingSignature);
            self::fail('Expected InvalidTokenException for missing typ');
        } catch (\Renesans\Jwt\Exception\InvalidTokenException $exception) {
            self::assertStringContainsString('typ', $exception->getMessage());
        }

        $typInsensitive = new JwtManager(new HmacKey(self::SECRET), new JwtOptions(typ: 'JWT'));

        $lowerHeader = Base64Url::encode('{"alg":"HS256","typ":"jwt"}');
        $lowerInput = $lowerHeader . '.' . $parts[1];
        $lowerSignature = Base64Url::encode(hash_hmac('sha256', $lowerInput, self::SECRET, true));
        self::assertSame('alice', $typInsensitive->validate($lowerInput . '.' . $lowerSignature)->getSubject());

        $noTyp = new JwtManager(new HmacKey(self::SECRET), new JwtOptions(typ: null));
        self::assertSame('alice', $noTyp->validate($missingInput . '.' . $missingSignature)->getSubject());
    }

    #[Test]
    public function rejectsNoneAlgorithmEvenWhenPinned(): void
    {
        $header = Base64Url::encode('{"alg":"none","typ":"JWT"}');
        $payload = Base64Url::encode('{"sub":"alice","exp":' . self::EXP . '}');
        $token = $header . '.' . $payload . '.' . Base64Url::encode('sig');

        $pinned = new JwtManager(
            new HmacKey(self::SECRET),
            new JwtOptions(algorithm: \Renesans\Jwt\Algorithm::HS256),
        );

        $this->expectException(UnsupportedAlgorithmException::class);
        $pinned->validate($token);
    }

    #[Test]
    public function issueRejectsUnknownAlgorithm(): void
    {
        $this->expectException(UnsupportedAlgorithmException::class);
        (new JwtManager(new HmacKey(self::SECRET)))->issue(['sub' => 'a', 'exp' => self::EXP], algorithm: 'none');
    }
}
