<?php

declare(strict_types=1);

namespace Renesans\Config;

use Closure;
use Renesans\Config\Exception\ConfigException;
use Throwable;

/**
 * Compiles the effective configuration into a non-executable JSON data file
 * that can be loaded without parsing every config/*.php file again.
 *
 * The cache is never included/required as PHP: it is read with
 * file_get_contents(), decoded as JSON and the payload is unserialized with
 * allowed_classes=false. Files not owned by the current user or accessible by
 * group/others (must be 0600) are rejected.
 *
 * Owner verification requires ext-posix (posix_geteuid). On platforms without
 * it the cache is disabled fail-closed (write/load throw ConfigException,
 * isFresh() is false, loadIfFresh() is null) unless the caller explicitly
 * enables the weaker getmyuid() fallback via
 * allowInsecureMissingPosixFallback(true).
 */
final class ConfigCache
{
    private const FORMAT_VERSION = 2;

    private const ENV_KEY_PREFIXES = [
        'APP_',
        'RENESANS_',
        'DB_',
        'MAIL_',
        'CACHE_',
        'QUEUE_',
        'LOG_',
        'SESSION_',
        'AUTH_',
        'REDIS_',
        'WEBAUTHN_',
        'MIGRATIONS_',
        'RATE_LIMIT_',
    ];

    private static bool $allowInsecureMissingPosixFallback = false;

    /**
     * Explicit, unsafe development opt-in for platforms without ext-posix.
     *
     * When enabled, owner verification falls back to getmyuid() together with
     * POSIX mode bits from lstat(), which is weaker than posix_geteuid() (and
     * on non-POSIX filesystems mode bits may be synthesized). Keep disabled in
     * production; install ext-posix or disable the config cache instead.
     */
    public static function allowInsecureMissingPosixFallback(bool $allow = true): void
    {
        self::$allowInsecureMissingPosixFallback = $allow;
    }

    public static function defaultPath(string $basePath): string
    {
        return rtrim($basePath, '/\\') . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'config.json';
    }

    /**
     * Compiles the configuration directory and writes the cache file.
     *
     * @return array<string, string> Hashes of source config files at compile time.
     */
    public static function compile(
        string $configDirectory,
        ?Env $env,
        string $cachePath,
        ?string $envFile = null,
    ): array {
        $config = Config::fromDirectory($configDirectory, $env);
        $sources = self::collectSources(
            $configDirectory,
            $envFile,
            $env,
            $env?->accessedKeys() ?? [],
            $config->includedFiles(),
            $env?->accessedAll() ?? false,
        );
        self::store($config, $cachePath, $sources);

        return $sources;
    }

    /**
     * @param array<string, string>|null $sources Source hashes used to validate cache freshness.
     */
    public static function store(Config $config, string $cachePath, ?array $sources = null): void
    {
        $values = $config->all();
        self::assertExportable($values);

        try {
            $serialized = serialize($values);
        } catch (Throwable $error) {
            throw new ConfigException(
                'Cannot cache configuration: ' . $error->getMessage(),
                0,
                $error,
            );
        }

        $envelope = [
            'format' => self::FORMAT_VERSION,
            'generated_at' => time(),
            'sources' => $sources ?? [],
            'payload' => base64_encode($serialized),
        ];

        try {
            $encoded = json_encode($envelope, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        } catch (Throwable $error) {
            throw new ConfigException(
                'Cannot encode configuration cache: ' . $error->getMessage(),
                0,
                $error,
            );
        }

        self::writeAtomically($cachePath, $encoded);
    }

    /**
     * @param string $configDirectory Directory whose *.php files are compiled when $sources are not provided.
     */
    public static function storeCompiled(
        Config $config,
        string $cachePath,
        string $configDirectory,
        ?string $envFile = null,
        ?Env $env = null,
    ): void {
        $sources = self::collectSources(
            $configDirectory,
            $envFile,
            $env,
            $env?->accessedKeys() ?? [],
            $config->includedFiles(),
            $env?->accessedAll() ?? false,
        );
        self::store($config, $cachePath, $sources);
    }

    public static function load(string $cachePath): Config
    {
        $envelope = self::readEnvelope($cachePath);

        if ($envelope['format'] !== self::FORMAT_VERSION) {
            throw new ConfigException(sprintf(
                'Unsupported configuration cache format in %s (expected %d, got %d).',
                $cachePath,
                self::FORMAT_VERSION,
                $envelope['format'],
            ));
        }

        return self::decode($envelope, $cachePath);
    }

    /**
     * Loads the cache only when every config/*.php source still matches the compiled state.
     */
    public static function loadIfFresh(
        string $cachePath,
        string $configDirectory,
        ?string $envFile = null,
        ?Env $env = null,
    ): ?Config {
        if (!is_file($cachePath) && !is_link($cachePath)) {
            return null;
        }

        try {
            $envelope = self::readEnvelope($cachePath);
        } catch (ConfigException) {
            return null;
        }

        if ($envelope['format'] !== self::FORMAT_VERSION) {
            return null;
        }

        if (!self::envelopeIsFresh($envelope['sources'], $configDirectory, $envFile, $env)) {
            return null;
        }

        return self::decode($envelope, $cachePath);
    }

    public static function isFresh(
        string $cachePath,
        string $configDirectory,
        ?string $envFile = null,
        ?Env $env = null,
    ): bool {
        if (!is_file($cachePath)) {
            return false;
        }

        try {
            $envelope = self::readEnvelope($cachePath);
        } catch (ConfigException) {
            return false;
        }

        return $envelope['format'] === self::FORMAT_VERSION
            && self::envelopeIsFresh($envelope['sources'], $configDirectory, $envFile, $env);
    }

    public static function exists(string $cachePath): bool
    {
        return is_file($cachePath);
    }

    /**
     * Removes the cache file. Returns true when a file was actually deleted.
     */
    public static function clear(string $cachePath): bool
    {
        if (!is_file($cachePath)) {
            return false;
        }

        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        if (!@unlink($cachePath) && is_file($cachePath)) {
            throw new ConfigException(sprintf('Unable to remove configuration cache: %s', $cachePath));
        }

        return true;
    }

    /**
     * @param list<string> $extraEnvKeys
     * @param list<string> $includedFiles
     * @return array<string, string>
     */
    public static function collectSources(
        string $configDirectory,
        ?string $envFile = null,
        ?Env $env = null,
        array $extraEnvKeys = [],
        array $includedFiles = [],
        ?bool $forceEnvAll = null,
    ): array {
        $sources = [];
        $root = rtrim($configDirectory, '/\\');
        $configFiles = [];

        if (is_dir($configDirectory)) {
            $files = glob($root . '/*.php');

            if ($files === false) {
                throw new ConfigException(sprintf('Unable to read configuration directory: %s', $configDirectory));
            }

            sort($files, SORT_STRING);

            foreach ($files as $file) {
                $name = pathinfo($file, PATHINFO_FILENAME);
                $fingerprint = self::fileFingerprint($file);

                if ($fingerprint === false) {
                    throw new ConfigException(sprintf('Unable to hash configuration file: %s', $file));
                }

                $sources[$name] = $fingerprint;
                $configFiles[] = $file;
            }

            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            );
            $nested = [];

            foreach ($iterator as $entry) {
                if (!$entry instanceof \SplFileInfo || !$entry->isFile()) {
                    continue;
                }

                $path = $entry->getPathname();
                $relative = ltrim(substr($path, strlen($root)), '/\\');

                if (!str_contains($relative, DIRECTORY_SEPARATOR) && !str_contains($relative, '/')) {
                    continue;
                }

                if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'php') {
                    continue;
                }

                $nested[] = [$path, str_replace('\\', '/', $relative)];
            }

            usort($nested, static fn (array $left, array $right): int => strcmp($left[1], $right[1]));

            foreach ($nested as [$path, $relative]) {
                $fingerprint = self::fileFingerprint($path);

                if ($fingerprint === false) {
                    throw new ConfigException(sprintf('Unable to hash configuration file: %s', $path));
                }

                $sources['@config:' . $relative] = $fingerprint;
                $configFiles[] = $path;
            }
        }

        $resolvedIncluded = [];

        foreach ($includedFiles as $includedFile) {
            $real = realpath($includedFile);

            if ($real !== false && is_file($real)) {
                $resolvedIncluded[$real] = true;
            }
        }

        foreach (self::discoverIncludedFiles($configFiles, $configDirectory) as $path) {
            $resolvedIncluded[$path] = true;
        }

        $includedPaths = array_keys($resolvedIncluded);
        sort($includedPaths, SORT_STRING);

        foreach ($includedPaths as $path) {
            $fingerprint = self::fileFingerprint($path);

            if ($fingerprint === false) {
                throw new ConfigException(sprintf('Unable to hash included configuration file: %s', $path));
            }

            $sources['@included:' . $path] = $fingerprint;
        }

        $envCandidates = [];

        if ($envFile !== null) {
            $envCandidates[basename($envFile)] = $envFile;
        } else {
            $baseDirectory = dirname($root);
            $envCandidates['.env'] = $baseDirectory . DIRECTORY_SEPARATOR . '.env';
            $envCandidates['.env.local'] = $baseDirectory . DIRECTORY_SEPARATOR . '.env.local';
        }

        foreach ($envCandidates as $name => $file) {
            if (!is_file($file)) {
                continue;
            }

            $fingerprint = self::fileFingerprint($file);

            if ($fingerprint === false) {
                throw new ConfigException(sprintf('Unable to hash environment file: %s', $file));
            }

            $sources[$name] = $fingerprint;
        }

        $referenced = self::collectReferencedEnvKeys(array_values(array_unique(array_merge($configFiles, $includedPaths))));
        $resolvedEnv = self::resolveEnv($env, $configDirectory, $envFile);
        $snapshot = $resolvedEnv->snapshot();
        $usesAll = $forceEnvAll === true || $referenced['all'];
        $relevantKeys = array_values(array_unique(array_merge($extraEnvKeys, $referenced['keys'])));

        foreach (array_keys($snapshot) as $key) {
            if (self::isSignificantEnvKey($key)) {
                $relevantKeys[] = $key;
            }
        }

        if ($usesAll) {
            foreach (array_keys($snapshot) as $key) {
                $relevantKeys[] = $key;
            }
        }

        $relevantKeys = array_values(array_unique($relevantKeys));
        sort($relevantKeys, SORT_STRING);

        $sources['@env_keys'] = implode(',', $relevantKeys);
        $sources['@env_all'] = $usesAll ? '1' : '0';
        $sources['@env'] = hash('sha256', serialize(self::selectEnvValues($snapshot, $relevantKeys, $usesAll)));

        return $sources;
    }

    /**
     * @param array<string, string> $sources
     */
    private static function envelopeIsFresh(
        array $sources,
        string $configDirectory,
        ?string $envFile,
        ?Env $env,
    ): bool {
        $envKeysRaw = $sources['@env_keys'] ?? null;
        $envAllRaw = $sources['@env_all'] ?? null;

        if (
            !is_string($envKeysRaw)
            || !is_string($envAllRaw)
            || ($envAllRaw !== '0' && $envAllRaw !== '1')
        ) {
            return false;
        }

        $storedKeys = $envKeysRaw === '' ? [] : explode(',', $envKeysRaw);
        $includedPaths = [];

        foreach ($sources as $name => $_) {
            if (str_starts_with($name, '@included:')) {
                $includedPaths[] = substr($name, strlen('@included:'));
            }
        }

        return $sources === self::collectSources(
            $configDirectory,
            $envFile,
            $env,
            $storedKeys,
            $includedPaths,
            $envAllRaw === '1',
        );
    }

    private static function resolveEnv(?Env $env, ?string $configDirectory, ?string $envFile): Env
    {
        if ($env !== null) {
            return $env;
        }

        $resolved = Env::fromGlobals();

        if ($envFile !== null) {
            if (is_file($envFile)) {
                $resolved = $resolved->withFile($envFile);
            }

            return $resolved;
        }

        if ($configDirectory !== null) {
            $file = dirname(rtrim($configDirectory, '/\\')) . DIRECTORY_SEPARATOR . '.env';

            if (is_file($file)) {
                $resolved = $resolved->withFile($file);
            }
        }

        return $resolved;
    }

    /**
     * @param array<string, string> $snapshot
     * @param list<string> $relevantKeys
     * @return array<string, string>
     */
    private static function selectEnvValues(array $snapshot, array $relevantKeys, bool $usesAll): array
    {
        if ($usesAll) {
            ksort($snapshot, SORT_STRING);

            return $snapshot;
        }

        $selected = [];

        foreach ($relevantKeys as $key) {
            if (array_key_exists($key, $snapshot)) {
                $selected[$key] = $snapshot[$key];
            }
        }

        ksort($selected, SORT_STRING);

        return $selected;
    }

    private static function isSignificantEnvKey(string $key): bool
    {
        foreach (self::ENV_KEY_PREFIXES as $prefix) {
            if (str_starts_with($key, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $files
     * @return array{keys: list<string>, all: bool}
     */
    private static function collectReferencedEnvKeys(array $files): array
    {
        $keys = [];
        $all = false;

        foreach ($files as $file) {
            $contents = self::quietStringOrFalse(fn (): string|false => file_get_contents($file));

            if ($contents === false) {
                continue;
            }

            $patterns = [
                '/\$env(?:\?)?->(?:get|has|require|bool|int|float)\s*\(\s*[\'"]([A-Za-z_][A-Za-z0-9_]*)[\'"]/',
                '/\bgetenv\s*\(\s*[\'"]([A-Za-z_][A-Za-z0-9_]*)[\'"]/',
                '/\$_(?:ENV|SERVER)\s*\[\s*[\'"]([A-Za-z_][A-Za-z0-9_]*)[\'"]\s*\]/',
            ];

            foreach ($patterns as $pattern) {
                if (preg_match_all($pattern, $contents, $matches) > 0) {
                    foreach ($matches[1] as $key) {
                        $keys[$key] = true;
                    }
                }
            }

            if (preg_match('/\$env(?:\?)?->all\s*\(\s*\)/', $contents) === 1) {
                $all = true;
            }
        }

        $result = array_keys($keys);
        sort($result, SORT_STRING);

        return ['keys' => $result, 'all' => $all];
    }

    /**
     * @param list<string> $files
     * @return list<string>
     */
    private static function discoverIncludedFiles(array $files, string $configDirectory): array
    {
        $root = realpath($configDirectory);
        $queue = array_values(array_unique($files));
        $visited = [];
        $discovered = [];

        while ($queue !== []) {
            $file = array_shift($queue);
            $real = realpath($file);

            if ($real === false || !is_file($real) || isset($visited[$real])) {
                continue;
            }

            $visited[$real] = true;
            $contents = self::quietStringOrFalse(fn (): string|false => file_get_contents($real));

            if ($contents === false) {
                continue;
            }

            if (preg_match_all(
                '/\b(?:require|require_once|include|include_once)\b\s*(?:\(\s*)?([^;]+?)(?:\s*\))?\s*;/i',
                $contents,
                $matches,
            ) > 0) {
                foreach ($matches[1] as $expression) {
                    $resolved = self::resolveIncludeExpression(trim($expression), $real);

                    if ($resolved === null) {
                        continue;
                    }

                    $resolvedReal = realpath($resolved);

                    if ($resolvedReal === false || !is_file($resolvedReal)) {
                        continue;
                    }

                    if ($root !== false && ($resolvedReal === $root || str_starts_with($resolvedReal, $root . DIRECTORY_SEPARATOR))) {
                        $queue[] = $resolvedReal;

                        continue;
                    }

                    if (!isset($visited[$resolvedReal])) {
                        $discovered[$resolvedReal] = true;
                        $queue[] = $resolvedReal;
                    }
                }
            }
        }

        $paths = array_keys($discovered);
        sort($paths, SORT_STRING);

        return $paths;
    }

    private static function resolveIncludeExpression(string $expression, string $file): ?string
    {
        if ($expression === '' || str_contains($expression, '$') || str_contains($expression, '::')) {
            return null;
        }

        $cleaned = $expression;
        $base = null;

        if (preg_match('/dirname\s*\(\s*__DIR__\s*(?:,\s*(\d+)\s*)?\)/i', $cleaned, $match) === 1) {
            $levels = isset($match[1]) ? max(1, (int) $match[1]) : 1;
            $base = dirname($file, max(1, $levels + 1));
            $cleaned = preg_replace('/dirname\s*\(\s*__DIR__\s*(?:,\s*\d+\s*)?\)/i', '', $cleaned) ?? $cleaned;
        } elseif (str_contains($cleaned, '__DIR__')) {
            $base = dirname($file);
            $cleaned = str_replace('__DIR__', '', $cleaned);
        } elseif (str_contains($cleaned, '__FILE__')) {
            return null;
        }

        if (preg_match_all('/(?:\'([^\']*)\'|"([^"]*)")/', $cleaned, $stringMatches, PREG_SET_ORDER) === 0) {
            return null;
        }

        $tokens = [];

        foreach ($stringMatches as $stringMatch) {
            if (isset($stringMatch[2]) && $stringMatch[2] !== '') {
                $tokens[] = $stringMatch[2];
            } else {
                $tokens[] = $stringMatch[1] ?? '';
            }
        }

        $remaining = preg_replace('/\'[^\']*\'|"[^"]*"/', '', $cleaned) ?? $cleaned;

        if (preg_match('/[A-Za-z_$\\\\]/', $remaining) === 1) {
            return null;
        }

        $path = implode('', $tokens);

        return $base !== null ? $base . $path : $path;
    }

    private static function fileFingerprint(string $path): string|false
    {
        $hash = self::quietStringOrFalse(fn (): string|false => hash_file('sha256', $path));

        if ($hash === false) {
            return false;
        }

        $mtime = self::quietIntOrFalse(fn (): int|false => filemtime($path));

        if ($mtime === false) {
            return false;
        }

        return $hash . ':' . $mtime;
    }

    /**
     * @param array<array-key, mixed> $values
     */
    private static function assertExportable(array $values, string $path = ''): void
    {
        foreach ($values as $key => $value) {
            $keyPath = $path === '' ? (string) $key : $path . '.' . (string) $key;

            if ($value instanceof Closure) {
                throw new ConfigException(sprintf(
                    "Cannot cache configuration: value at '%s' is a Closure and cannot be serialized.",
                    $keyPath,
                ));
            }

            if (is_resource($value)) {
                throw new ConfigException(sprintf(
                    "Cannot cache configuration: value at '%s' is a resource and cannot be serialized.",
                    $keyPath,
                ));
            }

            if (is_object($value)) {
                throw new ConfigException(sprintf(
                    "Cannot cache configuration: value at '%s' is an object (%s) and cannot be cached safely.",
                    $keyPath,
                    $value::class,
                ));
            }

            if (is_array($value)) {
                self::assertExportable($value, $keyPath);
            }
        }
    }

    /**
     * @param array<array-key, mixed> $values
     */
    private static function assertNoObjects(
        array $values,
        string $cachePath,
        string $path = '',
        int $depth = 0,
    ): void {
        if ($depth > 128) {
            throw new ConfigException(sprintf(
                'Configuration cache payload is nested too deeply: %s',
                $cachePath,
            ));
        }

        foreach ($values as $key => $value) {
            $keyPath = $path === '' ? (string) $key : $path . '.' . (string) $key;

            if (is_object($value)) {
                throw new ConfigException(sprintf(
                    'Configuration cache payload contains a disallowed object at "%s": %s',
                    $keyPath,
                    $cachePath,
                ));
            }

            if (is_array($value)) {
                self::assertNoObjects($value, $cachePath, $keyPath, $depth + 1);
            }
        }
    }

    /**
     * @return array{format: int, sources: array<string, string>, payload: string}
     */
    private static function readEnvelope(string $cachePath): array
    {
        self::assertNoSymlinkAncestors(dirname($cachePath));

        if (is_link($cachePath)) {
            throw new ConfigException(sprintf('Configuration cache must not be a symbolic link: %s', $cachePath));
        }

        if (!is_file($cachePath)) {
            throw new ConfigException(sprintf('Configuration cache not found: %s', $cachePath));
        }

        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        $stat = @lstat($cachePath);

        if ($stat === false) {
            throw new ConfigException(sprintf('Configuration cache not found: %s', $cachePath));
        }

        self::assertTrustedCacheStat($stat, $cachePath);

        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        $handle = @fopen($cachePath, 'rb');

        if ($handle === false) {
            throw new ConfigException(sprintf('Unable to read configuration cache: %s', $cachePath));
        }

        try {
            $openedStat = \fstat($handle);

            if ($openedStat === false) {
                throw new ConfigException(sprintf('Unable to stat configuration cache: %s', $cachePath));
            }

            self::assertTrustedCacheStat($openedStat, $cachePath);
            $contents = \stream_get_contents($handle);
        } finally {
            \fclose($handle);
        }

        if (!is_string($contents)) {
            throw new ConfigException(sprintf('Unable to read configuration cache: %s', $cachePath));
        }

        try {
            $data = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new ConfigException(
                sprintf('Configuration cache file is corrupted or not JSON: %s', $cachePath),
                0,
                $error,
            );
        }

        if (!is_array($data)) {
            throw new ConfigException(sprintf('Configuration cache must contain a JSON object: %s', $cachePath));
        }

        $format = $data['format'] ?? null;
        $sources = $data['sources'] ?? null;
        $payload = $data['payload'] ?? null;

        if (!is_int($format) || !is_array($sources) || !is_string($payload)) {
            throw new ConfigException(sprintf('Configuration cache file is corrupted: %s', $cachePath));
        }

        $normalizedSources = [];

        foreach ($sources as $name => $hash) {
            if (!is_string($name) || !is_string($hash)) {
                throw new ConfigException(sprintf('Configuration cache file is corrupted: %s', $cachePath));
            }

            $normalizedSources[$name] = $hash;
        }

        return [
            'format' => $format,
            'sources' => $normalizedSources,
            'payload' => $payload,
        ];
    }

    /**
     * @param array{format: int, sources: array<string, string>, payload: string} $envelope
     */
    private static function decode(array $envelope, string $cachePath): Config
    {
        $decoded = base64_decode($envelope['payload'], true);

        if ($decoded === false) {
            throw new ConfigException(sprintf('Configuration cache payload is corrupted: %s', $cachePath));
        }

        // Cached payload may be corrupt or stale; failure is reported via false.
        $values = @unserialize($decoded, ['allowed_classes' => false]);

        if (!is_array($values)) {
            throw new ConfigException(sprintf('Configuration cache payload must contain an array: %s', $cachePath));
        }

        self::assertNoObjects($values, $cachePath);

        return new Config($values);
    }

    private static function writeAtomically(string $cachePath, string $contents): void
    {
        self::assertOutsidePublicRoot($cachePath);
        $directory = dirname($cachePath);
        self::ensurePrivateDirectory($directory);

        $temporary = $cachePath . '.' . bin2hex(random_bytes(6)) . '.tmp';

        try {
            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            $handle = @fopen($temporary, 'xb');

            if ($handle === false) {
                throw new ConfigException(sprintf('Unable to write configuration cache: %s', $cachePath));
            }

            try {
                // Best-effort filesystem access: path/permission race is expected; result checked by caller.
                @chmod($temporary, 0600);

                $written = \fwrite($handle, $contents);

                if ($written === false || $written !== \strlen($contents)) {
                    throw new ConfigException(sprintf('Unable to write configuration cache: %s', $cachePath));
                }

                \fflush($handle);
            } finally {
                \fclose($handle);
            }

            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            @chmod($temporary, 0600);
            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            $tempStat = @lstat($temporary);

            if ($tempStat === false) {
                throw new ConfigException(sprintf('Unable to stat configuration cache: %s', $temporary));
            }

            self::assertTrustedCacheStat($tempStat, $temporary);

            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            if (!@rename($temporary, $cachePath)) {
                throw new ConfigException(sprintf('Unable to move configuration cache into place: %s', $cachePath));
            }

            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            @chmod($cachePath, 0600);
            clearstatcache(true, $cachePath);
            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            $finalStat = @lstat($cachePath);

            if ($finalStat === false) {
                throw new ConfigException(sprintf('Unable to stat configuration cache: %s', $cachePath));
            }

            self::assertTrustedCacheStat($finalStat, $cachePath);
        } finally {
            if (is_file($temporary) || is_link($temporary)) {
                // Best-effort filesystem access: path/permission race is expected; result checked by caller.
                @unlink($temporary);
            }
        }
    }

    private static function ensurePrivateDirectory(string $directory): void
    {
        self::assertNoSymlinkAncestors($directory);

        if (is_link($directory)) {
            throw new ConfigException(sprintf('Configuration cache directory must not be a symbolic link: %s', $directory));
        }

        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new ConfigException(sprintf('Unable to create configuration cache directory: %s', $directory));
        }

        // Best-effort filesystem access: path/permission race is expected; result checked by caller.
        $stat = @lstat($directory);

        if ($stat === false) {
            throw new ConfigException(sprintf('Unable to stat configuration cache directory: %s', $directory));
        }

        if (($stat['mode'] & 0170000) !== 0040000) {
            throw new ConfigException(sprintf('Configuration cache path is not a directory: %s', $directory));
        }

        $uid = self::currentUserId();

        if ((int) $stat['uid'] !== $uid) {
            throw new ConfigException(sprintf(
                'Configuration cache directory is not owned by the current user: %s',
                $directory,
            ));
        }

        if (($stat['mode'] & 0077) !== 0) {
            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            @chmod($directory, 0700);
            clearstatcache(true, $directory);
            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            $stat = @lstat($directory);

            if ($stat === false || ($stat['mode'] & 0077) !== 0) {
                throw new ConfigException(sprintf(
                    'Configuration cache directory has insecure permissions (must be 0700): %s',
                    $directory,
                ));
            }
        }
    }

    private static function assertNoSymlinkAncestors(string $path): void
    {
        $normalized = str_replace('\\', '/', $path);
        $isAbsolute = str_starts_with($normalized, '/');
        $parts = explode('/', ltrim($normalized, '/'));
        $current = $isAbsolute ? '' : null;

        foreach ($parts as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }

            if ($current === null) {
                $current = $part;
            } elseif ($current === '') {
                $current = '/' . $part;
            } else {
                $current .= '/' . $part;
            }

            if (is_link($current)) {
                throw new ConfigException(sprintf(
                    'Configuration cache path must not contain symbolic link ancestors: %s',
                    $path,
                ));
            }
        }
    }

    private static function assertOutsidePublicRoot(string $cachePath): void
    {
        $normalized = str_replace('\\', '/', $cachePath);
        $parts = explode('/', ltrim($normalized, '/'));

        foreach ($parts as $part) {
            $lower = strtolower($part);

            if (in_array($lower, ['public', 'public_html', 'www', 'htdocs', 'webroot'], true)) {
                throw new ConfigException(sprintf(
                    'Configuration cache must not be stored inside a public web directory: %s',
                    $cachePath,
                ));
            }
        }
    }

    /**
     * @param array<int|string, mixed> $stat
     */
    private static function assertTrustedCacheStat(array $stat, string $cachePath): void
    {
        if ((((int) ($stat['mode'] ?? 0)) & 0170000) !== 0100000) {
            throw new ConfigException(sprintf('Configuration cache is not a regular file: %s', $cachePath));
        }

        if (((int) ($stat['mode'] ?? 0) & 0077) !== 0) {
            throw new ConfigException(sprintf(
                'Configuration cache has insecure permissions (must be 0600): %s',
                $cachePath,
            ));
        }

        $uid = self::currentUserId();

        if ((int) ($stat['uid'] ?? -1) !== $uid) {
            throw new ConfigException(sprintf(
                'Configuration cache is not owned by the current user: %s',
                $cachePath,
            ));
        }
    }

    private static function currentUserId(): int
    {
        return self::resolveUserId(
            \function_exists('posix_geteuid'),
            self::$allowInsecureMissingPosixFallback,
        );
    }

    private static function resolveUserId(bool $posixAvailable, bool $allowInsecureFallback): int
    {
        if ($posixAvailable) {
            return \posix_geteuid();
        }

        if (!$allowInsecureFallback) {
            throw new ConfigException(
                'Configuration cache requires ext-posix (posix_geteuid) for owner verification on this platform; '
                . 'install ext-posix, disable the config cache, or explicitly opt in to the weaker '
                . 'getmyuid() fallback with ConfigCache::allowInsecureMissingPosixFallback(true) '
                . '(unsafe, not recommended in production).',
            );
        }

        // Best-effort filesystem access: fallback owner check; result validated below.
        $uid = @\getmyuid();

        if (!\is_int($uid)) {
            throw new ConfigException(
                'Configuration cache cannot determine the current user id: ext-posix is unavailable '
                . 'and getmyuid() failed; disable the config cache or install ext-posix.',
            );
        }

        return $uid;
    }

    private static function quietStringOrFalse(callable $operation): string|false
    {
        set_error_handler(static function (): bool {
            return true;
        });

        try {
            $result = $operation();

            return is_string($result) ? $result : false;
        } finally {
            restore_error_handler();
        }
    }

    private static function quietIntOrFalse(callable $operation): int|false
    {
        set_error_handler(static function (): bool {
            return true;
        });

        try {
            $result = $operation();

            return is_int($result) ? $result : false;
        } finally {
            restore_error_handler();
        }
    }
}
