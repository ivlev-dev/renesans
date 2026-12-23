<?php

declare(strict_types=1);

use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Http\Message\Request;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\Jwt\Algorithm;
use Renesans\Jwt\JwtManager;
use Renesans\Jwt\JwtOptions;
use Renesans\Jwt\Key\EcKey;
use Renesans\Jwt\Key\EdDsaKey;
use Renesans\Jwt\Key\KeySet;
use Renesans\Jwt\Key\RsaKey;
use Renesans\OAuth2\Client\DpopProofBuilder;
use Renesans\OAuth2\Client\Exception\DeviceAuthorizationPendingException;
use Renesans\OAuth2\Client\OAuth2Client;
use Renesans\OAuth2\Client\OAuth2ClientOptions;
use Renesans\OAuth2\Server\Authorization\AuthorizationEndpoint;
use Renesans\OAuth2\Server\Authorization\AuthorizationRequest;
use Renesans\OAuth2\Server\Authorization\AuthorizationRequestResult;
use Renesans\OAuth2\Server\Authorization\JarmResponder;
use Renesans\OAuth2\Server\Authorization\RequestObjectValidator;
use Renesans\OAuth2\Server\Device\DeviceAuthorizationService;
use Renesans\OAuth2\Server\Dpop\DpopKeyThumbprint;
use Renesans\OAuth2\Server\Dpop\DpopProofVerifier;
use Renesans\OAuth2\Server\Dpop\DpopReplayStoreInterface;
use Renesans\OAuth2\Server\Dpop\InMemoryDpopReplayStore;
use Renesans\OAuth2\Server\Dpop\RedisDpopReplayStore;
use Renesans\OAuth2\Server\Endpoint\PushedAuthorizationEndpoint;
use Renesans\OAuth2\Server\Middleware\DpopTokenMiddleware;
use Renesans\OAuth2\Server\Model\Client;
use Renesans\OAuth2\Server\Model\DeviceAuthorization;
use Renesans\OAuth2\Server\Model\PushedAuthorizationRequest;
use Renesans\OAuth2\Server\Model\ScopeSet;
use Renesans\OAuth2\Server\OAuth2Server;
use Renesans\OAuth2\Server\Security\TokenGenerator;
use Renesans\OAuth2\Server\ServerOptions;
use Renesans\OAuth2\Server\Store\InMemoryAccessTokenStore;
use Renesans\OAuth2\Server\Store\InMemoryAuthorizationCodeStore;
use Renesans\OAuth2\Server\Store\InMemoryClientStore;
use Renesans\OAuth2\Server\Store\InMemoryDeviceCodeStore;
use Renesans\OAuth2\Server\Store\InMemoryPushedAuthorizationRequestStore;
use Renesans\OAuth2\Server\Store\InMemoryRefreshTokenStore;
use Renesans\OAuth2\Server\Store\Redis\RedisDeviceCodeStore;
use Renesans\OAuth2\Server\Store\Redis\RedisPushedAuthorizationRequestStore;
use Renesans\OAuth2\Server\Token\TokenService;
use Renesans\Oidc\Client\DiscoveryClient;
use Renesans\Oidc\Client\IdTokenValidator;
use Renesans\Oidc\Client\InMemoryDiscoveryCache;
use Renesans\Oidc\Client\JwksFetcher;
use Renesans\Oidc\Client\OidcClient;
use Renesans\Oidc\Client\OidcOptions;
use Renesans\Oidc\Client\ProviderMetadata;
use Renesans\Oidc\Provider\JwkExporter;
use Renesans\Redis\RedisClient;
use Renesans\Redis\RedisOptions;
use Time\Duration;

use function Renesans\Coroutine\async;

ini_set('display_errors', '0');
error_reporting(E_ALL);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 3) . '/vendor/autoload.php';

final class BenchFakeHttpClient implements ClientInterface
{
    /**
     * @var Closure(RequestInterface): ResponseInterface
     */
    private Closure $handler;

    /**
     * @param Closure(RequestInterface): ResponseInterface $handler
     */
    public function __construct(Closure $handler)
    {
        $this->handler = $handler;
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        return ($this->handler)($request);
    }
}

final class BenchPassHandler implements RequestHandlerInterface
{
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return new Response(200, ['Content-Type' => 'text/plain'], 'ok');
    }
}

final class BenchPassReplayStore implements DpopReplayStoreInterface
{
    public function consume(string $jti, int $expiresAt): bool
    {
        return true;
    }

    public function purge(?int $now = null): void
    {
    }

    public function count(?int $now = null): int
    {
        return 0;
    }
}

$quick = in_array('--quick', $argv, true);
$budget = $quick ? 0.12 : 0.4;
$warmup = 100;

$emit = static function (array $record): void {
    echo json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
};

$redisHost = getenv('REDIS_HOST') ?: 'redis';
$redisPassword = getenv('REDIS_PASSWORD');

if (!is_string($redisPassword) || $redisPassword === '') {
    $emit([
        'benchmark' => 'oauth2_advanced',
        'package' => 'oauth2-server',
        'skipped' => true,
        'reason' => 'REDIS_PASSWORD is not configured; Redis requires AUTH (set it in .env)',
        'notes' => 'oauth2/oidc advanced benchmark',
    ]);
    exit(0);
}

$loop = new EventLoop();
Loop::set($loop);
$prefix = 'renesans:bench:oauth2_advanced:' . bin2hex(random_bytes(4)) . ':';
$redis = new RedisClient(new RedisOptions(
    host: $redisHost,
    port: (int) (getenv('REDIS_PORT') ?: 6379),
    password: $redisPassword,
    database: (int) (getenv('REDIS_DB') ?: 15),
    clientName: 'renesans-oauth2-advanced-bench',
    tls: false,
), null, $loop);

$future = async(static function () use ($redis, $prefix, $budget, $warmup, $emit): void {
    $runBench = static function (string $name, string $package, string $notes, callable $operation) use ($budget, $warmup, $emit): void {
        try {
            for ($i = 0; $i < $warmup; $i++) {
                $operation($i);
            }

            $ops = 0;
            $elapsedNs = 0;
            $chunk = 16;
            $index = 0;
            $targetNs = (int) ($budget * 1_000_000_000);

            while ($elapsedNs < $targetNs) {
                $start = hrtime(true);

                for ($i = 0; $i < $chunk; $i++) {
                    $operation($index++);
                }

                $elapsedNs += hrtime(true) - $start;
                $ops += $chunk;
                $chunk = min($chunk * 2, 1024);
            }

            $seconds = $elapsedNs / 1_000_000_000;
            $emit([
                'benchmark' => $name,
                'package' => $package,
                'ops' => $ops,
                'seconds' => $seconds,
                'ops_per_sec' => $seconds > 0.0 ? $ops / $seconds : 0.0,
                'rtt_avg_ms' => $seconds > 0.0 ? ($seconds * 1000) / $ops : null,
                'rtt_p99_ms' => null,
                'memory_peak_bytes' => memory_get_peak_usage(true),
                'notes' => $notes,
            ]);
        } catch (Throwable $error) {
            $emit([
                'benchmark' => $name,
                'package' => $package,
                'skipped' => true,
                'reason' => $error::class . ': ' . $error->getMessage(),
                'notes' => $notes,
            ]);
        }
    };

    $now = 1_700_000_000;
    $clock = static function () use (&$now): int {
        return $now;
    };
    $scopes = ScopeSet::fromArray(['openid', 'profile']);
    $issuer = 'https://auth.example.com';
    $clientCallback = 'https://client.example/callback';
    $basicHeader = static fn (string $id, string $secret): string => 'Basic ' . base64_encode(rawurlencode($id) . ':' . rawurlencode($secret));
    $formHeaders = static fn (string $id, string $secret): array => [
        'Authorization' => $basicHeader($id, $secret),
        'Content-Type' => 'application/x-www-form-urlencoded',
    ];

    $ecResource = openssl_pkey_new([
        'private_key_type' => OPENSSL_KEYTYPE_EC,
        'curve_name' => 'prime256v1',
    ]);
    if ($ecResource === false) {
        throw new RuntimeException('Unable to generate EC benchmark key');
    }
    $ecPem = '';
    if (!openssl_pkey_export($ecResource, $ecPem)) {
        throw new RuntimeException('Unable to export EC benchmark key');
    }
    $ecKey = new EcKey($ecPem, 'ec-1', Algorithm::ES256);
    $edKey = EdDsaKey::fromSeed(str_repeat("\x07", 32), 'ed-1', Algorithm::EdDSA);

    $rsaResource = openssl_pkey_new([
        'private_key_bits' => 2048,
        'private_key_type' => OPENSSL_KEYTYPE_RSA,
    ]);
    if ($rsaResource === false) {
        throw new RuntimeException('Unable to generate RSA benchmark key');
    }
    $rsaPem = '';
    if (!openssl_pkey_export($rsaResource, $rsaPem)) {
        throw new RuntimeException('Unable to export RSA benchmark key');
    }
    $rsaKey = new RsaKey($rsaPem, 'rsa-1', Algorithm::RS256);

    $serverRsaResource = openssl_pkey_new([
        'private_key_bits' => 2048,
        'private_key_type' => OPENSSL_KEYTYPE_RSA,
    ]);
    if ($serverRsaResource === false) {
        throw new RuntimeException('Unable to generate server RSA benchmark key');
    }
    $serverRsaPem = '';
    if (!openssl_pkey_export($serverRsaResource, $serverRsaPem)) {
        throw new RuntimeException('Unable to export server RSA benchmark key');
    }
    $serverRsaKey = new RsaKey($serverRsaPem, 'server-key', Algorithm::RS256);
    $serverJwtManager = new JwtManager(
        new KeySet([$serverRsaKey]),
        new JwtOptions(algorithm: Algorithm::RS256, typ: 'JWT', clock: $clock),
    );

    $clientJwk = (new DpopProofBuilder($rsaKey, Algorithm::RS256))->jwk();
    $clientJwk['kid'] = 'client-key';

    $clients = new InMemoryClientStore();
    $clients->addClient(Client::confidential(
        'web-app',
        'app-secret',
        [$clientCallback],
        ['openid', 'profile', 'read'],
        ['authorization_code', 'refresh_token', DeviceAuthorization::GRANT_TYPE],
        'Web App',
        'client_secret_basic',
        false,
        [$clientJwk],
    ));
    $clients->addClient(Client::confidential(
        'device-app',
        'device-secret',
        [$clientCallback],
        ['openid', 'profile', 'read'],
        ['authorization_code', 'refresh_token', DeviceAuthorization::GRANT_TYPE],
        'Device App',
    ));
    $webClient = $clients->find('web-app');
    $deviceClient = $clients->find('device-app');
    if ($webClient === null || $deviceClient === null) {
        throw new RuntimeException('Benchmark clients were not created');
    }

    $deviceOptions = new ServerOptions(
        issuer: $issuer,
        clock: $clock,
        allowedScopes: ['openid', 'profile', 'read'],
        deviceVerificationUri: 'https://auth.example.com/device',
        deviceCodeTtl: 600,
        devicePollingInterval: 5,
    );
    $advancedOptions = new ServerOptions(
        issuer: $issuer,
        clock: $clock,
        allowedScopes: ['openid', 'profile', 'read'],
        deviceVerificationUri: 'https://auth.example.com/device',
        deviceCodeTtl: 600,
        devicePollingInterval: 5,
        pushedAuthorizationRequestTtl: 90,
        authorizationResponseJwtManager: $serverJwtManager,
        authorizationResponseSigningAlgorithm: 'RS256',
        authorizationResponseTtl: 600,
        dpopProofLifetime: 300,
    );

    $deviceStore = new InMemoryDeviceCodeStore($clock);
    $deviceService = new DeviceAuthorizationService($deviceStore, $advancedOptions);
    $fixedDeviceCode = 'benchmark-device-code';
    $fixedDeviceHash = TokenGenerator::hash($fixedDeviceCode);
    $pendingAuthorization = new DeviceAuthorization(
        deviceCodeHash: $fixedDeviceHash,
        userCode: 'BCDF-GHJK',
        clientId: 'device-app',
        scopes: $scopes,
        expiresAt: $now + 600,
        createdAt: $now,
        interval: 5,
    );

    $runBench('device_service_create_authorization', 'oauth2-server', 'DeviceAuthorizationService::createAuthorization with user code generation and store save', static function () use ($deviceService, $deviceStore, $deviceClient, $scopes): void {
        $code = $deviceService->createAuthorization($deviceClient, $scopes);
        $deviceStore->deleteByUserCode($code->userCode);
    });

    $runBench('device_service_approve', 'oauth2-server', 'DeviceAuthorizationService::approve pending authorization and store save', static function () use ($deviceService, $deviceStore, $pendingAuthorization): void {
        $fresh = clone $pendingAuthorization;
        $deviceStore->save($fresh);
        $deviceService->approve($fresh->userCode, 'user-1');
    });

    $runBench('device_service_deny', 'oauth2-server', 'DeviceAuthorizationService::deny pending authorization and store save', static function () use ($deviceService, $deviceStore, $pendingAuthorization): void {
        $fresh = clone $pendingAuthorization;
        $deviceStore->save($fresh);
        $deviceService->deny($fresh->userCode);
    });

    $runBench('device_service_consume', 'oauth2-server', 'DeviceAuthorizationService::consumeApproved atomic one-time consume', static function () use ($deviceService, $deviceStore, $pendingAuthorization, $now, $scopes): void {
        $approved = new DeviceAuthorization(
            deviceCodeHash: $pendingAuthorization->deviceCodeHash,
            userCode: $pendingAuthorization->userCode,
            clientId: $pendingAuthorization->clientId,
            scopes: $scopes,
            expiresAt: $now + 600,
            createdAt: $now,
            status: DeviceAuthorization::STATUS_APPROVED,
            userId: 'user-1',
            approvedScopes: $scopes,
        );
        $deviceStore->save($approved);
        $deviceService->consumeApproved($approved);
    });

    $tokenDeviceStore = new InMemoryDeviceCodeStore($clock);
    $tokenAccessStore = new InMemoryAccessTokenStore($clock);
    $tokenCodes = new InMemoryAuthorizationCodeStore($clock);
    $tokenRefreshStore = new InMemoryRefreshTokenStore($clock);
    $tokenServer = new OAuth2Server($clients, $tokenCodes, $tokenAccessStore, $tokenRefreshStore, $advancedOptions, null, $tokenDeviceStore);
    $tokenEndpoint = $tokenServer->tokenEndpoint();
    $deviceTokenHeaders = $formHeaders('device-app', 'device-secret');
    $deviceTokenPendingBody = http_build_query([
        'grant_type' => DeviceAuthorization::GRANT_TYPE,
        'device_code' => $fixedDeviceCode,
    ]);

    $runBench('token_endpoint_device_code_pending', 'oauth2-server', 'TokenEndpoint device_code grant pending authorization response', static function () use ($tokenEndpoint, $tokenDeviceStore, $pendingAuthorization, $deviceTokenHeaders, $deviceTokenPendingBody, $issuer): void {
        $fresh = clone $pendingAuthorization;
        $tokenDeviceStore->save($fresh);
        $tokenEndpoint->handle(new ServerRequest('POST', $issuer . '/token', $deviceTokenHeaders, $deviceTokenPendingBody));
    });

    $runBench('token_endpoint_device_code_approved', 'oauth2-server', 'TokenEndpoint device_code grant approved issues DPoP-free tokens and consumes code', static function () use ($tokenEndpoint, $tokenDeviceStore, $pendingAuthorization, $deviceTokenHeaders, $deviceTokenPendingBody, $now, $scopes, $issuer): void {
        $approved = new DeviceAuthorization(
            deviceCodeHash: $pendingAuthorization->deviceCodeHash,
            userCode: $pendingAuthorization->userCode,
            clientId: $pendingAuthorization->clientId,
            scopes: $scopes,
            expiresAt: $now + 600,
            createdAt: $now,
            status: DeviceAuthorization::STATUS_APPROVED,
            userId: 'user-1',
            approvedScopes: $scopes,
        );
        $tokenDeviceStore->save($approved);
        $tokenEndpoint->handle(new ServerRequest('POST', $issuer . '/token', $deviceTokenHeaders, $deviceTokenPendingBody));
    });

    $redisDeviceStore = new RedisDeviceCodeStore($redis, $prefix . 'device:', $clock);
    $deviceAuthorization = new DeviceAuthorization(
        deviceCodeHash: TokenGenerator::hash('redis-device-code'),
        userCode: 'WXYZ-2345',
        clientId: 'device-app',
        scopes: $scopes,
        expiresAt: $now + 600,
        createdAt: $now,
        interval: 5,
    );
    $redisDeviceStore->save($deviceAuthorization);

    $runBench('redis_device_code_store_save', 'oauth2-server', 'RedisDeviceCodeStore::save device authorization with user-code index', static function () use ($redisDeviceStore, $deviceAuthorization): void {
        $redisDeviceStore->save($deviceAuthorization);
    });

    $runBench('redis_device_code_store_find', 'oauth2-server', 'RedisDeviceCodeStore::findByDeviceCodeHash hit path (GET + decode)', static function () use ($redisDeviceStore, $deviceAuthorization): void {
        $redisDeviceStore->findByDeviceCodeHash($deviceAuthorization->deviceCodeHash);
    });

    $runBench('redis_device_code_store_consume', 'oauth2-server', 'RedisDeviceCodeStore::save + consumeByDeviceCodeHash atomic one-time consume', static function () use ($redisDeviceStore, $deviceAuthorization): void {
        $redisDeviceStore->save($deviceAuthorization);
        $redisDeviceStore->consumeByDeviceCodeHash($deviceAuthorization->deviceCodeHash);
    });

    $parStore = new InMemoryPushedAuthorizationRequestStore($clock);
    $parRequest = new PushedAuthorizationRequest(
        requestUri: 'urn:ietf:params:oauth:request_uri:bench-request',
        clientId: 'web-app',
        parameters: [
            'response_type' => 'code',
            'redirect_uri' => $clientCallback,
            'scope' => 'openid profile',
            'state' => 'state-par',
            'nonce' => 'nonce-par',
        ],
        expiresAt: $now + 90,
        createdAt: $now,
    );

    $runBench('par_inmemory_store_save_find', 'oauth2-server', 'InMemoryPushedAuthorizationRequestStore save + find hit path', static function () use ($parStore, $parRequest): void {
        $parStore->save($parRequest);
        $parStore->find($parRequest->requestUri);
    });

    $runBench('par_inmemory_store_consume', 'oauth2-server', 'InMemoryPushedAuthorizationRequestStore save + one-time consume', static function () use ($parStore, $parRequest): void {
        $parStore->save($parRequest);
        $parStore->consume($parRequest->requestUri);
    });

    $redisParStore = new RedisPushedAuthorizationRequestStore($redis, $prefix . 'par:', $clock);
    $redisParStore->save($parRequest);

    $runBench('redis_par_store_save', 'oauth2-server', 'RedisPushedAuthorizationRequestStore::save (SETEX + JSON encode)', static function () use ($redisParStore, $parRequest): void {
        $redisParStore->save($parRequest);
    });

    $runBench('redis_par_store_find', 'oauth2-server', 'RedisPushedAuthorizationRequestStore::find hit path (GET + decode)', static function () use ($redisParStore, $parRequest): void {
        $redisParStore->find($parRequest->requestUri);
    });

    $runBench('redis_par_store_consume', 'oauth2-server', 'RedisPushedAuthorizationRequestStore::save + consume (atomic Lua GET/DEL + decode)', static function () use ($redisParStore, $parRequest): void {
        $redisParStore->save($parRequest);
        $redisParStore->consume($parRequest->requestUri);
    });

    $parEndpointStore = new InMemoryPushedAuthorizationRequestStore($clock);
    $parEndpoint = new PushedAuthorizationEndpoint($clients, $parEndpointStore, $advancedOptions);
    $verifier = str_repeat('v', 64);
    $parPushBody = http_build_query([
        'response_type' => 'code',
        'redirect_uri' => $clientCallback,
        'scope' => 'openid profile',
        'state' => 'state-push',
        'nonce' => 'nonce-push',
        'code_challenge' => Renesans\OAuth2\Server\Security\Pkce::challengeFromVerifier($verifier),
        'code_challenge_method' => 'S256',
    ]);
    $parPushHeaders = $formHeaders('web-app', 'app-secret');

    $runBench('par_endpoint_push', 'oauth2-server', 'PushedAuthorizationEndpoint POST push and single-use request_uri response', static function () use ($parEndpoint, $parEndpointStore, $issuer, $parPushHeaders, $parPushBody): void {
        $response = $parEndpoint->handle(new ServerRequest('POST', $issuer . '/par', $parPushHeaders, $parPushBody));
        $decoded = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $uri = $decoded['request_uri'] ?? null;
        if (is_string($uri)) {
            $parEndpointStore->delete($uri);
        }
    });

    $authParStore = new InMemoryPushedAuthorizationRequestStore($clock);
    $serverOptions = $advancedOptions;
    $authCodes = new InMemoryAuthorizationCodeStore($clock);
    $authServer = new OAuth2Server(
        $clients,
        $authCodes,
        new InMemoryAccessTokenStore($clock),
        new InMemoryRefreshTokenStore($clock),
        $serverOptions,
        $authParStore,
    );
    $authorizationEndpoint = $authServer->authorizationEndpointWithDecision(
        static fn (AuthorizationRequest $request): AuthorizationRequestResult => AuthorizationRequestResult::approve('user-1'),
    );
    $parConsumeUrl = $issuer . '/authorize?' . http_build_query([
        'client_id' => 'web-app',
        'request_uri' => $parRequest->requestUri,
    ]);

    $runBench('authorization_endpoint_par_consume', 'oauth2-server', 'AuthorizationEndpoint GET request_uri resolves pushed request, consumes once and issues code', static function () use ($authParStore, $parRequest, $authorizationEndpoint, $parConsumeUrl): void {
        $authParStore->save($parRequest);
        $authorizationEndpoint->handle(new ServerRequest('GET', $parConsumeUrl));
    });

    $passReplay = new BenchPassReplayStore();
    $ecBuilder = new DpopProofBuilder($ecKey);
    $ecJkt = $ecBuilder->thumbprint();
    $ecProof = $ecBuilder->build('POST', $issuer . '/token', accessToken: 'access-token-1', now: $now);
    $ecRequest = new ServerRequest('POST', $issuer . '/token', [
        'DPoP' => $ecProof,
        'Content-Type' => 'application/x-www-form-urlencoded',
    ], 'grant_type=client_credentials');
    $ecVerifier = new DpopProofVerifier($passReplay, $clock, 300);

    $runBench('dpop_proof_verifier_verify_ec', 'oauth2-server', 'DpopProofVerifier::verifyRequest ES256 proof with ath and expected jkt', static function () use ($ecVerifier, $ecRequest, $ecJkt): void {
        $ecVerifier->verifyRequest($ecRequest, 'access-token-1', $ecJkt);
    });

    $edBuilder = new DpopProofBuilder($edKey);
    $edJkt = $edBuilder->thumbprint();
    $edProof = $edBuilder->build('POST', $issuer . '/token', accessToken: 'access-token-1', now: $now);
    $edRequest = new ServerRequest('POST', $issuer . '/token', [
        'DPoP' => $edProof,
        'Content-Type' => 'application/x-www-form-urlencoded',
    ], 'grant_type=client_credentials');
    $edVerifier = new DpopProofVerifier($passReplay, $clock, 300);

    $runBench('dpop_proof_verifier_verify_eddsa', 'oauth2-server', 'DpopProofVerifier::verifyRequest EdDSA proof with ath and expected jkt', static function () use ($edVerifier, $edRequest, $edJkt): void {
        $edVerifier->verifyRequest($edRequest, 'access-token-1', $edJkt);
    });

    $runBench('dpop_replay_store_inmemory_consume', 'oauth2-server', 'InMemoryDpopReplayStore fresh consume + duplicate rejection', static function (int $index) use ($clock, $now): void {
        $store = new InMemoryDpopReplayStore($clock);
        $store->consume('jti-' . $index, $now + 60);
        $store->consume('jti-' . $index, $now + 60);
    });

    $redisReplayStore = new RedisDpopReplayStore($redis, $prefix . 'replay:', $clock);

    $runBench('redis_dpop_replay_store_consume', 'oauth2-server', 'RedisDpopReplayStore::consume unique jti (SET NX EX)', static function (int $index) use ($redisReplayStore, $now): void {
        $redisReplayStore->consume('jti-' . $index, $now + 60);
    });

    $middlewareTokens = new InMemoryAccessTokenStore($clock);
    $middlewareService = new TokenService($middlewareTokens, new InMemoryRefreshTokenStore($clock), $advancedOptions);
    $middlewareToken = $middlewareService->issueAccessToken('web-app', 'user-1', $scopes, dpopJkt: $ecJkt)->value;
    $middlewareProof = $ecBuilder->build('GET', 'https://api.example.com/resource', accessToken: $middlewareToken, now: $now);
    $middlewareRequest = new ServerRequest('GET', 'https://api.example.com/resource', [
        'Authorization' => 'DPoP ' . $middlewareToken,
        'DPoP' => $middlewareProof,
    ]);
    $dpopMiddleware = new DpopTokenMiddleware($middlewareTokens, $advancedOptions, ['openid'], $passReplay);
    $passHandler = new BenchPassHandler();

    $runBench('dpop_token_middleware_valid', 'oauth2-server', 'DpopTokenMiddleware valid DPoP token and proof request', static function () use ($dpopMiddleware, $middlewareRequest, $passHandler): void {
        $dpopMiddleware->process($middlewareRequest, $passHandler);
    });

    $runBench('dpop_proof_builder_build_ec', 'oauth2-client', 'DpopProofBuilder::build ES256 proof with ath', static function () use ($ecBuilder, $issuer, $now): void {
        $ecBuilder->build('POST', $issuer . '/token', accessToken: 'access-token-1', now: $now);
    });

    $runBench('dpop_proof_builder_build_eddsa', 'oauth2-client', 'DpopProofBuilder::build EdDSA proof with ath', static function () use ($edBuilder, $issuer, $now): void {
        $edBuilder->build('POST', $issuer . '/token', accessToken: 'access-token-1', now: $now);
    });

    $runBench('dpop_key_thumbprint', 'oauth2-client', 'DpopProofBuilder::thumbprint canonical JWK hash', static function () use ($ecBuilder): void {
        $ecBuilder->thumbprint();
    });

    $runBench('dpop_key_thumbprint_from_jwk', 'oauth2-server', 'DpopKeyThumbprint::fromJwk canonical thumbprint', static function () use ($ecBuilder): void {
        DpopKeyThumbprint::fromJwk($ecBuilder->jwk());
    });

    $jarSigningKey = new RsaKey($rsaPem, 'client-key', Algorithm::RS256);
    $jarManager = new JwtManager(
        new KeySet([$jarSigningKey]),
        new JwtOptions(algorithm: Algorithm::RS256, typ: 'oauth-authz-req+jwt', clock: $clock),
    );
    $jarClaims = [
        'iss' => 'web-app',
        'aud' => $issuer . '/authorize',
        'client_id' => 'web-app',
        'exp' => $now + 300,
        'iat' => $now,
        'jti' => 'jar-jti-bench',
        'response_type' => 'code',
        'redirect_uri' => $clientCallback,
        'scope' => 'openid profile',
        'state' => 'state-jar',
        'nonce' => 'nonce-jar',
    ];
    $jarObject = $jarManager->issue($jarClaims, algorithm: 'RS256');
    $jarReplay = new BenchPassReplayStore();

    $runBench('jar_request_object_validator_verify', 'oauth2-server', 'RequestObjectValidator RS256 request object validation, claims and jti replay', static function () use ($jarObject, $webClient, $issuer, $now, $jarReplay): void {
        RequestObjectValidator::validate(
            $jarObject,
            $webClient,
            $issuer,
            $issuer . '/authorize',
            $now,
            300,
            $jarReplay,
        );
    });

    $jarmResponder = new JarmResponder($advancedOptions);
    $jarmParams = ['code' => 'auth-code-1', 'state' => 'state-jarm'];

    $runBench('jarm_responder_sign_query', 'oauth2-server', 'JarmResponder query.jwt signs RS256 JWT and appends redirect query', static function () use ($jarmResponder, $jarmParams, $clientCallback): void {
        $jarmResponder->respond($clientCallback, JarmResponder::JWT_QUERY, $jarmParams, 'web-app');
    });

    $runBench('jarm_responder_sign_form_post', 'oauth2-server', 'JarmResponder form_post.jwt signs JWT and escapes HTML form', static function () use ($jarmResponder, $jarmParams, $clientCallback): void {
        $jarmResponder->respond($clientCallback, JarmResponder::JWT_FORM_POST, $jarmParams, 'web-app');
    });

    $jarmManager = new JwtManager(new KeySet([$serverRsaKey]), new JwtOptions(algorithm: Algorithm::RS256, clock: $clock));
    $jarmJwt = $jarmManager->issue([
        'iss' => 'https://idp.example.com',
        'aud' => 'client-id',
        'iat' => $now,
        'exp' => $now + 300,
        'code' => 'code-jarm',
        'state' => 'state-jarm',
    ], algorithm: 'RS256');
    $jarmKeySet = new KeySet([$serverRsaKey]);
    $clientJarmJwt = $jarmManager->issue([
        'iss' => 'https://idp.example.com',
        'aud' => 'web-app',
        'iat' => $now,
        'exp' => $now + 300,
        'code' => 'code-jarm',
        'state' => 'state-jarm',
    ], algorithm: 'RS256');
    $jsonResponse = static fn (array $data, int $status = 200): Response => new Response(
        $status,
        ['Content-Type' => 'application/json'],
        json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
    );

    $oauthClientOptions = new OAuth2ClientOptions(
        clientId: 'web-app',
        clientSecret: 'app-secret',
        redirectUri: $clientCallback,
        authorizationEndpoint: 'https://idp.example.com/authorize',
        tokenEndpoint: 'https://idp.example.com/token',
        scopes: ['openid', 'profile'],
        tokenEndpointAuthMethod: OAuth2ClientOptions::AUTH_CLIENT_SECRET_BASIC,
        clock: $clock,
        dpopKey: $ecKey,
        pushedAuthorizationEndpoint: 'https://idp.example.com/par',
        deviceAuthorizationEndpoint: 'https://idp.example.com/device',
    );
    $deviceResponse = [
        'device_code' => 'device-code-bench',
        'user_code' => 'ABCD-EFGH',
        'verification_uri' => 'https://idp.example.com/device',
        'verification_uri_complete' => 'https://idp.example.com/device?user_code=ABCD-EFGH',
        'expires_in' => 600,
        'interval' => 5,
    ];
    $oauthClientHttp = new BenchFakeHttpClient(static function (RequestInterface $request) use ($jsonResponse, $deviceResponse, $jarmJwt): ResponseInterface {
        $uri = (string) $request->getUri();
        if (str_ends_with($uri, '/par')) {
            return $jsonResponse([
                'request_uri' => 'urn:ietf:params:oauth:request_uri:bench',
                'expires_in' => 90,
            ], 201);
        }
        if (str_ends_with($uri, '/device')) {
            return $jsonResponse($deviceResponse);
        }
        if (str_ends_with($uri, '/token')) {
            $body = (string) $request->getBody();
            if (str_contains($body, 'device_code')) {
                return $jsonResponse([
                    'access_token' => 'device-access-token',
                    'token_type' => 'Bearer',
                    'refresh_token' => 'device-refresh-token',
                    'expires_in' => 3600,
                    'scope' => 'openid profile',
                ]);
            }
            return $jsonResponse([
                'access_token' => 'access-token-bench',
                'token_type' => 'DPoP',
                'expires_in' => 3600,
            ]);
        }
        return $jsonResponse(['ok' => true]);
    });
    $oauthClient = new OAuth2Client($oauthClientOptions, $oauthClientHttp);

    $runBench('oauth2_client_create_authorization_url_dpop', 'oauth2-client', 'OAuth2Client createAuthorizationUrl with DPoP jkt, PKCE and state storage', static function () use ($oauthClient): void {
        $oauthClient->createAuthorizationUrl(state: 'state-bench', extraParams: ['response_mode' => 'query.jwt']);
    });

    $runBench('oauth2_client_push_authorization_request', 'oauth2-client', 'OAuth2Client pushAuthorizationRequest via fake PSR-18 and DPoP proof', static function () use ($oauthClient): void {
        $oauthClient->pushAuthorizationRequest([
            'response_type' => 'code',
            'client_id' => 'web-app',
            'redirect_uri' => 'https://client.example/callback',
            'scope' => 'openid profile',
            'state' => 'state-push',
        ]);
    });

    $runBench('oauth2_client_create_par_dpop', 'oauth2-client', 'OAuth2Client createPushedAuthorizationRequest with PAR, DPoP and authorization URL', static function () use ($oauthClient): void {
        $oauthClient->createPushedAuthorizationRequest(
            scopes: ['openid', 'profile'],
            state: 'state-par-bench',
            nonce: 'nonce-par-bench',
        );
    });

    $runBench('oauth2_client_device_start', 'oauth2-client', 'OAuth2Client startDeviceAuthorization via fake PSR-18', static function () use ($oauthClient): void {
        $oauthClient->startDeviceAuthorization(['openid', 'profile']);
    });

    $runBench('oauth2_client_device_poll_success', 'oauth2-client', 'OAuth2Client pollDeviceToken success token parsing and store', static function () use ($oauthClient): void {
        $oauthClient->pollDeviceToken('device-code-bench');
    });

    $oauthClientPendingHttp = new BenchFakeHttpClient(static fn (): ResponseInterface => new Response(
        400,
        ['Content-Type' => 'application/json'],
        '{"error":"authorization_pending","error_description":"Authorization is pending"}',
    ));
    $oauthClientPending = new OAuth2Client($oauthClientOptions, $oauthClientPendingHttp);

    $runBench('oauth2_client_device_poll_pending', 'oauth2-client', 'OAuth2Client pollDeviceToken maps authorization_pending error to exception', static function () use ($oauthClientPending): void {
        try {
            $oauthClientPending->pollDeviceToken('device-code-bench');
        } catch (DeviceAuthorizationPendingException) {
        }
    });

    $runBench('oauth2_client_jarm_verify', 'oauth2-client', 'OAuth2Client parseJarmResponse verifies signed JARM JWT and extracts claims', static function () use ($oauthClient, $clientJarmJwt, $jarmKeySet): void {
        $oauthClient->parseJarmResponse($clientJarmJwt, $jarmKeySet, 'https://idp.example.com');
    });

    $discoveryData = [
        'issuer' => $issuer,
        'authorization_endpoint' => $issuer . '/authorize',
        'token_endpoint' => $issuer . '/token',
        'jwks_uri' => $issuer . '/.well-known/jwks.json',
        'userinfo_endpoint' => $issuer . '/userinfo',
        'revocation_endpoint' => $issuer . '/revoke',
        'introspection_endpoint' => $issuer . '/introspect',
        'end_session_endpoint' => $issuer . '/logout',
        'pushed_authorization_request_endpoint' => $issuer . '/par',
        'device_authorization_endpoint' => $issuer . '/device',
        'device_verification_endpoint' => $issuer . '/device',
        'response_types_supported' => ['code'],
        'response_modes_supported' => ['query', 'fragment', 'form_post', 'query.jwt', 'fragment.jwt', 'form_post.jwt', 'jwt'],
        'grant_types_supported' => ['authorization_code', 'refresh_token', 'client_credentials', 'urn:ietf:params:oauth:grant-type:device_code'],
        'subject_types_supported' => ['public'],
        'id_token_signing_alg_values_supported' => ['RS256', 'ES256'],
        'authorization_signing_alg_values_supported' => ['RS256'],
        'dpop_signing_alg_values_supported' => ['ES256', 'EdDSA'],
        'request_parameter_supported' => true,
        'request_uri_parameter_supported' => true,
        'require_pushed_authorization_requests' => false,
        'scopes_supported' => ['openid', 'profile', 'email'],
        'token_endpoint_auth_methods_supported' => ['client_secret_basic', 'client_secret_post', 'none'],
        'code_challenge_methods_supported' => ['S256', 'plain'],
        'claims_supported' => ['sub', 'iss', 'aud', 'exp', 'iat', 'name', 'email'],
    ];
    $oidcMetadata = ProviderMetadata::fromArray($discoveryData, $issuer);
    $rsaJwks = JwkExporter::exportKeys(new KeySet([$serverRsaKey]));
    $rsaJwksJson = json_encode($rsaJwks, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    $discoveryJson = json_encode($discoveryData, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    $oidcOptions = new OidcOptions(
        issuer: $issuer,
        clientId: 'web-app',
        clientSecret: 'app-secret',
        redirectUri: $clientCallback,
        scopes: ['openid', 'profile', 'email'],
        clock: $clock,
        dpopKey: $ecKey,
    );
    $oidcHttp = new BenchFakeHttpClient(static function (RequestInterface $request) use ($discoveryJson, $rsaJwksJson, $jsonResponse): ResponseInterface {
        $uri = (string) $request->getUri();
        if (str_contains($uri, 'openid-configuration')) {
            return new Response(200, ['Content-Type' => 'application/json'], $discoveryJson);
        }
        if (str_ends_with($uri, '/jwks') || str_contains($uri, 'jwks.json')) {
            return new Response(200, ['Content-Type' => 'application/json'], $rsaJwksJson);
        }
        if (str_ends_with($uri, '/par')) {
            return $jsonResponse([
                'request_uri' => 'urn:ietf:params:oauth:request_uri:oidc-bench',
                'expires_in' => 90,
            ], 201);
        }
        return $jsonResponse(['ok' => true]);
    });

    $runBench('oidc_provider_metadata_parse', 'oidc', 'ProviderMetadata::fromArray validates and normalizes discovery advanced fields', static function () use ($discoveryData, $issuer): void {
        ProviderMetadata::fromArray($discoveryData, $issuer);
    });

    $oidcDiscoveryCache = new InMemoryDiscoveryCache($clock);
    $oidcDiscoveryCache->set($issuer, $oidcMetadata);
    $oidcDiscoveryClient = new DiscoveryClient($oidcHttp, $oidcDiscoveryCache, $clock, allowUnsafeRedirectingClient: true);
    $oidcDiscoveryClient->discover($issuer);
    $oidcClientDiscovery = new OidcClient($oidcOptions, $oidcHttp, null, $oidcDiscoveryClient, allowUnsafeRedirectingClient: true);

    $runBench('oidc_client_discovery_cache', 'oidc', 'OidcClient getDiscovery served from InMemoryDiscoveryCache', static function () use ($oidcClientDiscovery): void {
        $oidcClientDiscovery->getDiscovery();
    });

    $oidcClient = new OidcClient(
        $oidcOptions,
        $oidcHttp,
        null,
        new DiscoveryClient($oidcHttp, null, $clock, $oidcMetadata, allowUnsafeRedirectingClient: true),
        allowUnsafeRedirectingClient: true,
    );

    $runBench('oidc_client_par_dpop', 'oidc', 'OidcClient createPushedAuthorizationRequest with DPoP and PAR via fake PSR-18', static function () use ($oidcClient): void {
        $oidcClient->createPushedAuthorizationRequest(
            scopes: ['openid', 'profile', 'email'],
            state: 'state-oidc-par',
            nonce: 'nonce-oidc-par',
        );
    });

    $oidcJwksFetcher = new JwksFetcher($oidcHttp, $clock, allowUnsafeRedirectingClient: true);
    $oidcJwksFetcher->getKeys($oidcMetadata->jwksUri);
    $oidcJarmClient = new OidcClient(
        $oidcOptions,
        $oidcHttp,
        null,
        new DiscoveryClient($oidcHttp, null, $clock, $oidcMetadata, allowUnsafeRedirectingClient: true),
        null,
        $oidcJwksFetcher,
        allowUnsafeRedirectingClient: true,
    );
    $oidcJarmJwt = $jarmManager->issue([
        'iss' => $issuer,
        'aud' => 'web-app',
        'iat' => $now,
        'exp' => $now + 300,
        'code' => 'oidc-code-jarm',
        'state' => 'state-oidc-jarm',
    ], algorithm: 'RS256');

    $runBench('oidc_client_jarm_verify', 'oidc', 'OidcClient verifyJarmResponse with cached JWKS and JARM claim validation', static function () use ($oidcJarmClient, $oidcJarmJwt): void {
        $oidcJarmClient->verifyJarmResponse($oidcJarmJwt);
    });

    $rsaFetcher = new JwksFetcher($oidcHttp, $clock, allowUnsafeRedirectingClient: true);
    $rsaValidator = new IdTokenValidator($oidcOptions, $rsaFetcher, $clock);
    $rsaJwtManager = new JwtManager(new KeySet([$serverRsaKey]), new JwtOptions(typ: 'JWT', clock: $clock));
    $idTokenClaims = [
        'iss' => $issuer,
        'sub' => 'user-1',
        'aud' => 'web-app',
        'iat' => $now,
        'exp' => $now + 3600,
    ];
    $idToken = $rsaJwtManager->issue($idTokenClaims, algorithm: 'RS256');
    $rsaValidator->validate($idToken, $oidcMetadata);

    $runBench('oidc_client_id_token_validate_rs256', 'oidc', 'IdTokenValidator RS256 ID token decode and validation with cached JWKS', static function () use ($rsaValidator, $idToken, $oidcMetadata): void {
        $rsaValidator->validate($idToken, $oidcMetadata);
    });

    $cursor = '0';

    do {
        $response = $redis->command('SCAN', $cursor, 'MATCH', $prefix . '*', 'COUNT', 500);

        if (is_array($response) && isset($response[0], $response[1]) && is_array($response[1])) {
            $cursor = (string) $response[0];
            $keysToDelete = [];

            foreach ($response[1] as $key) {
                if (is_string($key)) {
                    $keysToDelete[] = $key;
                }
            }

            if ($keysToDelete !== []) {
                $redis->del(...$keysToDelete);
            }
        } else {
            break;
        }
    } while ($cursor !== '0');
});

try {
    $deadline = hrtime(true) + (int) (90.0 * 1_000_000_000);

    while (!$future->isSettled()) {
        $remaining = $deadline - hrtime(true);

        if ($remaining <= 0) {
            throw new RuntimeException('OAuth2 advanced benchmark timed out');
        }

        $loop->runOnce(Duration::fromNanoseconds(max(1, min(10_000_000, $remaining))));
    }

    $future->await();
} catch (Throwable $error) {
    $emit([
        'benchmark' => 'oauth2_advanced',
        'package' => 'oauth2-server',
        'skipped' => true,
        'reason' => $error::class . ': ' . $error->getMessage(),
        'notes' => 'oauth2/oidc advanced benchmark',
    ]);
} finally {
    try {
        $redis->close();
    } catch (Throwable) {
    }

    Loop::reset();
}
