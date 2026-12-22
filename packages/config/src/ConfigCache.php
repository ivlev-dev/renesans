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
        return rtrim($basePath, '/\\') . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'config.php';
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
        $sources = self::collectSources($configDirectory, $envFile);
        $config = Config::fromDirectory($configDirectory, $env);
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
    ): void {
        self::store($config, $cachePath, self::collectSources($configDirectory, $envFile));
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

        if ($envelope['sources'] !== self::collectSources($configDirectory, $envFile)) {
            return null;
        }

        return self::decode($envelope, $cachePath);
    }

    public static function isFresh(
        string $cachePath,
        string $configDirectory,
        ?string $envFile = null,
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
            && $envelope['sources'] === self::collectSources($configDirectory, $envFile);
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
     * @return array<string, string>
     */
    public static function collectSources(string $configDirectory, ?string $envFile = null): array
    {
        $sources = [];

        if (is_dir($configDirectory)) {
            $files = glob(rtrim($configDirectory, '/\\') . '/*.php');

            if ($files === false) {
                throw new ConfigException(sprintf('Unable to read configuration directory: %s', $configDirectory));
            }

            sort($files, SORT_STRING);

            foreach ($files as $file) {
                $name = pathinfo($file, PATHINFO_FILENAME);
                // Best-effort filesystem access: path/permission race is expected; result checked by caller.
                $hash = @hash_file('sha256', $file);

                if ($hash === false) {
                    throw new ConfigException(sprintf('Unable to hash configuration file: %s', $file));
                }

                $sources[$name] = $hash;
            }
        }

        $envCandidates = [];

        if ($envFile !== null) {
            $envCandidates[basename($envFile)] = $envFile;
        } else {
            $baseDirectory = dirname(rtrim($configDirectory, '/\\'));
            $envCandidates['.env'] = $baseDirectory . DIRECTORY_SEPARATOR . '.env';
            $envCandidates['.env.local'] = $baseDirectory . DIRECTORY_SEPARATOR . '.env.local';
        }

        foreach ($envCandidates as $name => $file) {
            if (!is_file($file)) {
                continue;
            }

            // Best-effort filesystem access: path/permission race is expected; result checked by caller.
            $hash = @hash_file('sha256', $file);

            if ($hash === false) {
                throw new ConfigException(sprintf('Unable to hash environment file: %s', $file));
            }

            $sources[$name] = $hash;
        }

        return $sources;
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
}
