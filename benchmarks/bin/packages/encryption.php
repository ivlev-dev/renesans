<?php

declare(strict_types=1);

use Renesans\Encryption\ArraySecrets;
use Renesans\Encryption\CompositeSecrets;
use Renesans\Encryption\Encrypter;
use Renesans\Encryption\EnvSecrets;
use Renesans\Encryption\JsonFileSecrets;
use Renesans\Encryption\Key;
use Renesans\Encryption\KeyRing;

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

$encrypter = Encrypter::fromSecret('super-secret-value', 'k1');
$stringPlain = 'hello world secret payload';
$binaryPlain = "\x00\x01\x02\xff\xfe binary payload \x7f";
$kbPlain = str_repeat('a', 1024);
$stringPayload = $encrypter->encrypt($stringPlain, 'ctx');
$binaryPayload = $encrypter->encrypt($binaryPlain);
$kbPayload = $encrypter->encrypt($kbPlain, 'tenant-a');

$runBench('encryption_xchacha_encrypt_string', 'encryption', 'Encrypter::encrypt 26-byte string with AAD', static function () use ($encrypter, $stringPlain): void {
    $encrypter->encrypt($stringPlain, 'ctx');
});

$runBench('encryption_xchacha_decrypt_string', 'encryption', 'Encrypter::decrypt precomputed payload string with AAD', static function () use ($encrypter, $stringPayload): void {
    $encrypter->decrypt($stringPayload, 'ctx');
});

$runBench('encryption_xchacha_roundtrip_string', 'encryption', 'Encrypter encrypt + decrypt 26-byte string with AAD', static function () use ($encrypter, $stringPlain): void {
    $encrypter->decrypt($encrypter->encrypt($stringPlain, 'ctx'), 'ctx');
});

$runBench('encryption_xchacha_encrypt_binary', 'encryption', 'Encrypter::encrypt binary payload with NUL and high bytes', static function () use ($encrypter, $binaryPlain): void {
    $encrypter->encrypt($binaryPlain);
});

$runBench('encryption_xchacha_decrypt_binary', 'encryption', 'Encrypter::decrypt precomputed binary payload', static function () use ($encrypter, $binaryPayload): void {
    $encrypter->decrypt($binaryPayload);
});

$runBench('encryption_xchacha_encrypt_1kb', 'encryption', 'Encrypter::encrypt 1024-byte payload with AAD', static function () use ($encrypter, $kbPlain): void {
    $encrypter->encrypt($kbPlain, 'tenant-a');
});

$runBench('encryption_xchacha_decrypt_1kb', 'encryption', 'Encrypter::decrypt precomputed 1024-byte payload with AAD', static function () use ($encrypter, $kbPayload): void {
    $encrypter->decrypt($kbPayload, 'tenant-a');
});

$ring = new KeyRing([
    'k1' => Key::derive('secret-1'),
    'k2' => Key::derive('secret-2'),
    'k3' => Key::derive('secret-3'),
], 'k2');
$ringPayload = $ring->encrypt($stringPlain, 'ctx');

$runBench('encryption_keyring_encrypt', 'encryption', 'KeyRing::encrypt string with current key', static function () use ($ring, $stringPlain): void {
    $ring->encrypt($stringPlain, 'ctx');
});

$runBench('encryption_keyring_decrypt', 'encryption', 'KeyRing::decrypt payload encrypted with non-current key k2', static function () use ($ring, $ringPayload): void {
    $ring->decrypt($ringPayload, 'ctx');
});

$runBench('encryption_keyring_reencrypt', 'encryption', 'KeyRing::reencrypt payload string with AAD', static function () use ($ring, $ringPayload): void {
    $ring->reencrypt($ringPayload, 'ctx');
});

$derivedBytes = Key::derive('secret')->bytes();
$hexKey = bin2hex($derivedBytes);
$base64Key = base64_encode($derivedBytes);

$runBench('encryption_key_derive', 'encryption', 'Key::derive HKDF-SHA256 with salt', static function (): void {
    Key::derive('super-secret-value', 'salt');
});

$runBench('encryption_key_from_hex', 'encryption', 'Key::fromHex 64 hex characters', static function () use ($hexKey): void {
    Key::fromHex($hexKey);
});

$runBench('encryption_key_from_base64', 'encryption', 'Key::fromBase64 standard base64 32-byte key', static function () use ($base64Key): void {
    Key::fromBase64($base64Key);
});

$arraySecrets = new ArraySecrets(['db_password' => 'secret', 'app_key' => 'value']);
$runBench('encryption_secrets_array', 'encryption', 'ArraySecrets::get + has', static function () use ($arraySecrets): void {
    $arraySecrets->get('db_password');
    $arraySecrets->has('app_key');
});

$envName = 'RENESANS_BENCH_SECRET';
putenv($envName . '=benchmark-value');
$_ENV[$envName] = 'benchmark-value';
$envSecrets = new EnvSecrets('RENESANS_BENCH_');
$runBench('encryption_secrets_env', 'encryption', 'EnvSecrets::get with prefix from environment', static function () use ($envSecrets): void {
    $envSecrets->get('SECRET');
});
putenv($envName);

$composite = new CompositeSecrets(new ArraySecrets(['a' => 'first']), new ArraySecrets(['a' => 'second', 'b' => 'second']));
$runBench('encryption_secrets_composite', 'encryption', 'CompositeSecrets::get fallback across two providers', static function () use ($composite): void {
    $composite->get('b');
    $composite->get('missing', 'fallback');
});

$secretsDir = sys_get_temp_dir() . '/renesans-bench-secrets-' . bin2hex(random_bytes(6));
mkdir($secretsDir, 0777, true);
$secretsFile = $secretsDir . '/secrets.json';
file_put_contents($secretsFile, json_encode([
    'plain' => 'value',
    'encrypted' => 'enc:' . $encrypter->encrypt('hidden'),
], JSON_THROW_ON_ERROR));
$jsonSecrets = new JsonFileSecrets($secretsFile, $encrypter, 'enc:');
$jsonSecrets->get('plain');
register_shutdown_function(static function () use ($secretsDir, $secretsFile): void {
    @unlink($secretsFile);
    @rmdir($secretsDir);
});

$runBench('encryption_secrets_json_file_cached', 'encryption', 'JsonFileSecrets::get cached values from loaded JSON file', static function () use ($jsonSecrets): void {
    $jsonSecrets->get('plain');
    $jsonSecrets->get('encrypted');
});

$runBench('encryption_secrets_json_file_reload', 'encryption', 'JsonFileSecrets::get after reload (file read, JSON parse, decrypt enc: value)', static function () use ($jsonSecrets): void {
    $jsonSecrets->reload();
    $jsonSecrets->get('encrypted');
});

$runBench('encryption_encrypter_from_secret', 'encryption', 'Encrypter::fromSecret HKDF derive + kid validation', static function (): void {
    Encrypter::fromSecret('super-secret-value', 'k1');
});
