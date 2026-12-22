<?php

declare(strict_types=1);

namespace Renesans\WebSocket\Tests;

use LogicException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Application\Application;
use Renesans\Config\Config;
use Renesans\Config\Env;
use Renesans\WebSocket\Exception\WebSocketException;
use Renesans\WebSocket\WebSocketClientFactory;
use Renesans\WebSocket\WebSocketOptions;
use Renesans\WebSocket\WebSocketServer;
use Renesans\Bindings\WebSocket\WebSocketServiceProvider;
use Throwable;

final class WebSocketServiceProviderTest extends TestCase
{
    /**
     * @var list<string>
     */
    private array $paths = [];

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) {
            if (is_dir($path)) {
                @rmdir($path);
            }
        }

        $this->paths = [];
    }

    private function tempDirectory(): string
    {
        $path = sys_get_temp_dir() . '/renesans-websocket-provider-' . bin2hex(random_bytes(8));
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
        $app->register(new WebSocketServiceProvider());
        $app->boot();

        return $app;
    }

    #[Test]
    public function registersDefaultsWithoutConfiguration(): void
    {
        $app = $this->app();

        $options = $app->get(WebSocketOptions::class);
        self::assertInstanceOf(WebSocketOptions::class, $options);
        self::assertSame($options, $app->get(WebSocketOptions::class));
        self::assertSame(1_048_576, $options->maxFrameBytes);
        self::assertSame(16_777_216, $options->maxMessageBytes);
        self::assertSame([], $options->subprotocols);
        self::assertTrue($options->autoPong);
        self::assertNull($options->allowedOrigins);
        self::assertTrue($options->tlsVerifyPeer);
        self::assertTrue($options->tlsVerifyPeerName);
        self::assertNull($options->tlsCaFile);
        self::assertNull($options->tlsPeerName);
        self::assertFalse($options->tlsAllowSelfSigned);

        $server = $app->get(WebSocketServer::class);
        self::assertInstanceOf(WebSocketServer::class, $server);
        self::assertSame($server, $app->get(WebSocketServer::class));
        self::assertSame($options, $server->getOptions());

        $factory = $app->get(WebSocketClientFactory::class);
        self::assertInstanceOf(WebSocketClientFactory::class, $factory);
        self::assertSame($factory, $app->get(WebSocketClientFactory::class));
        self::assertSame($options, $factory->getOptions());
        self::assertNull($factory->getTimeout());

        try {
            $factory->connect('ws://127.0.0.1:1');
            self::fail('Expected LogicException outside coroutine');
        } catch (LogicException) {
            $this->addToAssertionCount(1);
        }

        $app->shutdown();
    }

    #[Test]
    public function registersNestedOptionsAndTimeout(): void
    {
        $app = $this->app([
            'websocket' => [
                'options' => [
                    'max_frame_bytes' => 1024,
                    'max_message_bytes' => 4096,
                    'subprotocols' => ['chat', 'v2'],
                    'auto_pong' => false,
                    'allowed_origins' => ['https://app.example.com'],
                    'tls' => [
                        'verify_peer' => false,
                        'verify_peer_name' => false,
                        'ca_file' => '/etc/ssl/custom-ca.pem',
                        'peer_name' => 'ws.example.com',
                        'allow_self_signed' => true,
                    ],
                ],
                'timeout' => 2.5,
            ],
        ]);

        $options = $app->get(WebSocketOptions::class);
        self::assertInstanceOf(WebSocketOptions::class, $options);
        self::assertSame(1024, $options->maxFrameBytes);
        self::assertSame(4096, $options->maxMessageBytes);
        self::assertSame(['chat', 'v2'], $options->subprotocols);
        self::assertFalse($options->autoPong);
        self::assertSame(['https://app.example.com'], $options->allowedOrigins);
        self::assertFalse($options->tlsVerifyPeer);
        self::assertFalse($options->tlsVerifyPeerName);
        self::assertSame('/etc/ssl/custom-ca.pem', $options->tlsCaFile);
        self::assertSame('ws.example.com', $options->tlsPeerName);
        self::assertTrue($options->tlsAllowSelfSigned);

        $server = $app->get(WebSocketServer::class);
        self::assertInstanceOf(WebSocketServer::class, $server);
        self::assertSame($options, $server->getOptions());
        $factory = $app->get(WebSocketClientFactory::class);
        self::assertInstanceOf(WebSocketClientFactory::class, $factory);
        self::assertSame($options, $factory->getOptions());
        self::assertSame(2.5, $factory->getTimeout());
        $app->shutdown();
    }

    #[Test]
    public function registersFlatOptionsAndOverridesFromContainer(): void
    {
        $app = $this->app([
            'websocket' => [
                'max_frame_bytes' => 2048,
                'max_message_bytes' => 8192,
                'subprotocols' => ['flat'],
                'auto_pong' => false,
                'allowed_origins' => null,
                'tls_verify_peer' => false,
                'tls_verify_peer_name' => false,
                'tls_ca_file' => '/tmp/flat-ca.pem',
                'tls_peer_name' => 'flat.example.com',
                'tls_allow_self_signed' => true,
            ],
        ]);
        $options = $app->get(WebSocketOptions::class);
        self::assertInstanceOf(WebSocketOptions::class, $options);
        self::assertSame(2048, $options->maxFrameBytes);
        self::assertSame(8192, $options->maxMessageBytes);
        self::assertSame(['flat'], $options->subprotocols);
        self::assertNull($options->allowedOrigins);
        self::assertFalse($options->tlsVerifyPeer);
        self::assertFalse($options->tlsVerifyPeerName);
        self::assertSame('/tmp/flat-ca.pem', $options->tlsCaFile);
        self::assertSame('flat.example.com', $options->tlsPeerName);
        self::assertTrue($options->tlsAllowSelfSigned);
        $app->shutdown();

        $customOptions = new WebSocketOptions(subprotocols: ['custom'], autoPong: false);
        $customServer = new WebSocketServer($customOptions);
        $customFactory = new WebSocketClientFactory($customOptions, 1.5);
        $path = $this->tempDirectory();
        $app = new Application($path, new Config([
            'websocket' => ['options' => 'ignored-when-overridden'],
        ]), new Env());
        $container = $app->getContainer();
        $container->value(WebSocketOptions::class, $customOptions);
        $container->value(WebSocketServer::class, $customServer);
        $container->value(WebSocketClientFactory::class, $customFactory);
        $app->register(new WebSocketServiceProvider());
        $app->boot();

        self::assertSame($customOptions, $app->get(WebSocketOptions::class));
        self::assertSame($customServer, $app->get(WebSocketServer::class));
        self::assertSame($customFactory, $app->get(WebSocketClientFactory::class));
        self::assertSame($customOptions, $app->get(WebSocketServer::class)->getOptions());
        self::assertSame($customFactory, $app->get(WebSocketClientFactory::class));
        $app->shutdown();
    }

    #[Test]
    public function rejectsInvalidConfiguration(): void
    {
        $cases = [
            ['websocket' => 'invalid'],
            ['websocket' => ['options' => 'invalid']],
            ['websocket' => ['tls' => 'invalid']],
            ['websocket' => ['max_frame_bytes' => '1024']],
            ['websocket' => ['max_frame_bytes' => 0]],
            ['websocket' => ['max_message_bytes' => []]],
            ['websocket' => ['max_message_bytes' => 0]],
            ['websocket' => ['subprotocols' => 'chat']],
            ['websocket' => ['subprotocols' => [123]]],
            ['websocket' => ['subprotocols' => ['']]],
            ['websocket' => ['subprotocols' => ['bad protocol']]],
            ['websocket' => ['subprotocols' => ['chat', 'chat']]],
            ['websocket' => ['auto_pong' => 'yes']],
            ['websocket' => ['allowed_origins' => 'https://example.com']],
            ['websocket' => ['allowed_origins' => [123]]],
            ['websocket' => ['allowed_origins' => ['']]],
            ['websocket' => ['allowed_origins' => ['https://example.com/path']]],
            ['websocket' => ['tls_verify_peer' => 'yes']],
            ['websocket' => ['tls_verify_peer_name' => 1]],
            ['websocket' => ['tls_ca_file' => 123]],
            ['websocket' => ['tls_ca_file' => '']],
            ['websocket' => ['tls_peer_name' => 123]],
            ['websocket' => ['tls_peer_name' => '']],
            ['websocket' => ['tls_allow_self_signed' => 'yes']],
            ['websocket' => ['tls' => ['verify_peer' => 'yes']]],
            ['websocket' => ['timeout' => '2']],
            ['websocket' => ['timeout' => -1]],
            ['websocket' => ['timeout' => INF]],
        ];

        foreach ($cases as $config) {
            $app = new Application($this->tempDirectory(), new Config($config), new Env());
            $app->register(new WebSocketServiceProvider());

            try {
                $app->boot();
                $app->get(WebSocketOptions::class);
                $app->get(WebSocketServer::class);
                $app->get(WebSocketClientFactory::class);
                self::fail('Expected WebSocketException for config: ' . json_encode($config));
            } catch (WebSocketException) {
                $this->addToAssertionCount(1);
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
