<?php

declare(strict_types=1);

namespace Renesans\Config\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Config\Env;
use Renesans\Config\Exception\EnvNotFoundException;

final class EnvTest extends TestCase
{
    /**
     * @var array<string, mixed>
     */
    private array $originalEnv = [];

    /**
     * @var array<string, mixed>
     */
    private array $originalServer = [];

    private string $originalPath = '';

    /**
     * @var list<string>
     */
    private array $temporaryPaths = [];

    protected function setUp(): void
    {
        $this->originalEnv = $_ENV;
        $this->originalServer = $_SERVER;
        $this->originalPath = (string) getenv('PATH');
    }

    protected function tearDown(): void
    {
        $this->restoreGlobals();
        $this->restoreGetenv();

        foreach ($this->temporaryPaths as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }

        $this->temporaryPaths = [];
    }

    #[Test]
    public function itNormalizesScalarValuesToStrings(): void
    {
        $env = new Env([
            'STRING' => 'value',
            'INT' => 42,
            'FLOAT' => 1.5,
            'TRUE' => true,
            'FALSE' => false,
            'NULL' => null,
            'ARRAY' => ['nested'],
        ]);

        self::assertSame([
            'STRING' => 'value',
            'INT' => '42',
            'FLOAT' => '1.5',
            'TRUE' => '1',
            'FALSE' => '0',
        ], $env->all());
    }

    #[Test]
    public function itGetsDefaultsAndChecksExistence(): void
    {
        $env = new Env(['APP' => 'renesans', 'EMPTY' => '']);

        self::assertSame('renesans', $env->get('APP'));
        self::assertSame('fallback', $env->get('MISSING', 'fallback'));
        self::assertNull($env->get('MISSING'));
        self::assertSame('', $env->get('EMPTY', 'fallback'));
        self::assertTrue($env->has('APP'));
        self::assertTrue($env->has('EMPTY'));
        self::assertFalse($env->has('MISSING'));
    }

    #[Test]
    public function itRequiresExistingVariable(): void
    {
        $env = new Env(['APP' => 'renesans']);

        self::assertSame('renesans', $env->require('APP'));

        $this->expectException(EnvNotFoundException::class);
        $env->require('MISSING');
    }

    #[Test]
    public function itMergesValuesWithoutOverrideByDefault(): void
    {
        $env = new Env(['A' => 'original', 'B' => 'keep']);
        $merged = $env->with(['A' => 'new', 'C' => 'added']);

        self::assertSame(['A' => 'original', 'B' => 'keep', 'C' => 'added'], $merged->all());
        self::assertSame(['A' => 'original', 'B' => 'keep'], $env->all());
    }

    #[Test]
    public function itMergesValuesWithOverride(): void
    {
        $env = new Env(['A' => 'original', 'B' => 'keep']);
        $merged = $env->with(['A' => 'new', 'C' => 'added'], true);

        self::assertSame(['A' => 'new', 'B' => 'keep', 'C' => 'added'], $merged->all());
    }

    #[Test]
    public function itLoadsDotenvFileWithoutOverride(): void
    {
        $path = $this->createEnvFile("A=new\nB=from-file\n");

        $env = new Env(['A' => 'existing']);
        $loaded = $env->withFile($path);

        self::assertSame(['A' => 'existing', 'B' => 'from-file'], $loaded->all());
        self::assertSame(['A' => 'existing'], $env->all());
    }

    #[Test]
    public function itLoadsDotenvFileWithOverride(): void
    {
        $path = $this->createEnvFile("A=new\nB=from-file\n");

        $env = new Env(['A' => 'existing']);
        $loaded = $env->withFile($path, true);

        self::assertSame(['A' => 'new', 'B' => 'from-file'], $loaded->all());
    }

    #[Test]
    public function itThrowsWhenDotenvFileMissing(): void
    {
        $this->expectException(EnvNotFoundException::class);
        (new Env())->withFile(sys_get_temp_dir() . '/renesans-missing-' . bin2hex(random_bytes(8)) . '.env');
    }

    #[Test]
    public function itParsesBooleans(): void
    {
        $env = new Env([
            'TRUE' => 'true',
            'TRUE_UPPER' => 'TRUE',
            'ONE' => '1',
            'YES' => 'Yes',
            'ON' => 'on',
            'FALSE' => 'false',
            'ZERO' => '0',
            'NO' => 'NO',
            'OFF' => 'Off',
            'EMPTY' => '',
            'INVALID' => 'maybe',
        ]);

        self::assertTrue($env->bool('TRUE'));
        self::assertTrue($env->bool('TRUE_UPPER'));
        self::assertTrue($env->bool('ONE'));
        self::assertTrue($env->bool('YES'));
        self::assertTrue($env->bool('ON'));
        self::assertFalse($env->bool('FALSE', true));
        self::assertFalse($env->bool('ZERO', true));
        self::assertFalse($env->bool('NO', true));
        self::assertFalse($env->bool('OFF', true));
        self::assertFalse($env->bool('EMPTY', false));
        self::assertFalse($env->bool('INVALID', false));
        self::assertTrue($env->bool('MISSING', true));
    }

    #[Test]
    public function itParsesIntegers(): void
    {
        $env = new Env([
            'INT' => '42',
            'NEGATIVE' => '-7',
            'PLUS' => '+3',
            'ZERO' => '0',
            'FLOAT' => '1.5',
            'TEXT' => 'abc',
            'EMPTY' => '',
            'OVERFLOW' => '999999999999999999999999999999',
        ]);

        self::assertSame(42, $env->int('INT'));
        self::assertSame(-7, $env->int('NEGATIVE'));
        self::assertSame(3, $env->int('PLUS'));
        self::assertSame(0, $env->int('ZERO'));
        self::assertSame(9, $env->int('FLOAT', 9));
        self::assertSame(9, $env->int('TEXT', 9));
        self::assertSame(9, $env->int('EMPTY', 9));
        self::assertSame(9, $env->int('OVERFLOW', 9));
        self::assertSame(5, $env->int('MISSING', 5));
    }

    #[Test]
    public function itParsesFloats(): void
    {
        $env = new Env([
            'FLOAT' => '1.5',
            'INT' => '42',
            'NEGATIVE' => '-0.25',
            'EXPONENT' => '1e3',
            'TEXT' => 'abc',
            'EMPTY' => '',
        ]);

        self::assertSame(1.5, $env->float('FLOAT'));
        self::assertSame(42.0, $env->float('INT'));
        self::assertSame(-0.25, $env->float('NEGATIVE'));
        self::assertSame(1000.0, $env->float('EXPONENT'));
        self::assertSame(2.5, $env->float('TEXT', 2.5));
        self::assertSame(2.5, $env->float('EMPTY', 2.5));
        self::assertSame(3.5, $env->float('MISSING', 3.5));
    }

    #[Test]
    public function itReadsFromGlobalsWithEnvPriority(): void
    {
        $prefix = 'RENESANS_TEST_' . bin2hex(random_bytes(4)) . '_';
        $onlyServer = $prefix . 'SERVER_ONLY';
        $onlyEnv = $prefix . 'ENV_ONLY';
        $both = $prefix . 'BOTH';
        $fromGetenv = $prefix . 'GETENV_ONLY';

        $_SERVER[$onlyServer] = 'server';
        $_SERVER[$both] = 'server-value';
        $_ENV[$onlyEnv] = 'env';
        $_ENV[$both] = 'env-value';
        $_ENV[$prefix . 'ARRAY'] = ['not', 'scalar'];
        $_SERVER[$prefix . 'ARRAY'] = ['not', 'scalar'];
        putenv($fromGetenv . '=getenv-value');

        try {
            $env = Env::fromGlobals();

            self::assertSame('server', $env->get($onlyServer));
            self::assertSame('env', $env->get($onlyEnv));
            self::assertSame('env-value', $env->get($both));
            self::assertSame('getenv-value', $env->get($fromGetenv));
            self::assertFalse($env->has($prefix . 'ARRAY'));
        } finally {
            unset($_ENV[$onlyEnv], $_ENV[$both], $_ENV[$prefix . 'ARRAY']);
            unset($_SERVER[$onlyServer], $_SERVER[$both], $_SERVER[$prefix . 'ARRAY']);
            putenv($fromGetenv);
        }
    }

    #[Test]
    public function itAppliesValuesToProcess(): void
    {
        $prefix = 'RENESANS_APPLY_' . bin2hex(random_bytes(4)) . '_';
        $key = $prefix . 'KEY';
        $empty = $prefix . 'EMPTY';

        $env = new Env([$key => 'value', $empty => '']);

        try {
            $env->applyToProcess();

            self::assertSame('value', $_ENV[$key]);
            self::assertSame('value', $_SERVER[$key]);
            self::assertSame('value', getenv($key));

            self::assertSame('', $_ENV[$empty]);
            self::assertSame('', $_SERVER[$empty]);
            self::assertSame('', getenv($empty));
            self::assertNotFalse(getenv($empty));
        } finally {
            unset($_ENV[$key], $_ENV[$empty], $_SERVER[$key], $_SERVER[$empty]);
            putenv($key);
            putenv($empty);
        }
    }

    private function createEnvFile(string $contents): string
    {
        $path = sys_get_temp_dir() . '/renesans-env-' . bin2hex(random_bytes(8)) . '.env';
        file_put_contents($path, $contents);
        $this->temporaryPaths[] = $path;

        return $path;
    }

    private function restoreGlobals(): void
    {
        $_ENV = $this->originalEnv;
        $_SERVER = $this->originalServer;
    }

    private function restoreGetenv(): void
    {
        $current = getenv();

        if (!is_array($current)) {
            return;
        }

        foreach ($current as $name => $value) {
            if (!array_key_exists($name, $this->originalEnv)
                && !array_key_exists($name, $this->originalServer)
                && $name !== 'PATH') {
                putenv((string) $name);
            }
        }

        putenv('PATH=' . $this->originalPath);
    }
}
