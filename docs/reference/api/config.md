# Пакет `renesans/config`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\Config`, `Renesans\Config\Exception`. Публичных типов: 6.

## `Renesans\Config\Config`

**final class** · namespace `Renesans\Config`

**Methods**

- `public function __construct(array $values = [], array $includedFiles = [])`
- `public function all(): array`
- `public static function fromArray(array $values): Renesans\Config\Config`
- `public static function fromDirectory(string $directory, ?Renesans\Config\Env $env = null): Renesans\Config\Config`
- `public static function fromFile(string $path, ?Renesans\Config\Env $env = null): Renesans\Config\Config`
- `public function get(string $key, mixed $default = null): mixed`
- `public function has(string $key): bool`
- `public function includedFiles(): array`
- `public function set(string $key, mixed $value): void`
- `public function with(string $key, mixed $value): Renesans\Config\Config`

## `Renesans\Config\ConfigCache`

**final class** · namespace `Renesans\Config`

Compiles the effective configuration into a non-executable JSON data file that can be loaded without parsing every config/\*.php file again. The cache is never included/required as PHP: it is read with file\_get\_contents(), decoded as JSON and the payload is unserialized with allowed\_classes=false. Files not owned by the current user or accessible by group/others (must be 0600) are rejected. Owner verification requires ext-posix (posix\_geteuid). On platforms without it the cache is disabled fail-closed (write/load throw ConfigException, isFresh() is false, loadIfFresh() is null) unless the caller explicitly enables the weaker getmyuid() fallback via allowInsecureMissingPosixFallback(true).

**Methods**

- `public static function allowInsecureMissingPosixFallback(bool $allow = true): void` — Explicit, unsafe development opt-in for platforms without ext-posix. When enabled, owner verification falls back to getmyuid() together with POSIX mode bits from lstat(), which is weaker than posix\_geteuid() (and on non-POSIX filesystems mode bits may be synthesized). Keep disabled in production; install ext-posix or disable the config cache instead.
- `public static function clear(string $cachePath): bool` — Removes the cache file. Returns true when a file was actually deleted.
- `public static function collectSources(string $configDirectory, ?string $envFile = null, ?Renesans\Config\Env $env = null, array $extraEnvKeys = [], array $includedFiles = [], ?bool $forceEnvAll = null): array`
- `public static function compile(string $configDirectory, ?Renesans\Config\Env $env, string $cachePath, ?string $envFile = null): array` — Compiles the configuration directory and writes the cache file.
- `public static function defaultPath(string $basePath): string`
- `public static function exists(string $cachePath): bool`
- `public static function isFresh(string $cachePath, string $configDirectory, ?string $envFile = null, ?Renesans\Config\Env $env = null): bool`
- `public static function load(string $cachePath): Renesans\Config\Config`
- `public static function loadIfFresh(string $cachePath, string $configDirectory, ?string $envFile = null, ?Renesans\Config\Env $env = null): ?Renesans\Config\Config` — Loads the cache only when every config/\*.php source still matches the compiled state.
- `public static function store(Renesans\Config\Config $config, string $cachePath, ?array $sources = null): void`
- `public static function storeCompiled(Renesans\Config\Config $config, string $cachePath, string $configDirectory, ?string $envFile = null, ?Renesans\Config\Env $env = null): void`

## `Renesans\Config\Dotenv`

**final class** · namespace `Renesans\Config`

**Methods**

- `public static function parse(string $contents): array`
- `public static function parseFile(string $path): array`

## `Renesans\Config\Env`

**final class** · namespace `Renesans\Config`

**Methods**

- `public function __construct(array $values = [])`
- `public function accessedAll(): bool`
- `public function accessedKeys(): array`
- `public function all(): array`
- `public function applyToProcess(): void`
- `public function beginAccessTracking(): void`
- `public function bool(string $name, bool $default = false): bool`
- `public function endAccessTracking(): void`
- `public function float(string $name, float $default = 0.0): float`
- `public static function fromGlobals(): Renesans\Config\Env`
- `public function get(string $name, ?string $default = null): ?string`
- `public function has(string $name): bool`
- `public function int(string $name, int $default = 0): int`
- `public function require(string $name): string`
- `public function snapshot(): array`
- `public function with(array $values, bool $override = false): Renesans\Config\Env`
- `public function withFile(string $path, bool $override = false): Renesans\Config\Env`

## `Renesans\Config\Exception\ConfigException`

**class** · namespace `Renesans\Config\Exception`

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Config\Exception\EnvNotFoundException`

**class** · namespace `Renesans\Config\Exception`

- Наследует: `Renesans\Config\Exception\ConfigException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

