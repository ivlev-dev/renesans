<?php

declare(strict_types=1);

use Renesans\Auth\AuthManager;
use Renesans\Auth\GenericUser;
use Renesans\Auth\InMemoryUserProvider;
use Renesans\Auth\PasswordAuthenticator;
use Renesans\Auth\SessionGuard;
use Renesans\Cookie\CookieJar;
use Renesans\Http\Message\ServerRequest;
use Renesans\Password\PasswordHasher;
use Renesans\Password\PasswordHasherOptions;
use Renesans\Session\InMemorySessionStore;
use Renesans\Session\Session;
use Renesans\Session\SessionManager;
use Renesans\Session\SessionOptions;
use Renesans\TwoFactor\Base32;
use Renesans\TwoFactor\Hotp;
use Renesans\TwoFactor\InMemoryRecoveryCodeStore;
use Renesans\TwoFactor\InMemoryTimeStepStore;
use Renesans\TwoFactor\InMemoryTwoFactorStore;
use Renesans\TwoFactor\RecoveryCodeManager;
use Renesans\TwoFactor\RecoveryCodeOptions;
use Renesans\TwoFactor\TimeStepStoreInterface;
use Renesans\TwoFactor\Totp;
use Renesans\TwoFactor\TotpAlgorithm;
use Renesans\TwoFactor\TotpManager;
use Renesans\TwoFactor\TwoFactorChallengeManager;
use Renesans\TwoFactor\TwoFactorLoginService;
use Renesans\TwoFactor\TwoFactorManager;
use Renesans\TwoFactor\TwoFactorOptions;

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

$secret = '12345678901234567890';
$totp = new Totp(TotpAlgorithm::Sha1, 6, 30);
$totpCode = $totp->codeAt($secret, 1_700_000_000);
$totpEight = new Totp(TotpAlgorithm::Sha1, 8, 30);
$totpEightCode = $totpEight->codeAt($secret, 1_111_111_109);

$runBench('two_factor_base32_encode', 'two-factor', 'Base32::encode 20-byte secret', static function () use ($secret): void {
    Base32::encode($secret);
});

$encodedSecret = Base32::encode($secret);
$runBench('two_factor_base32_decode', 'two-factor', 'Base32::decode 32-char secret', static function () use ($encodedSecret): void {
    Base32::decode($encodedSecret);
});

$runBench('two_factor_base32_decode_normalized', 'two-factor', 'Base32::decode lowercase padded with whitespace', static function (): void {
    Base32::decode("  mzxw6y\ttboi======  ");
});

$hotp = new Hotp();
$hotpCode = $hotp->code($secret, 5);
$runBench('two_factor_hotp_code', 'two-factor', 'HOTP SHA1 6-digit code', static function () use ($hotp, $secret): void {
    $hotp->code($secret, 5);
});

$runBench('two_factor_hotp_verify', 'two-factor', 'HOTP verify window=1 around counter 5', static function () use ($hotp, $secret, $hotpCode): void {
    $hotp->verify($secret, $hotpCode, 4, 1);
});

$runBench('two_factor_totp_code_at', 'two-factor', 'TOTP SHA1 6-digit codeAt fixed timestamp', static function () use ($totp, $secret): void {
    $totp->codeAt($secret, 1_700_000_000);
});

$runBench('two_factor_totp_verify', 'two-factor', 'TOTP SHA1 6-digit verify window=1', static function () use ($totp, $secret, $totpCode): void {
    $totp->verify($secret, $totpCode, 1_700_000_000, 1);
});

$runBench('two_factor_totp_verify_8_digits', 'two-factor', 'TOTP SHA1 8-digit verify window=1 with whitespace', static function () use ($totpEight, $secret, $totpEightCode): void {
    $totpEight->verify($secret, substr($totpEightCode, 0, 4) . ' ' . substr($totpEightCode, 4), 1_111_111_109, 1);
});

$totpManager = new TotpManager(new Totp(TotpAlgorithm::Sha1, 6, 30), new InMemoryTimeStepStore());
$runBench('two_factor_totp_provisioning_uri', 'two-factor', 'provisioningUri SHA1 6/30 default parameters', static function () use ($totpManager, $secret): void {
    $totpManager->provisioningUri('Renesans Security', 'alice@example.com', $secret);
});

$hasher = new PasswordHasher(new PasswordHasherOptions(
    memoryCost: 1024,
    timeCost: 1,
    threads: 1,
    bcryptCost: 4,
));
$recoveryOptions = new RecoveryCodeOptions(count: 4, length: 10, segments: 2);
$recoveryManager = new RecoveryCodeManager($hasher, $recoveryOptions);
$recoveryResult = $recoveryManager->generate();
$recoveryPlain = $recoveryResult->plainCodes[2];
$recoveryHashes = $recoveryResult->hashedCodes;

$runBench('two_factor_recovery_generate', 'two-factor', 'generate 4 codes, low-cost Argon2id (1024 KiB, time=1) dominates', static function () use ($recoveryManager): void {
    $recoveryManager->generate();
});

$runBench('two_factor_recovery_verify', 'two-factor', 'verify 1 of 4 hashes, low-cost Argon2id dominates', static function () use ($recoveryManager, $recoveryPlain, $recoveryHashes): void {
    $recoveryManager->verify($recoveryPlain, $recoveryHashes);
});

$runBench('two_factor_recovery_consume', 'two-factor', 'verifyAndConsume 1 of 4 hashes, low-cost Argon2id dominates', static function () use ($recoveryManager, $recoveryPlain, $recoveryHashes, &$recoveryIndex): void {
    $recoveryManager->verifyAndConsume($recoveryPlain, $recoveryHashes, $recoveryIndex);
});

$now = 1_700_000_000;
$clock = static function () use (&$now): int {
    return $now;
};
$options = new TwoFactorOptions(clock: $clock, recoveryCount: 2);
$store = new InMemoryTwoFactorStore();
$store->storeSecret('user-1', $secret);
$store->enable('user-1');
$recoveryStore = new InMemoryRecoveryCodeStore($recoveryManager);
$recoveryStore->store('user-1', [$hasher->hash('ABCDE')]);
$acceptingTimeSteps = new class () implements TimeStepStoreInterface {
    public function reserve(string $key, int $step, int $expiresAt): bool
    {
        return true;
    }

    public function cleanup(int $now): int
    {
        return 0;
    }
};
$manager = new TwoFactorManager(
    $options,
    $store,
    $recoveryStore,
    new TotpManager($totp, $acceptingTimeSteps, $clock, 1),
    $recoveryManager,
);
$managerCode = $totp->codeAt($secret, $now);

$runBench('two_factor_manager_verify_totp', 'two-factor', 'TwoFactorManager::verify with TOTP code, accepting replay store', static function () use ($manager, $managerCode): void {
    $manager->verify('user-1', $managerCode);
});

$runBench('two_factor_manager_verify_recovery', 'two-factor', 'TwoFactorManager::verify recovery branch, reset hash then consume', static function () use ($manager, $recoveryStore, $hasher): void {
    $recoveryStore->store('user-1', [$hasher->hash('ABCDE')]);
    $manager->verify('user-1', 'abcde');
});

$runBench('two_factor_manager_verify_totp_direct', 'two-factor', 'TwoFactorManager::verifyTotp, accepting replay store', static function () use ($manager, $managerCode): void {
    $manager->verifyTotp('user-1', $managerCode);
});

$runBench('two_factor_manager_verify_recovery_direct', 'two-factor', 'TwoFactorManager::verifyRecoveryCode, reset hash then consume', static function () use ($manager, $recoveryStore, $hasher): void {
    $recoveryStore->store('user-1', [$hasher->hash('ABCDE')]);
    $manager->verifyRecoveryCode('user-1', 'ABCDE');
});

$runBench('two_factor_manager_enroll', 'two-factor', 'beginEnrollment with 2 recovery codes, low-cost Argon2id dominates', static function () use ($manager): void {
    $manager->beginEnrollment('user-enroll', 'alice@example.com');
});

$pendingSecret = $totp->generateSecret();
$pendingHashes = [str_repeat('h', 32)];
$confirmCounter = 0;
$confirmStore = new InMemoryTwoFactorStore();
$confirmRecovery = new InMemoryRecoveryCodeStore($recoveryManager);
$confirmTimeSteps = new InMemoryTimeStepStore($clock);
$confirmManager = new TwoFactorManager(
    $options,
    $confirmStore,
    $confirmRecovery,
    new TotpManager(new Totp(clock: $clock), $confirmTimeSteps, $clock, 1),
    $recoveryManager,
);

$runBench('two_factor_manager_confirm', 'two-factor', 'confirmEnrollment with prepared pending secret/codes', static function () use ($confirmManager, $confirmStore, $pendingSecret, $pendingHashes, $totp, $now, &$confirmCounter): void {
    $confirmCounter++;
    $userId = 'user-' . $confirmCounter;
    $confirmStore->storePendingSecret($userId, $pendingSecret);
    $confirmStore->storePendingRecoveryCodes($userId, $pendingHashes);
    $confirmManager->confirmEnrollment($userId, $totp->code($pendingSecret, $now));
});

$challengeRequest = new ServerRequest('GET', 'https://example.com/');
$challengeSession = new Session('session-0123456789', [], clock: $clock);
$challengeRequest = $challengeRequest
    ->withAttribute(Session::class, $challengeSession)
    ->withAttribute(CookieJar::class, new CookieJar());
$challenges = new TwoFactorChallengeManager($options);

$runBench('two_factor_challenge_begin_current', 'two-factor', 'TwoFactorChallengeManager begin + current via Session store', static function () use ($challenges, $challengeRequest): void {
    $challenges->begin($challengeRequest, 'user-1');
    $challenges->current($challengeRequest);
});

$runBench('two_factor_challenge_record_failure', 'two-factor', 'TwoFactorChallengeManager begin + recordFailure via Session store', static function () use ($challenges, $challengeRequest): void {
    $challenges->begin($challengeRequest, 'user-1');
    $challenges->recordFailure($challengeRequest);
});

$loginNow = 1_000_000;
$loginClock = static function () use (&$loginNow): int {
    return $loginNow;
};
$loginOptions = new TwoFactorOptions(clock: $loginClock, recoveryCount: 2);
$loginStore = new InMemoryTwoFactorStore();
$loginSecret = $totp->generateSecret();
$loginStore->storeSecret('user-1', $loginSecret);
$loginStore->enable('user-1');
$loginRecovery = new InMemoryRecoveryCodeStore($recoveryManager);
$loginTotp = new TotpManager(
    new Totp(TotpAlgorithm::Sha1, 6, 30, $loginClock),
    new InMemoryTimeStepStore($loginClock),
    $loginClock,
    1,
);
$loginTwoFactor = new TwoFactorManager(
    $loginOptions,
    $loginStore,
    $loginRecovery,
    $loginTotp,
    $recoveryManager,
);
$loginChallenges = new TwoFactorChallengeManager($loginOptions);
$loginService = new TwoFactorLoginService($loginTwoFactor, $loginChallenges);
$provider = new InMemoryUserProvider();
$user = new GenericUser('user-1', $hasher->hash('Secret123'), ['user'], [], ['email' => 'alice@example.com']);
$provider->add($user, ['email' => 'alice@example.com']);
$auth = new AuthManager(
    new SessionGuard($provider),
    new PasswordAuthenticator($provider, $hasher),
);
$sessionManager = new SessionManager(
    new InMemorySessionStore($loginClock),
    new SessionOptions(secure: false, gcProbability: 0),
    $loginClock,
);
$baseRequest = new ServerRequest('GET', 'https://example.com/');

$runBench('two_factor_login_start_verify', 'two-factor', 'start + verifyCode with real AuthManager/InMemoryUserProvider/SessionManager, advancing step', static function () use ($loginService, $sessionManager, $baseRequest, $user, $auth, $provider, $loginTotp, $loginSecret, &$loginNow): void {
    $loginNow += 30;
    $session = $sessionManager->start($baseRequest);
    $request = $baseRequest
        ->withAttribute(Session::class, $session)
        ->withAttribute(CookieJar::class, new CookieJar());
    $loginService->start($request, $user);
    $loginService->verifyCode($request, $loginTotp->code($loginSecret, $loginNow), $auth, $provider);
});

$timeStepNow = 1000;
$timeStepClock = static function () use (&$timeStepNow): int {
    return $timeStepNow;
};
$timeStepStore = new InMemoryTimeStepStore($timeStepClock);
$timeStepIndex = 0;

$runBench('two_factor_timestep_reserve_cleanup', 'two-factor', 'reserve cyclic key/step then cleanup on InMemoryTimeStepStore', static function () use ($timeStepStore, &$timeStepNow, &$timeStepIndex): void {
    $timeStepIndex++;
    $timeStepNow++;
    $key = 'user-' . ($timeStepIndex % 32);
    $step = intdiv($timeStepIndex, 32) + 1;
    $timeStepStore->reserve($key, $step, $timeStepNow + 10);
    $timeStepStore->cleanup($timeStepNow);
});
