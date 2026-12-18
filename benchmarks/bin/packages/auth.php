<?php

declare(strict_types=1);

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Auth\AuthContext;
use Renesans\Auth\AuthManager;
use Renesans\Auth\Gate;
use Renesans\Auth\InMemoryUserProvider;
use Renesans\Auth\PasswordAuthenticator;
use Renesans\Auth\SessionGuard;
use Renesans\Cookie\Cookie;
use Renesans\Cookie\CookieFormatter;
use Renesans\Cookie\CookieParser;
use Renesans\Cookie\CookieSigner;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\Http\Message\Uri;
use Renesans\Jwt\JwtManager;
use Renesans\Jwt\JwtOptions;
use Renesans\Jwt\Key\HmacKey;
use Renesans\Password\PasswordHasher;
use Renesans\Password\PasswordHasherOptions;
use Renesans\Password\PasswordPolicy;
use Renesans\Session\InMemorySessionStore;
use Renesans\Session\Session;
use Renesans\Session\SessionManager;
use Renesans\Session\SessionMiddleware;
use Renesans\Session\SessionOptions;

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

$hasher = new PasswordHasher(new PasswordHasherOptions(
    memoryCost: 1024,
    timeCost: 1,
    threads: 1,
));
$lowHash = $hasher->hash('correct horse battery staple');
$policy = new PasswordPolicy(minLength: 12, requireUppercase: true, requireLowercase: true, requireDigit: true, requireSymbol: true);

$runBench('password_policy_validate', 'password', 'validate 28-char strong password with default policy rules', static function () use ($policy): void {
    $policy->validate('Correct-Horse-Battery-99');
});

$runBench('password_verify_argon2id_lowcost', 'password', 'verify password against Argon2id hash (1024 KiB, time=1)', static function () use ($hasher, $lowHash): void {
    $hasher->verify('correct horse battery staple', $lowHash);
});

$cookie = new Cookie('session', 'abc123value', new DateTimeImmutable('+1 hour'), 3600, '/', null, true, true);
$formatter = new CookieFormatter();
$parser = new CookieParser();
$setCookie = $formatter->build($cookie);

$runBench('cookie_format_parse', 'cookie', 'CookieFormatter::build + CookieParser::parseSetCookieHeader', static function () use ($formatter, $parser, $cookie): void {
    $parser->parseSetCookieHeader($formatter->build($cookie));
});

$runBench('cookie_signer_roundtrip', 'cookie', 'CookieSigner sign + verify HMAC-SHA256', static function () use ($setCookie): void {
    static $signer = null;
    static $signed = null;

    if ($signer === null) {
        $signer = new CookieSigner(str_repeat('k', 32));
        $signed = $signer->sign('value-123', 3600);
    }

    $signer->verify($signed);
});

$sessionOptions = new SessionOptions(secure: false, cookieLifetime: 3600);
$sessionManager = new SessionManager(new InMemorySessionStore(), $sessionOptions);
$sessionRequest = new ServerRequest('GET', new Uri('/'), [], '', '1.1');

$runBench('session_start_save', 'session', 'SessionManager start + set + save on InMemory store', static function () use ($sessionManager, $sessionRequest): void {
    $session = $sessionManager->start($sessionRequest);
    $session->set('user_id', '42');
    $sessionManager->save($session);
});

$jwtManager = new JwtManager(new HmacKey(str_repeat('s', 32)), new JwtOptions(clock: static fn (): int => 1_700_000_000));
$jwtClaims = ['sub' => '42', 'iss' => 'renesans', 'aud' => 'api', 'exp' => 1_700_003_600, 'iat' => 1_700_000_000];

$runBench('jwt_hs256_issue_validate', 'jwt', 'HS256 JwtManager issue + validate with standard claims', static function () use ($jwtManager, $jwtClaims): void {
    $token = $jwtManager->issue($jwtClaims);
    $jwtManager->validate($token);
});

$passwordHasher = new PasswordHasher(new PasswordHasherOptions(memoryCost: 1024, timeCost: 1, threads: 1));
$userHash = $passwordHasher->hash('secret-password');
$provider = new InMemoryUserProvider();
$user = new Renesans\Auth\GenericUser('42', $userHash, ['user'], ['posts.read']);
$provider->add($user, ['email' => 'user@example.com']);
$authenticator = new PasswordAuthenticator($provider, $passwordHasher);
$sessionGuard = new SessionGuard($provider);
$gate = new Gate();
$gate->define('posts.edit', static fn (Renesans\Auth\UserInterface $u, mixed ...$args): bool => $u->getAuthIdentifier() === '42');
$authManager = new AuthManager($sessionGuard, $authenticator, null, null, $gate);
$session = new Session('abcdef0123456789', [], clock: static fn (): int => 1_700_000_000);
$session->set('auth.user_id', '42');

$runBench('auth_gate_allows', 'auth', 'Gate::allows with permission check + ability callback', static function () use ($gate, $user): void {
    $gate->allows($user, 'posts.read');
    $gate->allows($user, 'posts.edit', 1);
});

$runBench('auth_session_guard_authenticate', 'auth', 'SessionGuard::authenticate from Session attribute + provider lookup', static function () use ($sessionGuard, $session, $provider): void {
    $session->set('auth.user_id', '42');
    $request = new ServerRequest('GET', new Uri('/'), [], '', '1.1', ['session' => $session]);
    $request = $request->withAttribute(Session::class, $session);
    $sessionGuard->authenticate($request);
});
