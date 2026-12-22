<?php

declare(strict_types=1);

namespace Renesans\Bindings\Filesystem;

use Renesans\Filesystem\FilesystemInterface;
use Renesans\Filesystem\LocalFilesystem;
use Renesans\Filesystem\UrlSigner;
use Psr\Http\Client\ClientInterface;
use Renesans\Application\Application;
use Renesans\Application\ServiceProviderInterface;
use Renesans\Filesystem\Exception\FilesystemException;
use Renesans\Filesystem\Exception\InvalidConfigurationException;
use Renesans\Filesystem\S3\S3Filesystem;
use Renesans\Filesystem\S3\S3Options;
use Renesans\Filesystem\Upload\UploadManager;
use Throwable;

final class FilesystemServiceProvider implements ServiceProviderInterface
{
    public function register(Application $app): void
    {
        $section = self::config($app);
        $container = $app->getContainer();
        $configuration = self::resolveConfiguration($app, $section);
        $default = $configuration['default'];
        $disks = $configuration['disks'];
        $aliases = $configuration['aliases'];

        self::registerUrlSigner($app, $section);

        foreach ($disks as $name => $diskConfig) {
            $primaryId = 'filesystem.disk.' . $name;

            if (!$container->isRegistered($primaryId) && $container->isRegistered($name)) {
                $container->alias($primaryId, $name);
            } else {
                self::registerSingleton(
                    $app,
                    $primaryId,
                    static function () use ($app, $diskConfig, $name): FilesystemInterface {
                        return self::buildDisk($app, $diskConfig, $name);
                    },
                );
                self::registerAlias($app, $name, $primaryId);
            }
        }

        foreach ($aliases as $alias => $target) {
            $aliasId = 'filesystem.disk.' . $alias;
            $targetId = 'filesystem.disk.' . $target;

            if (!$container->isRegistered($aliasId)) {
                $container->alias($aliasId, $targetId);
            }

            self::registerAlias($app, $alias, $aliasId);
        }

        $defaultId = 'filesystem.disk.' . $default;
        self::registerAlias($app, FilesystemInterface::class, $defaultId);

        $defaultDriver = $disks[$default]['driver'] ?? null;

        if (is_string($defaultDriver)) {
            $class = match (strtolower(trim($defaultDriver))) {
                'local' => LocalFilesystem::class,
                's3', 'minio' => S3Filesystem::class,
                default => null,
            };

            if ($class !== null) {
                self::registerAlias($app, $class, $defaultId);
            }
        }

        self::registerSingleton($app, UploadManager::class, static function () use ($app): UploadManager {
            $filesystem = self::resolve($app, FilesystemInterface::class, FilesystemInterface::class);

            return new UploadManager($filesystem);
        });
    }

    public function boot(Application $app): void
    {
    }

    /**
     * @return array<string, mixed>
     */
    private static function config(Application $app): array
    {
        $value = $app->getConfig()->get('filesystem');

        if ($value === null) {
            return [];
        }

        if (!is_array($value)) {
            throw new InvalidConfigurationException("Configuration 'filesystem' must be an array");
        }

        /** @var array<string, mixed> $value */
        return $value;
    }

    /**
     * @param array<string, mixed> $section
     * @return array{
     *     default: string,
     *     disks: array<string, array<string, mixed>>,
     *     aliases: array<string, string>
     * }
     */
    private static function resolveConfiguration(Application $app, array $section): array
    {
        $configuredDisks = $section['disks'] ?? null;
        $disks = [];

        if ($configuredDisks === null) {
            $disks['local'] = [
                'driver' => 'local',
                'root' => $app->basePath('storage/app'),
            ];
        } else {
            if (!is_array($configuredDisks) || $configuredDisks === []) {
                throw new InvalidConfigurationException("Configuration 'filesystem.disks' must be a non-empty array");
            }

            foreach ($configuredDisks as $name => $diskConfig) {
                if (!is_string($name) || trim($name) === '') {
                    throw new InvalidConfigurationException('Filesystem disk name must be a non-empty string');
                }

                if (!is_array($diskConfig)) {
                    throw new InvalidConfigurationException(
                        sprintf("Configuration 'filesystem.disks.%s' must be an array", $name),
                    );
                }

                /** @var array<string, mixed> $diskConfig */
                $disks[$name] = $diskConfig;
            }
        }

        $configuredDefault = $section['default'] ?? null;

        if ($configuredDefault !== null) {
            if (!is_string($configuredDefault) || trim($configuredDefault) === '') {
                throw new InvalidConfigurationException("Configuration 'filesystem.default' must be a non-empty string");
            }

            $default = trim($configuredDefault);
        } elseif (count($disks) === 1) {
            $default = (string) array_key_first($disks);
        } elseif (isset($disks['local'])) {
            $default = 'local';
        } else {
            throw new InvalidConfigurationException("Configuration 'filesystem.default' must be a non-empty string");
        }

        if (!isset($disks[$default])) {
            throw new InvalidConfigurationException(sprintf("Filesystem default disk '%s' is not configured", $default));
        }

        $aliases = [];
        $configuredAliases = $section['aliases'] ?? null;

        if ($configuredAliases !== null) {
            if (!is_array($configuredAliases)) {
                throw new InvalidConfigurationException("Configuration 'filesystem.aliases' must be an array");
            }

            foreach ($configuredAliases as $alias => $target) {
                if (!is_string($alias) || trim($alias) === '') {
                    throw new InvalidConfigurationException('Filesystem disk alias name must be a non-empty string');
                }

                if (!is_string($target) || trim($target) === '') {
                    throw new InvalidConfigurationException(
                        sprintf("Configuration 'filesystem.aliases.%s' must be a non-empty disk name", $alias),
                    );
                }

                $alias = trim($alias);
                $target = trim($target);

                if (isset($disks[$alias])) {
                    throw new InvalidConfigurationException(
                        sprintf("Filesystem alias '%s' conflicts with a configured disk name", $alias),
                    );
                }

                if (!isset($disks[$target])) {
                    throw new InvalidConfigurationException(
                        sprintf("Filesystem alias '%s' references unknown disk '%s'", $alias, $target),
                    );
                }

                $aliases[$alias] = $target;
            }
        }

        return ['default' => $default, 'disks' => $disks, 'aliases' => $aliases];
    }

    /**
     * @param array<string, mixed> $section
     */
    private static function registerUrlSigner(Application $app, array $section): void
    {
        $signer = $section['signer'] ?? null;
        $signingKey = $section['signing_key'] ?? null;
        $previousKey = $section['previous_signing_key'] ?? null;

        if ($previousKey !== null && !is_string($previousKey)) {
            throw new InvalidConfigurationException("Configuration 'filesystem.previous_signing_key' must be a string or null");
        }

        if ($signer === null && $signingKey === null) {
            return;
        }

        $previous = is_string($previousKey) && $previousKey !== '' ? $previousKey : null;

        self::registerSingleton($app, UrlSigner::class, static function () use ($app, $signer, $signingKey, $previous): UrlSigner {
            if ($signer instanceof UrlSigner) {
                return $signer;
            }

            if (is_string($signer) && trim($signer) !== '') {
                $id = trim($signer);

                if ($id === UrlSigner::class) {
                    throw new InvalidConfigurationException(
                        "Configuration 'filesystem.signer' cannot reference " . UrlSigner::class . ' itself',
                    );
                }

                return self::resolve($app, $id, UrlSigner::class);
            }

            if ($signer !== null) {
                throw new InvalidConfigurationException(
                    "Configuration 'filesystem.signer' must be a UrlSigner instance or service id",
                );
            }

            if (!is_string($signingKey) || trim($signingKey) === '') {
                throw new InvalidConfigurationException(
                    "Configuration 'filesystem.signing_key' must be a non-empty string",
                );
            }

            return new UrlSigner($signingKey, $previous);
        });
    }

    /**
     * @param array<string, mixed> $diskConfig
     */
    private static function buildDisk(Application $app, array $diskConfig, string $name): FilesystemInterface
    {
        $driver = $diskConfig['driver'] ?? null;

        if (!is_string($driver) || trim($driver) === '') {
            throw new InvalidConfigurationException(sprintf("Filesystem disk '%s' driver is required", $name));
        }

        return match (strtolower(trim($driver))) {
            'local' => self::buildLocalDisk($app, $diskConfig, $name),
            's3', 'minio' => self::buildS3Disk($app, $diskConfig, $name),
            default => throw new InvalidConfigurationException(
                sprintf("Filesystem disk '%s' has unknown driver '%s'", $name, $driver),
            ),
        };
    }

    /**
     * @param array<string, mixed> $diskConfig
     */
    private static function buildLocalDisk(Application $app, array $diskConfig, string $name): LocalFilesystem
    {
        $root = self::requiredString($diskConfig, 'root', sprintf("filesystem.disks.%s.root", $name));
        $baseUrl = self::nullableStringOption(
            $diskConfig,
            'base_url',
            sprintf("filesystem.disks.%s.base_url", $name),
        );
        $signer = self::resolveLocalSigner($app, $diskConfig, $name);
        $filePermissions = self::intOption(
            $diskConfig,
            'file_permissions',
            0644,
            sprintf("filesystem.disks.%s.file_permissions", $name),
        );
        $directoryPermissions = self::intOption(
            $diskConfig,
            'directory_permissions',
            0755,
            sprintf("filesystem.disks.%s.directory_permissions", $name),
        );
        $createRoot = self::boolOption(
            $diskConfig,
            'create_root',
            true,
            sprintf("filesystem.disks.%s.create_root", $name),
        );

        try {
            return new LocalFilesystem(
                root: $root,
                baseUrl: $baseUrl,
                signer: $signer,
                filePermissions: $filePermissions,
                directoryPermissions: $directoryPermissions,
                createRoot: $createRoot,
            );
        } catch (FilesystemException $error) {
            throw $error;
        } catch (Throwable $error) {
            throw new InvalidConfigurationException(
                sprintf("Invalid local filesystem disk '%s' configuration: %s", $name, $error->getMessage()),
                0,
                $error,
            );
        }
    }

    /**
     * @param array<string, mixed> $diskConfig
     */
    private static function resolveLocalSigner(
        Application $app,
        array $diskConfig,
        string $name,
    ): ?UrlSigner {
        $signer = $diskConfig['signer'] ?? null;

        if ($signer instanceof UrlSigner) {
            return $signer;
        }

        if (is_string($signer) && trim($signer) !== '') {
            $id = trim($signer);

            if ($id === UrlSigner::class) {
                throw new InvalidConfigurationException(
                    sprintf("Filesystem disk '%s' signer cannot reference %s itself", $name, UrlSigner::class),
                );
            }

            return self::resolve($app, $id, UrlSigner::class);
        }

        if ($signer !== null) {
            throw new InvalidConfigurationException(
                sprintf("Configuration 'filesystem.disks.%s.signer' must be a UrlSigner instance or service id", $name),
            );
        }

        $signingKey = $diskConfig['signing_key'] ?? null;

        if ($signingKey !== null) {
            if (!is_string($signingKey) || trim($signingKey) === '') {
                throw new InvalidConfigurationException(
                    sprintf("Configuration 'filesystem.disks.%s.signing_key' must be a non-empty string", $name),
                );
            }

            $previousKey = $diskConfig['previous_signing_key'] ?? null;

            if ($previousKey !== null && !is_string($previousKey)) {
                throw new InvalidConfigurationException(
                    sprintf(
                        "Configuration 'filesystem.disks.%s.previous_signing_key' must be a string or null",
                        $name,
                    ),
                );
            }

            return new UrlSigner($signingKey, $previousKey === '' ? null : $previousKey);
        }

        if ($app->getContainer()->isRegistered(UrlSigner::class)) {
            return self::resolve($app, UrlSigner::class, UrlSigner::class);
        }

        return null;
    }

    /**
     * @param array<string, mixed> $diskConfig
     */
    private static function buildS3Disk(Application $app, array $diskConfig, string $name): S3Filesystem
    {
        $options = new S3Options(
            bucket: self::requiredString($diskConfig, 'bucket', sprintf("filesystem.disks.%s.bucket", $name)),
            accessKey: self::requiredString($diskConfig, 'access_key', sprintf("filesystem.disks.%s.access_key", $name)),
            secretKey: self::requiredString($diskConfig, 'secret_key', sprintf("filesystem.disks.%s.secret_key", $name)),
            region: self::stringOption(
                $diskConfig,
                'region',
                'us-east-1',
                sprintf("filesystem.disks.%s.region", $name),
            ),
            endpoint: self::nullableStringOption(
                $diskConfig,
                'endpoint',
                sprintf("filesystem.disks.%s.endpoint", $name),
            ),
            sessionToken: self::nullableStringOption(
                $diskConfig,
                'session_token',
                sprintf("filesystem.disks.%s.session_token", $name),
            ),
            pathStyle: self::boolOption(
                $diskConfig,
                'path_style',
                true,
                sprintf("filesystem.disks.%s.path_style", $name),
            ),
            prefix: self::stringOptionAllowEmpty(
                $diskConfig,
                'prefix',
                '',
                sprintf("filesystem.disks.%s.prefix", $name),
            ),
            publicBaseUrl: self::nullableStringOption(
                $diskConfig,
                'public_base_url',
                sprintf("filesystem.disks.%s.public_base_url", $name),
            ),
            useSsl: self::boolOption(
                $diskConfig,
                'use_ssl',
                true,
                sprintf("filesystem.disks.%s.use_ssl", $name),
            ),
            defaultAcl: self::stringOptionAllowEmpty(
                $diskConfig,
                'default_acl',
                '',
                sprintf("filesystem.disks.%s.default_acl", $name),
            ),
            allowInsecureHttp: self::boolOption(
                $diskConfig,
                'allow_insecure_http',
                false,
                sprintf("filesystem.disks.%s.allow_insecure_http", $name),
            ),
        );

        $client = self::resolveHttpClient($app, $diskConfig, $name);

        return new S3Filesystem($options, $client);
    }

    /**
     * @param array<string, mixed> $diskConfig
     */
    private static function resolveHttpClient(Application $app, array $diskConfig, string $name): ClientInterface
    {
        $client = $diskConfig['client'] ?? null;

        if ($client instanceof ClientInterface) {
            return $client;
        }

        if (is_string($client) && trim($client) !== '') {
            return self::resolve($app, trim($client), ClientInterface::class);
        }

        if ($client !== null) {
            throw new InvalidConfigurationException(
                sprintf("Configuration 'filesystem.disks.%s.client' must be a ClientInterface instance or service id", $name),
            );
        }

        $container = $app->getContainer();

        if ($container->isRegistered(ClientInterface::class)) {
            return self::resolve($app, ClientInterface::class, ClientInterface::class);
        }

        if (class_exists(\Renesans\Http\Client\HttpClient::class)) {
            return new \Renesans\Http\Client\HttpClient();
        }

        throw new InvalidConfigurationException(sprintf(
            "S3 disk '%s' requires a PSR-18 client; configure \"client\" or install renesans/http-client",
            $name,
        ));
    }

    private static function registerSingleton(Application $app, string $id, callable $factory): void
    {
        $container = $app->getContainer();

        if ($container->isRegistered($id)) {
            return;
        }

        $container->singleton($id, $factory);
    }

    private static function registerAlias(Application $app, string $alias, string $id): void
    {
        $container = $app->getContainer();

        if ($alias === $id || $container->isRegistered($alias)) {
            return;
        }

        $container->alias($alias, $id);
    }

    /**
     * @template T of object
     * @param class-string<T> $type
     * @return T
     */
    private static function resolve(Application $app, string $id, string $type): object
    {
        try {
            $service = $app->getContainer()->get($id);
        } catch (Throwable $error) {
            throw new InvalidConfigurationException(
                sprintf("Unable to resolve filesystem service '%s': %s", $id, $error->getMessage()),
                0,
                $error,
            );
        }

        if (!$service instanceof $type) {
            throw new InvalidConfigurationException(sprintf("Service '%s' must implement %s", $id, $type));
        }

        return $service;
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function requiredString(array $config, string $key, string $path): string
    {
        if (!array_key_exists($key, $config)) {
            throw new InvalidConfigurationException(sprintf("Configuration '%s' is required", $path));
        }

        $value = $config[$key];

        if (!is_string($value) || trim($value) === '') {
            throw new InvalidConfigurationException(sprintf("Configuration '%s' must be a non-empty string", $path));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function stringOption(array $config, string $key, string $default, string $path): string
    {
        if (!array_key_exists($key, $config)) {
            return $default;
        }

        $value = $config[$key];

        if (!is_string($value) || trim($value) === '') {
            throw new InvalidConfigurationException(sprintf("Configuration '%s' must be a non-empty string", $path));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function stringOptionAllowEmpty(array $config, string $key, string $default, string $path): string
    {
        if (!array_key_exists($key, $config)) {
            return $default;
        }

        $value = $config[$key];

        if (!is_string($value)) {
            throw new InvalidConfigurationException(sprintf("Configuration '%s' must be a string", $path));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function nullableStringOption(array $config, string $key, string $path): ?string
    {
        if (!array_key_exists($key, $config) || $config[$key] === null) {
            return null;
        }

        $value = $config[$key];

        if (!is_string($value) || trim($value) === '') {
            throw new InvalidConfigurationException(
                sprintf("Configuration '%s' must be a non-empty string or null", $path),
            );
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function boolOption(array $config, string $key, bool $default, string $path): bool
    {
        if (!array_key_exists($key, $config)) {
            return $default;
        }

        $value = $config[$key];

        if (!is_bool($value)) {
            throw new InvalidConfigurationException(sprintf("Configuration '%s' must be a boolean", $path));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function intOption(array $config, string $key, int $default, string $path): int
    {
        if (!array_key_exists($key, $config)) {
            return $default;
        }

        $value = $config[$key];

        if (!is_int($value)) {
            throw new InvalidConfigurationException(sprintf("Configuration '%s' must be an integer", $path));
        }

        return $value;
    }
}
