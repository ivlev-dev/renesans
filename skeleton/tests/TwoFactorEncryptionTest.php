<?php

declare(strict_types=1);

namespace Skeleton\Tests;

use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\AuthStorage\TwoFactor\DatabaseTwoFactorStore;
use Renesans\Database\CoroutineRunner;
use Renesans\TwoFactor\TwoFactorStoreInterface;
use Skeleton\Tests\Support\InteractsWithApp;

final class TwoFactorEncryptionTest extends TestCase
{
    use InteractsWithApp;

    protected function tearDown(): void
    {
        $this->tearDownApp();
    }

    #[Test]
    public function encryptsStoredTotpSecretsWithConfiguredAppKey(): void
    {
        $app = $this->bootApp();
        $store = $app->get(TwoFactorStoreInterface::class);
        self::assertInstanceOf(DatabaseTwoFactorStore::class, $store);

        $secret = "plain-secret-bytes\x00\xff";
        CoroutineRunner::run(static function () use ($store, $secret): void {
            $store->storeSecret('user-1', $secret);
            self::assertSame($secret, $store->getSecret('user-1'));
        });

        $pdo = new PDO('sqlite:' . $this->databasePath);
        $statement = $pdo->prepare('SELECT secret FROM app_two_factor_users WHERE user_id = ?');
        self::assertNotFalse($statement);
        $statement->execute(['user-1']);
        $stored = $statement->fetchColumn();

        self::assertIsString($stored);
        self::assertStringStartsWith('v1:default:', $stored);
        self::assertStringNotContainsString($secret, $stored);
        self::assertStringNotContainsString(base64_encode($secret), $stored);
    }

    #[Test]
    public function failsClosedWhenAppKeyIsMissingOrTooShort(): void
    {
        $app = $this->bootApp(['APP_KEY' => 'too-short']);

        try {
            $app->get(TwoFactorStoreInterface::class);
            self::fail('Expected InvalidArgumentException for short APP_KEY');
        } catch (InvalidArgumentException $error) {
            self::assertStringContainsString('APP_KEY', $error->getMessage());
        }
    }
}
