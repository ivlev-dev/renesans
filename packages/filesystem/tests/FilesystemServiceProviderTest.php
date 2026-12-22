<?php

declare(strict_types=1);

namespace Renesans\Filesystem\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\ResponseInterface;
use Renesans\Application\Application;
use Renesans\Config\Config;
use Renesans\Config\Env;
use Renesans\Filesystem\Exception\InvalidConfigurationException;
use Renesans\Filesystem\FilesystemInterface;
use Renesans\Bindings\Filesystem\FilesystemServiceProvider;
use Renesans\Filesystem\LocalFilesystem;
use Renesans\Filesystem\S3\S3Filesystem;
use Renesans\Filesystem\Tests\Support\FakeHttpClient;
use Renesans\Filesystem\Upload\UploadManager;
use Renesans\Filesystem\UrlSigner;
use Renesans\Http\Message\Response;
use Throwable;

final class FilesystemServiceProviderTest extends TestCase
{
    /**
     * @var list<string>
     */
    private array $paths = [];

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) {
            $this->removePath($path);
        }

        $this->paths = [];
    }

    private function removePath(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }

        if (!is_dir($path)) {
            return;
        }

        $entries = scandir($path);

        if ($entries !== false) {
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }

                $this->removePath($path . '/' . $entry);
            }
        }

        @rmdir($path);
    }

    private function tempDirectory(): string
    {
        $path = sys_get_temp_dir() . '/renesans-filesystem-provider-' . bin2hex(random_bytes(8));
        mkdir($path, 0777, true);
        $this->paths[] = $path;

        return $path;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function app(array $config = []): Application
    {
        $app = new Application($this->tempDirectory(), new Config($config), new Env());
        $app->register(new FilesystemServiceProvider());
        $app->boot();

        return $app;
    }

    #[Test]
    public function registersDefaultLocalDiskAndUploadManager(): void
    {
        $app = $this->app();
        $root = $app->basePath('storage/app');

        $filesystem = $app->get(FilesystemInterface::class);
        self::assertInstanceOf(LocalFilesystem::class, $filesystem);
        self::assertSame($filesystem, $app->get(FilesystemInterface::class));
        self::assertSame($filesystem, $app->get(LocalFilesystem::class));
        self::assertSame($filesystem, $app->get('local'));
        self::assertSame($filesystem, $app->get('filesystem.disk.local'));
        self::assertDirectoryExists($root);

        $filesystem->put('hello.txt', 'hello');
        self::assertSame('hello', $filesystem->get('hello.txt'));
        self::assertSame('/hello.txt', $filesystem->url('hello.txt'));

        $uploads = $app->get(UploadManager::class);
        self::assertInstanceOf(UploadManager::class, $uploads);
        self::assertSame($uploads, $app->get(UploadManager::class));

        $app->shutdown();
    }

    #[Test]
    public function registersConfiguredDisksAliasesSignerAndDefaultDisk(): void
    {
        $temp = $this->tempDirectory();
        $client = new FakeHttpClient(static fn (): ResponseInterface => new Response(200));
        $app = new Application($temp, new Config([
            'filesystem' => [
                'default' => 'public',
                'signing_key' => 'top-secret',
                'previous_signing_key' => 'old-secret',
                'aliases' => [
                    'cdn' => 's3',
                ],
                'disks' => [
                    'public' => [
                        'driver' => 'local',
                        'root' => $temp . '/public',
                        'base_url' => 'https://cdn.example.com/files',
                        'file_permissions' => 0600,
                        'directory_permissions' => 0700,
                        'create_root' => true,
                    ],
                    's3' => [
                        'driver' => 's3',
                        'bucket' => 'uploads',
                        'access_key' => 'AKID',
                        'secret_key' => 'SECRET',
                        'region' => 'eu-central-1',
                        'endpoint' => 'http://minio:9000',
                        'path_style' => true,
                        'prefix' => 'app',
                        'public_base_url' => 'https://files.example.com',
                        'use_ssl' => false,
                        'default_acl' => 'public-read',
                        'client' => $client,
                    ],
                ],
            ],
        ]), new Env());
        $app->register(new FilesystemServiceProvider());
        $app->boot();

        $default = $app->get(FilesystemInterface::class);
        self::assertInstanceOf(LocalFilesystem::class, $default);
        self::assertSame($default, $app->get(LocalFilesystem::class));
        self::assertSame($default, $app->get('public'));
        self::assertSame($default, $app->get('filesystem.disk.public'));
        self::assertDirectoryExists($temp . '/public');

        $default->put('docs/hello world.txt', 'hello');
        self::assertSame('https://cdn.example.com/files/docs/hello%20world.txt', $default->url('docs/hello world.txt'));
        $signed = $default->temporaryUrl('docs/hello world.txt', time() + 60);
        self::assertStringContainsString('signature=', $signed);
        self::assertStringContainsString('expires=', $signed);

        $signer = $app->get(UrlSigner::class);
        self::assertInstanceOf(UrlSigner::class, $signer);

        $s3 = $app->get('filesystem.disk.s3');
        self::assertInstanceOf(S3Filesystem::class, $s3);
        self::assertSame($s3, $app->get('s3'));
        self::assertSame($s3, $app->get('filesystem.disk.cdn'));
        self::assertSame($s3, $app->get('cdn'));

        $uploads = $app->get(UploadManager::class);
        self::assertInstanceOf(UploadManager::class, $uploads);
        self::assertSame($uploads, $app->get(UploadManager::class));

        $app->shutdown();
    }

    #[Test]
    public function singleS3DiskUsesContainerClientAndDefaultClientWhenAvailable(): void
    {
        $client = new FakeHttpClient(static fn (): ResponseInterface => new Response(200));
        $path = $this->tempDirectory();
        $app = new Application($path, new Config([
            'filesystem' => [
                'disks' => [
                    'remote' => [
                        'driver' => 's3',
                        'bucket' => 'bucket',
                        'access_key' => 'AKID',
                        'secret_key' => 'SECRET',
                    ],
                ],
            ],
        ]), new Env());
        $app->getContainer()->value(ClientInterface::class, $client);
        $app->register(new FilesystemServiceProvider());
        $app->boot();

        $filesystem = $app->get(FilesystemInterface::class);
        self::assertInstanceOf(S3Filesystem::class, $filesystem);
        self::assertSame($filesystem, $app->get(S3Filesystem::class));
        self::assertSame($filesystem, $app->get('remote'));
        self::assertSame($filesystem, $app->get('filesystem.disk.remote'));
        $app->shutdown();

        $app = $this->app([
            'filesystem' => [
                'disks' => [
                    'remote' => [
                        'driver' => 's3',
                        'bucket' => 'bucket',
                        'access_key' => 'AKID',
                        'secret_key' => 'SECRET',
                    ],
                ],
            ],
        ]);
        $filesystem = $app->get(FilesystemInterface::class);
        self::assertInstanceOf(S3Filesystem::class, $filesystem);
        $app->shutdown();
    }

    #[Test]
    public function supportsConfigSignerInstanceAndPreRegisteredServices(): void
    {
        $signer = new UrlSigner('disk-secret');
        $temp = $this->tempDirectory();
        $app = new Application($temp, new Config([
            'filesystem' => [
                'disks' => [
                    'local' => [
                        'driver' => 'local',
                        'root' => $temp . '/store',
                        'base_url' => 'https://example.com/store',
                        'signer' => $signer,
                    ],
                ],
            ],
        ]), new Env());
        $app->register(new FilesystemServiceProvider());
        $app->boot();

        $filesystem = $app->get(FilesystemInterface::class);
        self::assertInstanceOf(LocalFilesystem::class, $filesystem);
        $filesystem->put('file.txt', 'data');
        $url = $filesystem->temporaryUrl('file.txt', time() + 60);
        self::assertStringContainsString('signature=', $url);
        $app->shutdown();

        $customLocal = new LocalFilesystem($temp . '/custom-local');
        $customUploads = new UploadManager($customLocal);
        $app = new Application($temp, new Config([]), new Env());
        $container = $app->getContainer();
        $container->value('local', $customLocal);
        $container->value(UploadManager::class, $customUploads);
        $app->register(new FilesystemServiceProvider());
        $app->boot();

        self::assertSame($customLocal, $app->get(FilesystemInterface::class));
        self::assertSame($customLocal, $app->get('filesystem.disk.local'));
        self::assertSame($customUploads, $app->get(UploadManager::class));
        $app->shutdown();
    }

    #[Test]
    public function rejectsInvalidConfiguration(): void
    {
        $cases = [
            ['filesystem' => 'invalid'],
            ['filesystem' => ['disks' => 'invalid']],
            ['filesystem' => ['disks' => []]],
            ['filesystem' => ['disks' => ['local' => 'invalid']]],
            ['filesystem' => ['disks' => ['' => ['driver' => 'local', 'root' => '/tmp']]]],
            ['filesystem' => ['default' => 123]],
            ['filesystem' => ['default' => '']],
            ['filesystem' => ['default' => 'missing']],
            ['filesystem' => ['aliases' => 'invalid']],
            ['filesystem' => ['aliases' => ['' => 'local']]],
            ['filesystem' => ['aliases' => ['alias' => 123]]],
            ['filesystem' => ['aliases' => ['alias' => 'missing']]],
            ['filesystem' => ['aliases' => ['local' => 'local']]],
            ['filesystem' => ['previous_signing_key' => 123]],
            ['filesystem' => ['signing_key' => '']],
            ['filesystem' => ['signing_key' => 123]],
            ['filesystem' => ['signer' => 123]],
            ['filesystem' => ['signer' => UrlSigner::class]],
            ['filesystem' => ['disks' => ['local' => ['driver' => 'unknown']]]],
            ['filesystem' => ['disks' => ['local' => ['driver' => 123]]]],
            ['filesystem' => ['disks' => ['local' => ['driver' => 'local']]]],
            ['filesystem' => ['disks' => ['local' => ['driver' => 'local', 'root' => '']]]],
            ['filesystem' => ['disks' => ['local' => ['driver' => 'local', 'root' => 123]]]],
            ['filesystem' => ['disks' => ['local' => ['driver' => 'local', 'root' => '/tmp/x', 'base_url' => 123]]]],
            ['filesystem' => ['disks' => ['local' => ['driver' => 'local', 'root' => '/tmp/x', 'signer' => 123]]]],
            ['filesystem' => ['disks' => ['local' => ['driver' => 'local', 'root' => '/tmp/x', 'signing_key' => '']]]],
            ['filesystem' => ['disks' => ['local' => ['driver' => 'local', 'root' => '/tmp/x', 'previous_signing_key' => 123, 'signing_key' => 'key']]]],
            ['filesystem' => ['disks' => ['local' => ['driver' => 'local', 'root' => '/tmp/x', 'file_permissions' => '0644']]]],
            ['filesystem' => ['disks' => ['local' => ['driver' => 'local', 'root' => '/tmp/x', 'directory_permissions' => []]]]],
            ['filesystem' => ['disks' => ['local' => ['driver' => 'local', 'root' => '/tmp/x', 'create_root' => 'yes']]]],
            ['filesystem' => ['disks' => ['local' => ['driver' => 's3', 'bucket' => '', 'access_key' => 'a', 'secret_key' => 's']]]],
            ['filesystem' => ['disks' => ['local' => ['driver' => 's3', 'bucket' => 'b', 'access_key' => 'a']]]],
            ['filesystem' => ['disks' => ['local' => ['driver' => 's3', 'bucket' => 123, 'access_key' => 'a', 'secret_key' => 's']]]],
            ['filesystem' => ['disks' => ['local' => ['driver' => 's3', 'bucket' => 'b', 'access_key' => 'a', 'secret_key' => 's', 'region' => '']]]],
            ['filesystem' => ['disks' => ['local' => ['driver' => 's3', 'bucket' => 'b', 'access_key' => 'a', 'secret_key' => 's', 'endpoint' => '']]]],
            ['filesystem' => ['disks' => ['local' => ['driver' => 's3', 'bucket' => 'b', 'access_key' => 'a', 'secret_key' => 's', 'session_token' => 123]]]],
            ['filesystem' => ['disks' => ['local' => ['driver' => 's3', 'bucket' => 'b', 'access_key' => 'a', 'secret_key' => 's', 'path_style' => 'yes']]]],
            ['filesystem' => ['disks' => ['local' => ['driver' => 's3', 'bucket' => 'b', 'access_key' => 'a', 'secret_key' => 's', 'prefix' => 123]]]],
            ['filesystem' => ['disks' => ['local' => ['driver' => 's3', 'bucket' => 'b', 'access_key' => 'a', 'secret_key' => 's', 'public_base_url' => '']]]],
            ['filesystem' => ['disks' => ['local' => ['driver' => 's3', 'bucket' => 'b', 'access_key' => 'a', 'secret_key' => 's', 'use_ssl' => 'yes']]]],
            ['filesystem' => ['disks' => ['local' => ['driver' => 's3', 'bucket' => 'b', 'access_key' => 'a', 'secret_key' => 's', 'default_acl' => 123]]]],
            ['filesystem' => ['disks' => ['local' => ['driver' => 's3', 'bucket' => 'b', 'access_key' => 'a', 'secret_key' => 's', 'client' => 123]]]],
            ['filesystem' => ['disks' => ['local' => ['driver' => 's3', 'bucket' => 'b', 'access_key' => 'a', 'secret_key' => 's', 'client' => 'missing.client']]]],
        ];

        foreach ($cases as $config) {
            $app = new Application($this->tempDirectory(), new Config($config), new Env());
            $app->register(new FilesystemServiceProvider());

            try {
                $app->boot();
                $app->get(FilesystemInterface::class);

                $filesystemConfig = $config['filesystem'] ?? null;

                if (
                    is_array($filesystemConfig)
                    && (array_key_exists('signer', $filesystemConfig) || array_key_exists('signing_key', $filesystemConfig))
                ) {
                    $app->get(UrlSigner::class);
                }

                self::fail('Expected InvalidConfigurationException for config: ' . json_encode($config));
            } catch (InvalidConfigurationException) {
                self::assertTrue(true);
            } finally {
                if (!$app->isShutdown()) {
                    try {
                        $app->shutdown();
                    } catch (Throwable) {
                    }
                }
            }
        }
    }
}
