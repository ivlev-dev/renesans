<?php

declare(strict_types=1);

namespace Renesans\Oidc\Tests\Provider;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Http\Message\ServerRequest;
use Renesans\Jwt\Algorithm;
use Renesans\Jwt\Key\HmacKey;
use Renesans\Jwt\Key\KeySet;
use Renesans\OAuth2\Server\Store\InMemoryAccessTokenStore;
use Renesans\OAuth2\Server\Store\InMemoryRefreshTokenStore;
use Renesans\OAuth2\Server\Token\TokenService;
use Renesans\OAuth2\Server\Model\ScopeSet;
use Renesans\OAuth2\Server\ServerOptions;
use Renesans\Oidc\Client\ProviderMetadata;
use Renesans\Oidc\Exception\InvalidConfigurationException;
use Renesans\Oidc\Exception\OidcException;
use Renesans\Oidc\Provider\DiscoveryHandler;
use Renesans\Oidc\Provider\IdTokenIssuer;
use Renesans\Oidc\Provider\InMemoryUserInfoProvider;
use Renesans\Oidc\Provider\JwkExporter;
use Renesans\Oidc\Provider\JwksHandler;
use Renesans\Oidc\Provider\OidcProvider;
use Renesans\Oidc\Provider\OidcProviderOptions;
use Renesans\Oidc\Provider\OidcTokenService;
use Renesans\Oidc\Tests\Support\OidcTestCase;

final class ProviderOptionsAndHandlersTest extends OidcTestCase
{
    #[Test]
    public function providerOptionsExposeDerivedEndpointsAndDefaults(): void
    {
        $key = $this->rsaKey();
        $provider = new InMemoryUserInfoProvider();
        $options = new OidcProviderOptions(
            issuer: 'https://op.example.com/',
            idTokenManager: $this->jwtManager($key),
            userInfoProvider: $provider,
            jwksKeys: $key,
            clock: $this->clock(),
        );

        self::assertSame('https://op.example.com', $options->issuer);
        self::assertSame('RS256', $options->signingAlgorithm);
        self::assertSame(3600, $options->idTokenTtl);
        self::assertSame(['openid', 'profile', 'email'], $options->allowedScopes);
        self::assertSame(OidcProviderOptions::DEFAULT_CLAIMS, $options->claimsSupported);
        self::assertSame('public', $options->subjectType);
        self::assertSame('public, max-age=3600', $options->discoveryCacheControl);
        self::assertSame('https://op.example.com/authorize', $options->authorizationEndpoint);
        self::assertSame('https://op.example.com/token', $options->tokenEndpoint);
        self::assertSame('https://op.example.com/userinfo', $options->userInfoEndpoint);
        self::assertSame('https://op.example.com/.well-known/jwks.json', $options->jwksUri);
        self::assertSame('https://op.example.com/revoke', $options->revocationEndpoint);
        self::assertSame('https://op.example.com/introspect', $options->introspectionEndpoint);
        self::assertSame('https://op.example.com/logout', $options->endSessionEndpoint);
        self::assertSame($provider, $options->userInfoProvider);
        self::assertSame(1, $options->jwksKeySet()->count());
        self::assertSame($this->now, $options->now());
        self::assertNotNull($options->clock());
    }

    #[Test]
    public function providerOptionsSupportCustomEndpointsAndFromKeyFactory(): void
    {
        $key = $this->ecKey();
        $provider = new InMemoryUserInfoProvider(['user-1' => ['name' => 'Alice']]);
        $options = OidcProviderOptions::fromKey(
            issuer: 'https://op.example.com',
            key: $key,
            userInfoProvider: $provider,
            signingAlgorithm: 'ES256',
            clock: $this->clock(),
            idTokenTtl: 300,
            allowedScopes: ['openid', 'profile'],
            claimsSupported: ['sub', 'name'],
        );

        self::assertSame('ES256', $options->signingAlgorithm);
        self::assertSame(300, $options->idTokenTtl);
        self::assertSame(['openid', 'profile'], $options->allowedScopes);
        self::assertSame(['sub', 'name'], $options->claimsSupported);
        self::assertSame(1, $options->jwksKeySet()->count());

        $custom = new OidcProviderOptions(
            issuer: 'https://op.example.com',
            idTokenManager: $this->jwtManager($key, Algorithm::ES256),
            userInfoProvider: $provider,
            jwksKeys: new KeySet([$key]),
            signingAlgorithm: 'ES256',
            subjectType: 'pairwise',
            authorizationEndpoint: 'https://auth.example.com/oauth/authorize',
            tokenEndpoint: 'https://auth.example.com/oauth/token',
            userInfoEndpoint: 'https://api.example.com/me',
            jwksUri: 'https://auth.example.com/keys',
            revocationEndpoint: 'https://auth.example.com/oauth/revoke',
            introspectionEndpoint: 'https://auth.example.com/oauth/introspect',
            endSessionEndpoint: 'https://auth.example.com/oauth/logout',
            discoveryCacheControl: 'public, max-age=120',
            clock: $this->clock(),
        );

        self::assertSame('https://auth.example.com/oauth/authorize', $custom->authorizationEndpoint);
        self::assertSame('https://auth.example.com/oauth/token', $custom->tokenEndpoint);
        self::assertSame('https://api.example.com/me', $custom->userInfoEndpoint);
        self::assertSame('https://auth.example.com/keys', $custom->jwksUri);
        self::assertSame('https://auth.example.com/oauth/revoke', $custom->revocationEndpoint);
        self::assertSame('https://auth.example.com/oauth/introspect', $custom->introspectionEndpoint);
        self::assertSame('https://auth.example.com/oauth/logout', $custom->endSessionEndpoint);
        self::assertSame('pairwise', $custom->subjectType);
        self::assertSame('public, max-age=120', $custom->discoveryCacheControl);
    }

    #[Test]
    public function providerOptionsRejectInvalidValues(): void
    {
        $key = $this->rsaKey();
        $manager = $this->jwtManager($key);
        $provider = new InMemoryUserInfoProvider();

        $cases = [
            static fn (): OidcProviderOptions => new OidcProviderOptions('', $manager, $provider, $key),
            static fn (): OidcProviderOptions => new OidcProviderOptions('bad', $manager, $provider, $key),
            static fn (): OidcProviderOptions => new OidcProviderOptions('https://op.example.com', $manager, $provider, $key, signingAlgorithm: 'HS256'),
            static fn (): OidcProviderOptions => new OidcProviderOptions('https://op.example.com', $manager, $provider, $key, signingAlgorithm: 'none'),
            static fn (): OidcProviderOptions => new OidcProviderOptions('https://op.example.com', $manager, $provider, $key, signingAlgorithm: 'UNKNOWN'),
            static fn (): OidcProviderOptions => new OidcProviderOptions('https://op.example.com', $manager, $provider, $key, idTokenTtl: 0),
            static fn (): OidcProviderOptions => new OidcProviderOptions('https://op.example.com', $manager, $provider, $key, allowedScopes: []),
            static fn (): OidcProviderOptions => new OidcProviderOptions('https://op.example.com', $manager, $provider, $key, allowedScopes: ['profile']),
            static fn (): OidcProviderOptions => new OidcProviderOptions('https://op.example.com', $manager, $provider, $key, allowedScopes: ['openid', 'bad scope']),
            static fn (): OidcProviderOptions => new OidcProviderOptions('https://op.example.com', $manager, $provider, $key, claimsSupported: []),
            static fn (): OidcProviderOptions => new OidcProviderOptions('https://op.example.com', $manager, $provider, $key, claimsSupported: [' ']),
            static fn (): OidcProviderOptions => new OidcProviderOptions('https://op.example.com', $manager, $provider, $key, subjectType: ''),
            static fn (): OidcProviderOptions => new OidcProviderOptions('https://op.example.com', $manager, $provider, $key, discoveryCacheControl: ''),
            static fn (): OidcProviderOptions => new OidcProviderOptions('https://op.example.com', $manager, $provider, $key, authorizationEndpoint: 'not-a-url'),
            static fn (): OidcProviderOptions => OidcProviderOptions::fromKey('https://op.example.com', $key, $provider, signingAlgorithm: 'HS256'),
        ];

        foreach ($cases as $factory) {
            try {
                $factory();
                self::fail('Expected InvalidConfigurationException');
            } catch (InvalidConfigurationException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function inMemoryUserInfoProviderReturnsClaimsWithGuaranteedSubject(): void
    {
        $provider = new InMemoryUserInfoProvider([
            'user-1' => ['sub' => 'spoofed', 'name' => 'Alice', 'email' => 'alice@example.com'],
        ]);
        $provider->addUser('user-2', ['name' => 'Bob']);

        $claims = $provider->getClaims('user-1', ['openid', 'profile']);
        self::assertSame('user-1', $claims['sub']);
        self::assertSame('Alice', $claims['name']);
        self::assertArrayNotHasKey('email', $claims);

        $withEmail = $provider->getClaims('user-1', ['openid', 'profile', 'email']);
        self::assertSame('alice@example.com', $withEmail['email']);

        self::assertSame(['sub' => 'user-2'], $provider->getClaims('user-2', ['openid']));
        self::assertSame(['name' => 'Bob', 'sub' => 'user-2'], $provider->getClaims('user-2', ['openid', 'profile']));
        self::assertSame(['sub' => 'unknown'], $provider->getClaims('unknown', ['openid']));

        $full = $provider->getClaims('user-1', ['openid', 'profile', 'email', 'phone', 'address']);
        self::assertSame('user-1', $full['sub']);
        self::assertSame('Alice', $full['name']);
        self::assertSame('alice@example.com', $full['email']);

        $this->expectException(\InvalidArgumentException::class);
        $provider->addUser('', []);
    }

    #[Test]
    public function inMemoryUserInfoProviderFiltersStandardClaimsByScopes(): void
    {
        $provider = new InMemoryUserInfoProvider([
            'user-1' => [
                'sub' => 'spoofed',
                'name' => 'Alice',
                'family_name' => 'Smith',
                'email' => 'alice@example.com',
                'email_verified' => true,
                'phone_number' => '+10000000000',
                'phone_number_verified' => true,
                'address' => ['formatted' => '1 Main St'],
                'custom_role' => 'admin',
            ],
        ]);

        self::assertSame(['sub' => 'user-1'], $provider->getClaims('user-1', ['openid']));
        self::assertSame(
            ['sub' => 'user-1'],
            $provider->getClaims('user-1', []),
        );

        $profile = $provider->getClaims('user-1', ['openid', 'profile']);
        self::assertSame('user-1', $profile['sub']);
        self::assertSame('Alice', $profile['name']);
        self::assertSame('Smith', $profile['family_name']);
        self::assertArrayNotHasKey('email', $profile);
        self::assertArrayNotHasKey('email_verified', $profile);
        self::assertArrayNotHasKey('phone_number', $profile);
        self::assertArrayNotHasKey('address', $profile);
        self::assertArrayNotHasKey('custom_role', $profile);

        $email = $provider->getClaims('user-1', ['openid', 'email']);
        self::assertSame(['sub' => 'user-1', 'email' => 'alice@example.com', 'email_verified' => true], $email);
        self::assertArrayNotHasKey('name', $email);

        $phone = $provider->getClaims('user-1', ['openid', 'phone']);
        self::assertSame(
            ['sub' => 'user-1', 'phone_number' => '+10000000000', 'phone_number_verified' => true],
            $phone,
        );
        self::assertArrayNotHasKey('email', $phone);

        $address = $provider->getClaims('user-1', ['openid', 'address']);
        self::assertSame(
            ['sub' => 'user-1', 'address' => ['formatted' => '1 Main St']],
            $address,
        );

        $withCustomScope = new InMemoryUserInfoProvider(
            ['user-1' => ['name' => 'Alice', 'custom_role' => 'admin']],
            ['roles' => ['custom_role']],
        );
        self::assertSame(['custom_role' => 'admin', 'sub' => 'user-1'], $withCustomScope->getClaims('user-1', ['openid', 'roles']));
        self::assertSame(['sub' => 'user-1'], $withCustomScope->getClaims('user-1', ['openid']));
    }

    #[Test]
    public function discoveryHandlerReturnsOidcMetadataAndHeaders(): void
    {
        $options = $this->providerOptions(overrides: ['discoveryCacheControl' => 'public, max-age=120']);
        $handler = new DiscoveryHandler($options);
        $response = $handler->handle(new ServerRequest('GET', 'https://op.example.com/.well-known/openid-configuration'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json; charset=utf-8', $response->getHeaderLine('Content-Type'));
        self::assertSame('public, max-age=120', $response->getHeaderLine('Cache-Control'));

        $json = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($json);
        self::assertSame('https://op.example.com', $json['issuer']);
        self::assertSame('https://op.example.com/authorize', $json['authorization_endpoint']);
        self::assertSame('https://op.example.com/token', $json['token_endpoint']);
        self::assertSame('https://op.example.com/userinfo', $json['userinfo_endpoint']);
        self::assertSame('https://op.example.com/.well-known/jwks.json', $json['jwks_uri']);
        self::assertSame('https://op.example.com/revoke', $json['revocation_endpoint']);
        self::assertSame('https://op.example.com/introspect', $json['introspection_endpoint']);
        self::assertSame('https://op.example.com/logout', $json['end_session_endpoint']);
        self::assertSame(['code'], $json['response_types_supported']);
        self::assertContains('authorization_code', $json['grant_types_supported']);
        self::assertContains('refresh_token', $json['grant_types_supported']);
        self::assertSame(['public'], $json['subject_types_supported']);
        self::assertSame(['RS256'], $json['id_token_signing_alg_values_supported']);
        self::assertSame(['openid', 'profile', 'email'], $json['scopes_supported']);
        self::assertSame(['client_secret_basic', 'client_secret_post', 'none'], $json['token_endpoint_auth_methods_supported']);
        self::assertSame(['S256'], $json['code_challenge_methods_supported']);
        self::assertFalse($json['request_parameter_supported']);
        self::assertFalse($json['request_uri_parameter_supported']);
        self::assertArrayNotHasKey('authorization_signing_alg_values_supported', $json);
        self::assertContains('sub', $json['claims_supported']);
        self::assertSame($json, $handler->metadata());
        self::assertSame($json, (new OidcProvider($options))->metadata());

        $metadata = ProviderMetadata::fromArray($json, 'https://op.example.com');
        self::assertSame('https://op.example.com', $metadata->issuer);
        self::assertTrue($metadata->supportsCodeFlow());
    }

    #[Test]
    public function discoveryMetadataReflectsConfiguredPlainPkceJarmAndRequestOptions(): void
    {
        $key = $this->rsaKey();
        $options = $this->providerOptions($key, overrides: [
            'allowPlainPkce' => true,
            'authorizationResponseJwtManager' => $this->jwtManager($key),
            'requestParameterSupported' => true,
            'requestUriParameterSupported' => true,
        ]);
        $metadata = (new DiscoveryHandler($options))->metadata();

        self::assertSame(['S256', 'plain'], $metadata['code_challenge_methods_supported']);
        self::assertContains('jwt', $metadata['response_modes_supported']);
        self::assertSame(['RS256'], $metadata['authorization_signing_alg_values_supported']);
        self::assertTrue($metadata['request_parameter_supported']);
        self::assertTrue($metadata['request_uri_parameter_supported']);
    }

    #[Test]
    public function discoveryHandlerRejectsNonGetRequests(): void
    {
        $handler = (new OidcProvider($this->providerOptions()))->discoveryHandler();
        $response = $handler->handle(new ServerRequest('POST', 'https://op.example.com/.well-known/openid-configuration'));

        self::assertSame(405, $response->getStatusCode());
        self::assertSame('GET', $response->getHeaderLine('Allow'));
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        $body = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('method_not_allowed', $body['error']);
    }

    #[Test]
    public function jwksHandlerExportsPublicKeysForAllSupportedKeyTypes(): void
    {
        foreach ([
            [$this->rsaKey('rsa-1'), 'RSA', 'RS256', 'rsa-1'],
            [$this->ecKey('ec-1'), 'EC', 'ES256', 'ec-1'],
            [$this->edKey('ed-1'), 'OKP', 'EdDSA', 'ed-1'],
        ] as [$key, $expectedKty, $expectedAlg, $expectedKid]) {
            $handler = (new OidcProvider($this->providerOptions($key)))->jwksHandler();
            $response = $handler->handle(new ServerRequest('GET', 'https://op.example.com/.well-known/jwks.json'));

            self::assertSame(200, $response->getStatusCode());
            self::assertSame('application/json; charset=utf-8', $response->getHeaderLine('Content-Type'));
            self::assertSame('public, max-age=3600', $response->getHeaderLine('Cache-Control'));
            self::assertNotSame('', $response->getHeaderLine('ETag'));

            $body = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($body);
            self::assertArrayHasKey('keys', $body);
            self::assertCount(1, $body['keys']);
            $jwk = $body['keys'][0];
            self::assertSame($expectedKty, $jwk['kty']);
            self::assertSame($expectedAlg, $jwk['alg']);
            self::assertSame('sig', $jwk['use']);
            self::assertSame($expectedKid, $jwk['kid']);

            foreach (['d', 'p', 'q', 'dp', 'dq', 'qi', 'k'] as $privateMember) {
                self::assertArrayNotHasKey($privateMember, $jwk);
            }

            if ($expectedKty === 'RSA') {
                self::assertArrayHasKey('n', $jwk);
                self::assertArrayHasKey('e', $jwk);
            } elseif ($expectedKty === 'EC') {
                self::assertSame('P-256', $jwk['crv']);
                self::assertArrayHasKey('x', $jwk);
                self::assertArrayHasKey('y', $jwk);
            } else {
                self::assertSame('Ed25519', $jwk['crv']);
                self::assertArrayHasKey('x', $jwk);
            }

            $set = \Renesans\Jwt\Key\JwkSet::fromArray($body)->toKeySet();
            self::assertSame(1, $set->count());
            self::assertSame($key->kid(), $set->keys()[0]->kid());
        }
    }

    #[Test]
    public function jwksHandlerSupportsEtagAndHeadAndRejectsOtherMethods(): void
    {
        $handler = (new OidcProvider($this->providerOptions()))->jwksHandler();
        $request = new ServerRequest('GET', 'https://op.example.com/.well-known/jwks.json');
        $response = $handler->handle($request);
        $etag = $response->getHeaderLine('ETag');

        $notModifiedRequest = $request->withHeader('If-None-Match', $etag);
        $notModified = $handler->handle($notModifiedRequest);
        self::assertSame(304, $notModified->getStatusCode());
        self::assertSame($etag, $notModified->getHeaderLine('ETag'));
        self::assertSame('', (string) $notModified->getBody());

        $head = $handler->handle(new ServerRequest('HEAD', 'https://op.example.com/.well-known/jwks.json'));
        self::assertSame(200, $head->getStatusCode());
        self::assertSame('', (string) $head->getBody());

        $post = $handler->handle(new ServerRequest('POST', 'https://op.example.com/.well-known/jwks.json'));
        self::assertSame(405, $post->getStatusCode());
        self::assertSame('GET, HEAD', $post->getHeaderLine('Allow'));
    }

    #[Test]
    public function jwkExporterComputesKidWhenMissingAndRejectsSymmetricKeys(): void
    {
        $key = $this->rsaKeyWithKid(null);
        $jwk = JwkExporter::export($key);
        self::assertIsString($jwk['kid']);
        self::assertNotSame('', $jwk['kid']);
        self::assertSame('RS256', $jwk['alg']);
        self::assertSame($jwk['kid'], JwkExporter::export($key)['kid']);

        $this->expectException(OidcException::class);
        JwkExporter::export(new HmacKey('0123456789abcdef0123456789abcdef', 'hmac-1', Algorithm::HS256));
    }

    #[Test]
    public function idTokenIssuerCreatesSignedTokensWithStandardClaims(): void
    {
        $key = $this->rsaKey();
        $options = $this->providerOptions($key, overrides: ['idTokenTtl' => 120]);
        $issuer = new IdTokenIssuer($options);
        $token = $issuer->issue(
            subject: 'user-5',
            clientId: 'client-9',
            scopes: ['openid', 'profile'],
            nonce: 'nonce-abc',
            accessToken: 'access-xyz',
            authTime: $this->now - 45,
            extraClaims: ['iss' => 'https://evil.example.com', 'sub' => 'evil', 'aud' => 'evil', 'name' => 'Alice', 'c_hash' => 'c-hash-value'],
        );

        $jwt = $this->jwtManager($key)->validate($token);
        $header = $jwt->getHeader();
        $claims = $jwt->getClaims();

        self::assertSame('RS256', $header['alg']);
        self::assertSame('JWT', $header['typ']);
        self::assertSame('rsa-1', $header['kid']);
        self::assertSame('https://op.example.com', $claims['iss']);
        self::assertSame('user-5', $claims['sub']);
        self::assertSame('client-9', $claims['aud']);
        self::assertSame($this->now, $claims['iat']);
        self::assertSame($this->now + 120, $claims['exp']);
        self::assertSame($this->now - 45, $claims['auth_time']);
        self::assertSame('nonce-abc', $claims['nonce']);
        self::assertSame($this->leftHalfHash(Algorithm::RS256, 'access-xyz'), $claims['at_hash']);
        self::assertSame('Alice', $claims['name']);
        self::assertSame('c-hash-value', $claims['c_hash']);
    }

    #[Test]
    public function idTokenIssuerSupportsEcEdDsaAndOmitsOptionalClaims(): void
    {
        foreach ([
            [$this->ecKey('ec-1'), 'ES256'],
            [$this->edKey('ed-1'), 'EdDSA'],
        ] as [$key, $expectedAlg]) {
            $options = $this->providerOptions($key);
            $issuer = new OidcTokenService($options);
            $token = $issuer->issue('user-1', 'client-1', ['openid']);
            $jwt = $this->jwtManager($key)->validate($token);
            $claims = $jwt->getClaims();

            self::assertSame($expectedAlg, $jwt->getHeader()['alg']);
            self::assertSame($key->kid(), $jwt->getHeader()['kid']);
            self::assertSame($this->now, $claims['auth_time']);
            self::assertArrayNotHasKey('nonce', $claims);
            self::assertArrayNotHasKey('at_hash', $claims);
            self::assertSame($this->now + 3600, $claims['exp']);
        }
    }

    #[Test]
    public function idTokenIssuerRejectsEmptySubjectOrClient(): void
    {
        $issuer = new IdTokenIssuer($this->providerOptions());

        foreach ([['', 'client'], ['user', '']] as [$subject, $clientId]) {
            try {
                $issuer->issue($subject, $clientId, ['openid']);
                self::fail('Expected invalid ID token');
            } catch (\Renesans\Oidc\Exception\InvalidIdTokenException) {
                self::addToAssertionCount(1);
            }
        }

        self::assertSame(1, 1);
    }

    #[Test]
    public function tokenServiceAliasAndFacadeExposeCollaborators(): void
    {
        $options = $this->providerOptions();
        $provider = new OidcProvider($options);

        self::assertSame($options, $provider->options());
        self::assertSame('https://op.example.com', $provider->oauth2Options()->issuer);
        self::assertSame($options->deviceVerificationEndpoint, $provider->oauth2Options()->deviceVerificationUri);
        self::assertSame($options->allowPlainPkce, $provider->oauth2Options()->allowPlainPkce);
        self::assertInstanceOf(IdTokenIssuer::class, $provider->idTokenIssuer());
        self::assertInstanceOf(\Renesans\Oidc\Provider\OidcIdTokenProvider::class, $provider->idTokenProvider());
        self::assertInstanceOf(DiscoveryHandler::class, $provider->discoveryHandler());
        self::assertInstanceOf(JwksHandler::class, $provider->jwksHandler());

        $accessStore = new InMemoryAccessTokenStore($this->clock());
        $userInfo = $provider->userInfoHandler($accessStore);
        self::assertInstanceOf(\Renesans\Oidc\Provider\UserInfoHandler::class, $userInfo);

        $base = new ServerOptions(issuer: 'https://op.example.com', clock: $this->clock());
        $withIdToken = $provider->oauth2OptionsWithIdToken($base);
        self::assertNotNull($withIdToken->idTokenProvider);
        self::assertInstanceOf(\Renesans\Oidc\Provider\OidcIdTokenProvider::class, $withIdToken->idTokenProvider);
        self::assertSame('https://op.example.com', $base->issuer);
        self::assertNull($base->idTokenProvider);
        self::assertNotNull($provider->serverOptions()->idTokenProvider);

        $tokens = new TokenService($accessStore, new InMemoryRefreshTokenStore($this->clock()), $provider->serverOptions());
        $issued = $tokens->issueAccessToken('client-1', 'user-1', ScopeSet::fromArray(['openid']));
        self::assertSame(1, $accessStore->count());
    }

    #[Test]
    public function jwkExporterCacheReturnsIndependentArrays(): void
    {
        $key = $this->rsaKeyWithKid(null);
        $original = JwkExporter::export($key);
        $mutated = $original;
        $mutated['kid'] = 'tampered';
        $mutated['n'] = 'tampered';

        $again = JwkExporter::export($key);

        self::assertNotSame($original['kid'], 'tampered');
        self::assertSame($original['kid'], $again['kid']);
        self::assertSame($original['n'], $again['n']);
    }

    #[Test]
    public function jwksHandlerRefreshesBodyWhenKeySetChanges(): void
    {
        $key = $this->rsaKey('rsa-1');
        $keySet = new KeySet([$key]);
        $options = $this->providerOptions($key, overrides: ['jwksKeys' => $keySet]);
        $handler = new JwksHandler($options);

        $first = $handler->handle(new ServerRequest('GET', 'https://op.example.com/.well-known/jwks.json'));
        $firstBody = json_decode((string) $first->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertCount(1, $firstBody['keys']);

        $keySet->add($this->newRsaKey('rsa-2'));
        $second = $handler->handle(new ServerRequest('GET', 'https://op.example.com/.well-known/jwks.json'));
        $secondBody = json_decode((string) $second->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertCount(2, $secondBody['keys']);
        self::assertNotSame($first->getHeaderLine('ETag'), $second->getHeaderLine('ETag'));
    }
}
