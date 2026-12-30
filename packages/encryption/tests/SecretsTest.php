<?php

declare(strict_types=1);

namespace Renesans\Encryption\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Encryption\ArraySecrets;
use Renesans\Encryption\CachedSecrets;
use Renesans\Encryption\CompositeSecrets;
use Renesans\Encryption\Encrypter;
use Renesans\Encryption\DecryptionException;
use Renesans\Encryption\EnvSecrets;
use Renesans\Encryption\JsonFileSecrets;
use Renesans\Encryption\SecretsException;
use Renesans\Encryption\SecretsInterface;

final class SecretsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/renesans-secrets-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->dir)) {
            foreach (glob($this->dir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->dir);
        }
    }

    #[Test]
    public function itReadsArraySecrets(): void
    {
        $secrets = new ArraySecrets(['a' => 'one']);
        self::assertSame('one', $secrets->get('a'));
        self::assertNull($secrets->get('b'));
        self::assertSame('fallback', $secrets->get('b', 'fallback'));
        self::assertTrue($secrets->has('a'));
        self::assertFalse($secrets->has('b'));
    }

    #[Test]
    public function itReadsEnvironmentSecretsWithPrefix(): void
    {
        $name = 'RENESANS_TEST_SECRET_' . bin2hex(random_bytes(4));
        $envName = 'APP_' . $name;
        putenv($envName . '=env-value');
        $_ENV[$envName] = 'env-value';
        $secrets = new EnvSecrets('APP_');

        try {
            self::assertSame('env-value', $secrets->get($name));
            self::assertTrue($secrets->has($name));
            self::assertSame('default', $secrets->get('missing', 'default'));
            self::assertNull($secrets->get('missing'));
            self::assertFalse($secrets->has('missing'));
        } finally {
            putenv($envName);
            unset($_ENV[$envName]);
        }
    }

    #[Test]
    public function itTreatsEmptyEnvironmentValueAsPresent(): void
    {
        $name = 'RENESANS_TEST_EMPTY_' . bin2hex(random_bytes(4));
        putenv($name . '=');
        unset($_ENV[$name]);
        $secrets = new EnvSecrets();

        try {
            self::assertSame('', $secrets->get($name, 'fallback'));
            self::assertTrue($secrets->has($name));
        } finally {
            putenv($name);
        }
    }

    #[Test]
    public function itFallsBackToEnvSuperglobal(): void
    {
        $name = 'RENESANS_TEST_SUPERGLOBAL_' . bin2hex(random_bytes(4));
        putenv($name);
        $_ENV[$name] = 'from-env';

        try {
            $secrets = new EnvSecrets();
            self::assertSame('from-env', $secrets->get($name));
        } finally {
            unset($_ENV[$name]);
        }
    }

    #[Test]
    public function itComposesAndCachesSecrets(): void
    {
        $first = new ArraySecrets(['a' => 'first', 'empty' => '']);
        $second = new ArraySecrets(['a' => 'second', 'b' => 'second']);
        $composite = new CompositeSecrets($first, $second);

        self::assertSame('first', $composite->get('a'));
        self::assertSame('', $composite->get('empty'));
        self::assertSame('second', $composite->get('b'));
        self::assertSame('fallback', $composite->get('missing', 'fallback'));
        self::assertTrue($composite->has('a'));
        self::assertTrue($composite->has('b'));
        self::assertFalse($composite->has('missing'));

        $calls = 0;
        $inner = new class ($calls) implements SecretsInterface {
            public function __construct(private int &$calls)
            {
            }

            public function get(string $name, ?string $default = null): ?string
            {
                $this->calls++;

                return $name === 'x' ? 'value' : $default;
            }

            public function has(string $name): bool
            {
                return $this->get($name) !== null;
            }
        };
        $cached = new CachedSecrets($inner);
        $firstCached = $cached->get('x');
        self::assertSame('value', $firstCached);
        $secondCached = $cached->get('x');
        self::assertSame($firstCached, $secondCached);
        self::assertTrue($cached->has('x'));
        self::assertSame(1, $calls);
        self::assertFalse($cached->has('y'));
        $cached->clear();
        self::assertTrue($cached->has('x'));
        self::assertSame(3, $calls);
    }

    #[Test]
    public function itReadsJsonFileWithPlainAndEncryptedValues(): void
    {
        $encrypter = Encrypter::fromSecret('file-secret', 'file');
        $path = $this->dir . '/secrets.json';
        file_put_contents($path, json_encode([
            'plain' => 'value',
            'encrypted' => 'enc:' . $encrypter->encrypt('hidden'),
        ], JSON_THROW_ON_ERROR));

        $secrets = new JsonFileSecrets($path, $encrypter, 'enc:');

        self::assertSame('value', $secrets->get('plain'));
        self::assertSame('hidden', $secrets->get('encrypted'));
        self::assertTrue($secrets->has('encrypted'));
        self::assertSame('default', $secrets->get('missing', 'default'));

        file_put_contents($path, json_encode(['reloaded' => 'yes'], JSON_THROW_ON_ERROR));
        self::assertSame('value', $secrets->get('plain'));
        $secrets->reload();
        self::assertSame('yes', $secrets->get('reloaded'));
        self::assertNull($secrets->get('plain'));
    }

    #[Test]
    public function itRejectsInvalidJsonSecretsFiles(): void
    {
        $cases = [
            'missing' => null,
            'invalid-json' => '{bad',
            'scalar' => '"value"',
            'non-string' => '{"a": 123}',
        ];

        foreach ($cases as $name => $contents) {
            $path = $this->dir . '/' . $name . '.json';
            if ($contents !== null) {
                file_put_contents($path, $contents);
            }
            try {
                (new JsonFileSecrets($path))->get('a');
                self::fail('Expected failure for ' . $name);
            } catch (SecretsException) {
                self::addToAssertionCount(1);
            }
        }

        $path = $this->dir . '/encrypted.json';
        file_put_contents($path, json_encode(['a' => 'enc:payload'], JSON_THROW_ON_ERROR));
        $this->expectException(SecretsException::class);
        (new JsonFileSecrets($path))->get('a');
    }

    #[Test]
    public function itWrapsDecryptionFailuresInSecretsException(): void
    {
        $encrypter = Encrypter::fromSecret('file-secret', 'file');
        $wrong = Encrypter::fromSecret('other-secret', 'file');
        $path = $this->dir . '/wrong-key.json';
        file_put_contents($path, json_encode([
            'secret' => 'enc:' . $encrypter->encrypt('hidden'),
        ], JSON_THROW_ON_ERROR));

        try {
            (new JsonFileSecrets($path, $wrong, 'enc:'))->get('secret');
            self::fail('Expected SecretsException');
        } catch (SecretsException $error) {
            self::assertInstanceOf(DecryptionException::class, $error->getPrevious());
            self::assertStringContainsString('secret', $error->getMessage());
        }
    }

    #[Test]
    public function itRejectsSymlinkedSecretsFile(): void
    {
        $target = $this->dir . '/target.json';
        $link = $this->dir . '/link.json';
        file_put_contents($target, '{"a":"value"}');
        symlink($target, $link);

        $this->expectException(SecretsException::class);
        (new JsonFileSecrets($link))->get('a');
    }
}
