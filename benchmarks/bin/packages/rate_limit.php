<?php

declare(strict_types=1);

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Auth\AuthContext;
use Renesans\Auth\Gate;
use Renesans\Auth\GenericUser;

use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\Http\Message\Uri;
use Renesans\RateLimit\ClientIpKeyResolver;
use Renesans\RateLimit\InMemoryRateLimitStore;
use Renesans\RateLimit\RateLimitAlgorithm;
use Renesans\RateLimit\RateLimitHeaders;
use Renesans\RateLimit\RateLimitMiddleware;
use Renesans\RateLimit\RateLimitMiddlewareOptions;
use Renesans\RateLimit\RateLimitResult;
use Renesans\RateLimit\RateLimitRule;
use Renesans\RateLimit\RateLimiter;
use Renesans\RateLimit\RedisRateLimitStore;
use Renesans\RateLimit\UserOrIpKeyResolver;
use Renesans\Redis\RedisClient;
use Renesans\Redis\RedisOptions;
use Time\Duration;

use function Renesans\Coroutine\async;

ini_set('display_errors', '0');
error_reporting(E_ALL);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 3) . '/vendor/autoload.php';

$quick = in_array('--quick', $argv, true);
$budget = $quick ? 0.12 : 0.4;
$warmup = 100;

$emit = static function (array $record): void {
    echo json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
};

$runBench = static function (string $name, string $package, string $notes, callable $operation) use ($budget, $warmup, $emit): void {
    try {
        for ($i = 0; $i < $warmup; $i++) {
            $operation();
        }

        $ops = 0;
        $elapsedNs = 0;
        $chunk = 32;

        while ($elapsedNs < (int) ($budget * 1_000_000_000)) {
            $start = hrtime(true);

            for ($i = 0; $i < $chunk; $i++) {
                $operation();
            }

            $elapsedNs += hrtime(true) - $start;
            $ops += $chunk;
            $chunk = min($chunk * 2, 8192);
        }

        $seconds = $elapsedNs / 1_000_000_000;
        $emit([
            'benchmark' => $name,
            'package' => $package,
            'ops' => $ops,
            'seconds' => $seconds,
            'ops_per_sec' => $seconds > 0.0 ? $ops / $seconds : 0.0,
            'rtt_avg_ms' => null,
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

foreach ([RateLimitAlgorithm::FixedWindow, RateLimitAlgorithm::SlidingWindow, RateLimitAlgorithm::TokenBucket] as $algorithm) {
    $allowedStore = new InMemoryRateLimitStore();
    $allowedRule = new RateLimitRule('bench', 1_000_000_000, 60, $algorithm);
    $allowedKey = 'bench:' . $algorithm->value . ':allowed';
    $allowedCounter = 0;

    $runBench(
        'in_memory_' . $algorithm->value . '_allowed',
        'rate-limit',
        'InMemoryRateLimitStore::attempt allowed path, ' . $algorithm->value . ', periodic clear',
        static function () use ($allowedStore, $allowedRule, $allowedKey, $now, &$allowedCounter): void {
            $allowedCounter++;

            if (($allowedCounter & 127) === 0) {
                $allowedStore->clear($allowedKey);
            }

            $allowedStore->attempt($allowedRule, $allowedKey, $now);
        },
    );

    $limitedStore = new InMemoryRateLimitStore();
    $limitedRule = new RateLimitRule('bench', 1, 60, $algorithm);
    $limitedKey = 'bench:' . $algorithm->value . ':limited';
    $limitedStore->attempt($limitedRule, $limitedKey, $now);

    $runBench(
        'in_memory_' . $algorithm->value . '_limited',
        'rate-limit',
        'InMemoryRateLimitStore::attempt limited path with retryAfter, ' . $algorithm->value,
        static function () use ($limitedStore, $limitedRule, $limitedKey, $now): void {
            $limitedStore->attempt($limitedRule, $limitedKey, $now);
        },
    );
}

$peekStore = new InMemoryRateLimitStore();
$peekRule = new RateLimitRule('bench', 1_000_000_000, 60, RateLimitAlgorithm::FixedWindow);
$peekStore->attempt($peekRule, 'bench:peek', $now);

$runBench(
    'in_memory_peek',
    'rate-limit',
    'InMemoryRateLimitStore::peek fixed window without state mutation',
    static function () use ($peekStore, $peekRule, $now): void {
        $peekStore->peek($peekRule, 'bench:peek', $now);
    },
);

$limiter = new RateLimiter(new InMemoryRateLimitStore());
$runBench(
    'limiter_attempt_fixed',
    'rate-limit',
    'RateLimiter::attempt creates rule and delegates to in-memory store',
    static function () use ($limiter): void {
        static $counter = 0;
        $counter++;
        $key = 'limiter:' . ($counter & 63);

        if (($counter & 255) === 0) {
            $limiter->clear($key);
        }

        $limiter->attempt($key, 1_000_000_000, 60);
    },
);

$middlewareRequest = new ServerRequest(
    'GET',
    new Uri('/login'),
    ['X-Forwarded-For' => '198.51.100.1, 10.0.0.2'],
    null,
    '1.1',
    ['REMOTE_ADDR' => '203.0.113.5'],
);
$okResponse = new Response(200, ['X-Existing' => 'yes'], 'ok');
$okHandler = new class($okResponse) implements RequestHandlerInterface {
    public function __construct(
        private readonly ResponseInterface $response,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return $this->response;
    }
};

$middlewareStore = new InMemoryRateLimitStore();
$middlewareLimiter = new RateLimiter($middlewareStore, static fn (): int => 1_700_000_000);
$allowedMiddleware = new RateLimitMiddleware($middlewareLimiter, new RateLimitRule('login', 1_000_000_000, 60));
$allowedMiddlewareCounter = 0;

$runBench(
    'middleware_allowed_single_rule',
    'rate-limit',
    'RateLimitMiddleware allowed path with default IP resolver and RateLimit headers',
    static function () use ($allowedMiddleware, $middlewareRequest, $okHandler, $middlewareStore, &$allowedMiddlewareCounter): void {
        $allowedMiddlewareCounter++;

        if (($allowedMiddlewareCounter & 127) === 0) {
            $middlewareStore->clear('rate_limit:login:203.0.113.5');
        }

        $allowedMiddleware->process($middlewareRequest, $okHandler);
    },
);

$multiMiddlewareStore = new InMemoryRateLimitStore();
$multiLimiter = new RateLimiter($multiMiddlewareStore, static fn (): int => 1_700_000_000);
$multiMiddleware = new RateLimitMiddleware($multiLimiter, [
    new RateLimitRule('short', 1_000_000_000, 60),
    new RateLimitRule('long', 1_000_000_000, 60),
    new RateLimitRule('burst', 1_000_000_000, 60, RateLimitAlgorithm::TokenBucket),
]);
$multiMiddlewareCounter = 0;

$runBench(
    'middleware_allowed_multi_rule',
    'rate-limit',
    'RateLimitMiddleware allowed path with three rules and header result selection',
    static function () use ($multiMiddleware, $middlewareRequest, $okHandler, $multiMiddlewareStore, &$multiMiddlewareCounter): void {
        $multiMiddlewareCounter++;

        if (($multiMiddlewareCounter & 127) === 0) {
            foreach (['short', 'long', 'burst'] as $ruleKey) {
                $multiMiddlewareStore->clear('rate_limit:' . $ruleKey . ':203.0.113.5');
            }
        }

        $multiMiddleware->process($middlewareRequest, $okHandler);
    },
);

$limitedMiddlewareStore = new InMemoryRateLimitStore();
$limitedLimiter = new RateLimiter($limitedMiddlewareStore, static fn (): int => 1_700_000_000);
$limitedMiddleware = new RateLimitMiddleware($limitedLimiter, new RateLimitRule('login', 1, 60));
$limitedMiddleware->process($middlewareRequest, $okHandler);

$runBench(
    'middleware_limited_429',
    'rate-limit',
    'RateLimitMiddleware limited path building 429 response with headers',
    static function () use ($limitedMiddleware, $middlewareRequest, $okHandler): void {
        $limitedMiddleware->process($middlewareRequest, $okHandler);
    },
);

$callbackMiddlewareStore = new InMemoryRateLimitStore();
$callbackLimiter = new RateLimiter($callbackMiddlewareStore, static fn (): int => 1_700_000_000);
$callbackResponse = new Response(429, ['Content-Type' => 'application/json'], '{"error":"slow-down"}');
$callbackMiddleware = new RateLimitMiddleware(
    $callbackLimiter,
    new RateLimitRule('login', 1, 60),
    null,
    static function (ServerRequestInterface $request, RateLimitResult $result) use ($callbackResponse): ResponseInterface {
        return $callbackResponse;
    },
    new RateLimitMiddlewareOptions(includeLegacyHeaders: true),
);
$callbackMiddleware->process($middlewareRequest, $okHandler);

$runBench(
    'middleware_limited_callback_legacy',
    'rate-limit',
    'RateLimitMiddleware limited path with onExceeded callback and legacy headers',
    static function () use ($callbackMiddleware, $middlewareRequest, $okHandler): void {
        $callbackMiddleware->process($middlewareRequest, $okHandler);
    },
);

$ipResolver = new ClientIpKeyResolver();
$trustedIpResolver = new ClientIpKeyResolver(['203.0.113.5']);
$trustedRequest = new ServerRequest(
    'GET',
    new Uri('/'),
    ['X-Forwarded-For' => '198.51.100.1, 10.0.0.2'],
    null,
    '1.1',
    ['REMOTE_ADDR' => '203.0.113.5'],
);

$runBench(
    'key_resolver_client_ip',
    'rate-limit',
    'ClientIpKeyResolver::resolve untrusted REMOTE_ADDR fast path',
    static function () use ($ipResolver, $middlewareRequest): void {
        $ipResolver->resolve($middlewareRequest);
    },
);

$runBench(
    'key_resolver_client_ip_trusted',
    'rate-limit',
    'ClientIpKeyResolver::resolve trusted proxy with X-Forwarded-For parsing',
    static function () use ($trustedIpResolver, $trustedRequest): void {
        $trustedIpResolver->resolve($trustedRequest);
    },
);

$authUser = new GenericUser('42', 'hash', ['user'], []);
$authContext = new AuthContext($authUser, 'web', new Gate());
$authRequest = $middlewareRequest->withAttribute(AuthContext::class, $authContext);
$anonymousRequest = $middlewareRequest;
$userOrIpResolver = new UserOrIpKeyResolver();
$ipOnlyResolver = new UserOrIpKeyResolver(static fn (): ?string => null);

$runBench(
    'key_resolver_user_or_ip_auth',
    'rate-limit',
    'UserOrIpKeyResolver::resolve authenticated AuthContext lookup',
    static function () use ($userOrIpResolver, $authRequest): void {
        $userOrIpResolver->resolve($authRequest);
    },
);

$runBench(
    'key_resolver_user_or_ip_fallback',
    'rate-limit',
    'UserOrIpKeyResolver::resolve anonymous request fallback to IP',
    static function () use ($ipOnlyResolver, $anonymousRequest): void {
        $ipOnlyResolver->resolve($anonymousRequest);
    },
);

$runBench(
    'rule_result_headers_build',
    'rate-limit',
    'RateLimitRule + RateLimitResult + RateLimitHeaders::build with legacy headers',
    static function () use ($now): void {
        $rule = new RateLimitRule('api', 100, 60, RateLimitAlgorithm::SlidingWindow, 2);
        $result = new RateLimitResult(true, $rule->maxAttempts, 98, $now + 60, 0, 2, $rule->algorithm, 'api:ip');
        RateLimitHeaders::build($result, true);
    },
);

$headersResult = new RateLimitResult(true, 100, 98, $now + 60, 0, 2, RateLimitAlgorithm::FixedWindow, 'api:ip');
$headers = RateLimitHeaders::build($headersResult, false);
$baseResponse = new Response(200, ['X-Existing' => 'yes'], 'ok');

$runBench(
    'headers_apply_response',
    'rate-limit',
    'RateLimitHeaders::apply three headers onto PSR-7 response',
    static function () use ($baseResponse, $headers): void {
        RateLimitHeaders::apply($baseResponse, $headers);
    },
);

$redisHost = getenv('REDIS_HOST') ?: 'redis';
$redisPassword = getenv('REDIS_PASSWORD');
$redisSkipReason = !is_string($redisHost) || $redisHost === ''
    ? 'REDIS_HOST is not configured; RedisRateLimitStore is network-bound'
    : (!is_string($redisPassword) || $redisPassword === ''
        ? 'REDIS_PASSWORD is not configured; Redis requires AUTH (set it in .env)'
        : null);

if ($redisSkipReason !== null) {
    $emit([
        'benchmark' => 'redis_rate_limit_fixed_attempt',
        'package' => 'rate-limit',
        'skipped' => true,
        'reason' => $redisSkipReason,
        'notes' => 'Run inside benchmarks compose network to measure real Redis round-trips',
    ]);
} else {
    $loop = new EventLoop();
    Loop::set($loop);
    $redisPrefix = 'renesans:bench:rate_limit:' . bin2hex(random_bytes(4)) . ':';
    $client = new RedisClient(new RedisOptions(
        host: $redisHost,
        port: (int) (getenv('REDIS_PORT') ?: 6379),
        password: (string) $redisPassword,
        database: (int) (getenv('REDIS_DB') ?: 15),
        clientName: 'renesans-rate-limit-bench',
        tls: false,
    ), null, $loop);

    try {
        $redisStore = new RedisRateLimitStore($client, $redisPrefix);
        $redisRule = new RateLimitRule('bench', 1_000_000_000, 60);
        $redisBudget = min(0.06, $budget);
        $redisKeys = [];

        for ($index = 0; $index < 64; $index++) {
            $redisKeys[] = 'bench:' . $index;
        }

        $redisOps = 0;
        $redisFuture = async(static function () use ($redisStore, $redisRule, $redisKeys, $redisBudget, &$redisOps): void {
            $deadline = hrtime(true) + (int) ($redisBudget * 1_000_000_000);
            $index = 0;

            do {
                $redisStore->attempt($redisRule, $redisKeys[$index & 63], 1_700_000_000);
                $index++;
                $redisOps++;
            } while (hrtime(true) < $deadline);

            foreach ($redisKeys as $redisKey) {
                $redisStore->clear($redisKey);
            }
        });

        $deadline = hrtime(true) + (int) (5.0 * 1_000_000_000);

        while (!$redisFuture->isSettled()) {
            $remaining = $deadline - hrtime(true);

            if ($remaining <= 0) {
                throw new RuntimeException('Redis benchmark timed out');
            }

            $loop->runOnce(Duration::fromNanoseconds(max(1, min(10_000_000, $remaining))));
        }

        $redisFuture->await();

        $emit([
            'benchmark' => 'redis_rate_limit_fixed_attempt',
            'package' => 'rate-limit',
            'ops' => $redisOps,
            'seconds' => $redisBudget,
            'ops_per_sec' => $redisBudget > 0.0 ? $redisOps / $redisBudget : 0.0,
            'rtt_avg_ms' => null,
            'rtt_p99_ms' => null,
            'memory_peak_bytes' => memory_get_peak_usage(true),
            'notes' => 'RedisRateLimitStore::attempt fixed window over real Redis (network-bound, atomic Lua preserved)',
        ]);
    } catch (Throwable $error) {
        $emit([
            'benchmark' => 'redis_rate_limit_fixed_attempt',
            'package' => 'rate-limit',
            'skipped' => true,
            'reason' => $error::class . ': ' . $error->getMessage(),
            'notes' => 'RedisRateLimitStore::attempt fixed window over real Redis',
        ]);
    } finally {
        try {
            $client->close();
        } catch (Throwable) {
        }

        Loop::reset();
    }
}
