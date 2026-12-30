<?php

declare(strict_types=1);

namespace Renesans\Jwt\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Jwt\Algorithm;
use Renesans\Jwt\Exception\InvalidTokenException;
use Renesans\Jwt\Exception\KeyNotFoundException;
use Renesans\Jwt\Exception\UnsupportedAlgorithmException;
use Renesans\Jwt\JwtManager;
use Renesans\Jwt\Key\JwkSet;
use Renesans\Jwt\Key\KeyInterface;
use Renesans\Jwt\Key\KeyResolverInterface;
use Renesans\Jwt\Key\KeySet;
use Renesans\Jwt\Key\RsaKey;
use Renesans\Jwt\Tests\Support\KeyFixtures;

final class KeySetAndJwkTest extends TestCase
{
    private const SECRET = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

    private const EXP = 4_000_000_000;

    #[Test]
    public function resolvesKeysByKid(): void
    {
        $keyA = new \Renesans\Jwt\Key\HmacKey(self::SECRET . '-a', 'a');
        $keyB = new \Renesans\Jwt\Key\HmacKey(self::SECRET . '-b', 'b');
        $set = new KeySet([$keyA, $keyB]);

        self::assertSame($keyA, $set->resolve('a', 'HS256'));
        self::assertSame($keyB, $set->resolve('b', 'HS512'));
        self::assertSame(2, $set->count());
        self::assertSame([$keyA, $keyB], $set->keys());
    }

    #[Test]
    public function resolvesSingleCompatibleKeyWithoutKid(): void
    {
        $key = new \Renesans\Jwt\Key\HmacKey(self::SECRET, 'a');
        $set = new KeySet([$key]);
        self::assertSame($key, $set->resolve(null, 'HS256'));
        self::assertSame($key, $set->resolve('', 'HS256'));
    }

    #[Test]
    public function rejectsAmbiguousSelectionWithoutKid(): void
    {
        $set = new KeySet([
            new \Renesans\Jwt\Key\HmacKey(self::SECRET . '-a', 'a'),
            new \Renesans\Jwt\Key\HmacKey(self::SECRET . '-b', 'b'),
        ]);

        $this->expectException(KeyNotFoundException::class);
        $set->resolve(null, 'HS256');
    }

    #[Test]
    public function rejectsMissingKidAndIncompatibleKey(): void
    {
        $set = new KeySet([
            new \Renesans\Jwt\Key\HmacKey(self::SECRET . '-a', 'a'),
            new RsaKey(KeyFixtures::rsaPublicPem(), 'rsa'),
        ]);

        try {
            $set->resolve('missing', 'HS256');
            self::fail('Expected missing kid');
        } catch (KeyNotFoundException) {
            self::addToAssertionCount(1);
        }

        try {
            $set->resolve('rsa', 'HS256');
            self::fail('Expected incompatible key');
        } catch (KeyNotFoundException) {
            self::addToAssertionCount(1);
        }

        try {
            $set->resolve('a', 'RS256');
            self::fail('Expected incompatible key');
        } catch (KeyNotFoundException) {
            self::addToAssertionCount(1);
        }
    }

    #[Test]
    public function addingKeyInvalidatesCachedResolution(): void
    {
        $first = new \Renesans\Jwt\Key\HmacKey(self::SECRET . '-a', 'dup');
        $set = new KeySet([$first]);

        self::assertSame($first, $set->resolve('dup', 'HS256'));
        $set->add(new \Renesans\Jwt\Key\HmacKey(self::SECRET . '-b', 'dup'));

        $this->expectException(KeyNotFoundException::class);
        $set->resolve('dup', 'HS256');
    }

    #[Test]
    public function rejectsUnknownAlgorithmString(): void
    {
        $set = new KeySet([new \Renesans\Jwt\Key\HmacKey(self::SECRET, 'a')]);
        $this->expectException(UnsupportedAlgorithmException::class);
        $set->resolve('a', 'none');
    }

    #[Test]
    public function issuesWithSelectedKeyFromKeySet(): void
    {
        $keyA = new \Renesans\Jwt\Key\HmacKey(self::SECRET . '-a', 'a');
        $keyB = new \Renesans\Jwt\Key\HmacKey(self::SECRET . '-b', 'b');
        $manager = new JwtManager(new KeySet([$keyA, $keyB]));

        $token = $manager->issue(['sub' => 'u', 'exp' => self::EXP], 'b');
        $jwt = $manager->validate($token);

        self::assertSame('b', $jwt->getKeyId());
        self::assertSame('u', $jwt->getSubject());
    }

    #[Test]
    public function acceptsCustomResolver(): void
    {
        $key = new \Renesans\Jwt\Key\HmacKey(self::SECRET, 'custom');
        $resolver = new class ($key) implements KeyResolverInterface {
            public function __construct(private readonly KeyInterface $key)
            {
            }

            public function resolve(?string $kid, string $alg): KeyInterface
            {
                return $this->key;
            }
        };

        $manager = new JwtManager($resolver);
        self::assertSame('u', $manager->validate($manager->issue(['sub' => 'u', 'exp' => self::EXP]))->getSubject());
    }

    #[Test]
    public function importsRsaJwksPublicAndPrivate(): void
    {
        $publicSet = JwkSet::fromArray(['keys' => [KeyFixtures::rsaJwkPublic('rsa-1')]]);
        $privateSet = JwkSet::fromJson((string) json_encode(['keys' => [KeyFixtures::rsaJwkPrivate('rsa-1')]]));

        $originalIssuer = new JwtManager(new RsaKey(KeyFixtures::rsaPrivatePem(), 'rsa-1'));
        $importedValidator = new JwtManager($publicSet->toKeySet());
        $token = $originalIssuer->issue(['sub' => 'from-original', 'exp' => self::EXP], algorithm: 'RS256');
        self::assertSame('from-original', $importedValidator->validate($token)->getSubject());

        $importedIssuer = new JwtManager($privateSet->toKeySet());
        $token2 = $importedIssuer->issue(['sub' => 'from-imported', 'exp' => self::EXP], algorithm: 'RS512');
        $originalValidator = new JwtManager(new RsaKey(KeyFixtures::rsaPublicPem(), 'rsa-1'));
        self::assertSame('from-imported', $originalValidator->validate($token2)->getSubject());
    }

    #[Test]
    public function importsEcJwksForAllCurvesPublicAndPrivate(): void
    {
        foreach (['prime256v1' => 'ES256', 'secp384r1' => 'ES384', 'secp521r1' => 'ES512'] as $curve => $algorithm) {
            $publicJwk = KeyFixtures::ecJwk($curve, false, 'ec-1');
            $privateJwk = KeyFixtures::ecJwk($curve, true, 'ec-1');

            $publicSet = new KeySet([JwkSet::fromArray(['keys' => [$publicJwk]])->keys()[0]]);
            $privateSet = JwkSet::fromJwks(['keys' => [$privateJwk]])->toKeySet();

            $originalIssuer = new JwtManager(new \Renesans\Jwt\Key\EcKey(KeyFixtures::ecPrivatePem($curve), 'ec-1'));
            $importedValidator = new JwtManager($publicSet);
            $token = $originalIssuer->issue(['sub' => $curve, 'exp' => self::EXP], algorithm: $algorithm);
            self::assertSame($curve, $importedValidator->validate($token)->getSubject());

            $importedIssuer = new JwtManager($privateSet);
            $token2 = $importedIssuer->issue(['sub' => $curve . '-private', 'exp' => self::EXP], algorithm: $algorithm);
            $originalValidator = new JwtManager(new \Renesans\Jwt\Key\EcKey(KeyFixtures::ecPublicPem($curve), 'ec-1'));
            self::assertSame($curve . '-private', $originalValidator->validate($token2)->getSubject());
        }
    }

    #[Test]
    public function importsEd25519JwksPublicAndPrivate(): void
    {
        $publicSet = KeySet::fromJwks((string) json_encode(['keys' => [KeyFixtures::edJwk(false, 'ed-1')]]));
        $privateSet = KeySet::fromJwks(['keys' => [KeyFixtures::edJwk(true, 'ed-1')]]);

        $originalIssuer = new JwtManager(new \Renesans\Jwt\Key\EdDsaKey(KeyFixtures::edSecretKey(), 'ed-1'));
        $importedValidator = new JwtManager($publicSet);
        $token = $originalIssuer->issue(['sub' => 'ed-original', 'exp' => self::EXP], algorithm: 'EdDSA');
        self::assertSame('ed-original', $importedValidator->validate($token)->getSubject());

        $importedIssuer = new JwtManager($privateSet);
        $token2 = $importedIssuer->issue(['sub' => 'ed-imported', 'exp' => self::EXP], algorithm: 'EdDSA');
        $originalValidator = new JwtManager(new \Renesans\Jwt\Key\EdDsaKey(KeyFixtures::edPublicKey(), 'ed-1'));
        self::assertSame('ed-imported', $originalValidator->validate($token2)->getSubject());
    }

    #[Test]
    public function validatesJwkMetadataAndPinsAlgorithm(): void
    {
        $jwk = KeyFixtures::rsaJwkPublic('rsa-1');
        $jwk['use'] = 'sig';
        $set = KeySet::fromJwks(['keys' => [$jwk]]);
        $key = $set->resolve('rsa-1', 'RS256');
        self::assertSame('rsa-1', $key->kid());

        $pinned = KeyFixtures::rsaJwkPublic('rsa-2');
        $pinned['alg'] = 'RS256';
        $pinnedSet = KeySet::fromJwks(['keys' => [$pinned]]);
        $pinnedKey = $pinnedSet->resolve('rsa-2', 'RS256');
        self::assertSame(Algorithm::RS256, $pinnedKey->algorithm());

        try {
            $pinnedSet->resolve('rsa-2', 'RS384');
            self::fail('Expected pinned algorithm mismatch');
        } catch (KeyNotFoundException) {
            self::addToAssertionCount(1);
        }
    }

    #[Test]
    public function rejectsInvalidJwks(): void
    {
        $invalidCases = [
            static function (): void {
                JwkSet::fromJson('{not json');
            },
            static function (): void {
                JwkSet::fromArray(['keys' => 'nope']);
            },
            static function (): void {
                JwkSet::fromArray(['keys' => [['kid' => 'x']]]);
            },
            static function (): void {
                $jwk = KeyFixtures::rsaJwkPublic();
                $jwk['kid'] = 123;
                JwkSet::fromArray(['keys' => [$jwk]]);
            },
            static function (): void {
                $jwk = KeyFixtures::rsaJwkPublic();
                $jwk['n'] = '!!!';
                JwkSet::fromArray(['keys' => [$jwk]]);
            },
            static function (): void {
                $jwk = KeyFixtures::rsaJwkPrivate();
                unset($jwk['p'], $jwk['q'], $jwk['dp'], $jwk['dq'], $jwk['qi']);
                JwkSet::fromArray(['keys' => [$jwk]]);
            },
            static function (): void {
                $jwk = KeyFixtures::ecJwk('prime256v1', false);
                $jwk['x'] = \Renesans\Jwt\Base64Url::encode(str_repeat("\x01", 33));
                JwkSet::fromArray(['keys' => [$jwk]]);
            },
            static function (): void {
                $jwk = KeyFixtures::edJwk(true);
                $jwk['d'] = \Renesans\Jwt\Base64Url::encode(str_repeat("\x01", 64));
                JwkSet::fromArray(['keys' => [$jwk]]);
            },
            static function (): void {
                $jwk = KeyFixtures::edJwk(true);
                $jwk['x'] = \Renesans\Jwt\Base64Url::encode(str_repeat("\x02", 32));
                JwkSet::fromArray(['keys' => [$jwk]]);
            },
        ];

        foreach ($invalidCases as $index => $case) {
            try {
                $case();
                self::fail('Expected invalid JWKS rejection for case ' . $index);
            } catch (InvalidTokenException|UnsupportedAlgorithmException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function skipsEncryptionKeysAndRejectsWeakOrNonEd25519Keys(): void
    {
        $signing = KeyFixtures::rsaJwkPublic('sig-1');
        $encryption = KeyFixtures::rsaJwkPublic('enc-1');
        $encryption['use'] = 'enc';
        $unknownAlg = KeyFixtures::rsaJwkPublic('unknown-alg');
        $unknownAlg['alg'] = 'RSA-OAEP';
        $incompatible = KeyFixtures::rsaJwkPublic('incompatible');
        $incompatible['alg'] = 'HS256';
        $oct = ['kty' => 'oct', 'kid' => 'oct', 'k' => 'abc'];
        $set = JwkSet::fromArray(['keys' => [$encryption, $unknownAlg, $incompatible, $oct, $signing]]);

        self::assertCount(1, $set->keys());
        self::assertSame('sig-1', $set->keys()[0]->kid());

        $onlyEncryption = JwkSet::fromArray(['keys' => [$encryption, $unknownAlg, $oct]]);
        self::assertSame([], $onlyEncryption->keys());

        $weak = openssl_pkey_new(['private_key_bits' => 512, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($weak);
        $details = openssl_pkey_get_details($weak);
        self::assertIsArray($details);
        $rsa = $details['rsa'] ?? null;
        self::assertIsArray($rsa);
        $weakJwk = [
            'kty' => 'RSA',
            'kid' => 'weak',
            'n' => \Renesans\Jwt\Base64Url::encode((string) $rsa['n']),
            'e' => \Renesans\Jwt\Base64Url::encode((string) $rsa['e']),
        ];

        try {
            JwkSet::fromArray(['keys' => [$weakJwk]]);
            self::fail('Expected weak RSA key rejection');
        } catch (InvalidTokenException) {
            self::addToAssertionCount(1);
        }

        $spki = \Renesans\Jwt\Key\Asn1::sequence(
            \Renesans\Jwt\Key\Asn1::sequence(
                \Renesans\Jwt\Key\Asn1::oid('1.3.101.113')
            ) . \Renesans\Jwt\Key\Asn1::bitString(str_repeat("\x01", 32))
        );
        $wrongPem = \Renesans\Jwt\Key\Asn1::pem('PUBLIC KEY', $spki);

        try {
            new \Renesans\Jwt\Key\EdDsaKey($wrongPem);
            self::fail('Expected non-Ed25519 SPKI rejection');
        } catch (\Renesans\Jwt\Exception\JwtException) {
            self::addToAssertionCount(1);
        }
    }

    #[Test]
    public function keySetFromJwksAcceptsArrayAndString(): void
    {
        $json = (string) json_encode(['keys' => [KeyFixtures::edJwk(false, 'ed-1')]]);
        $fromString = KeySet::fromJwks($json);
        $fromArray = KeySet::fromJwks(['keys' => [KeyFixtures::edJwk(false, 'ed-1')]]);

        self::assertSame(1, $fromString->count());
        self::assertSame(1, $fromArray->count());
        self::assertSame('ed-1', $fromString->resolve('ed-1', 'EdDSA')->kid());
    }

    #[Test]
    public function edDsaKeyAcceptsSeedAndKeyPairForms(): void
    {
        $secret = KeyFixtures::edSecretKey();
        $seed = substr($secret, 0, 32);

        $fromKeyPair = \Renesans\Jwt\Key\EdDsaKey::fromKeyPair($secret);
        $fromSeedPair = \Renesans\Jwt\Key\EdDsaKey::fromKeyPair($seed);
        $fromSeed = \Renesans\Jwt\Key\EdDsaKey::fromSeed($seed);
        $fromPublic = \Renesans\Jwt\Key\EdDsaKey::fromPublic(KeyFixtures::edPublicKey());

        self::assertSame(KeyFixtures::edPublicKey(), $fromKeyPair->publicKey());
        self::assertSame(KeyFixtures::edPublicKey(), $fromSeedPair->publicKey());
        self::assertSame(KeyFixtures::edPublicKey(), $fromSeed->publicKey());
        self::assertNull($fromPublic->secretKey());
        self::assertSame(KeyFixtures::edPublicKey(), $fromPublic->publicKey());
    }
}
