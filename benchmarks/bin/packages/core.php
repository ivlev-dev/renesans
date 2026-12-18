<?php

declare(strict_types=1);

namespace Renesans\Benchmarks\Core;

use Attribute;
use DateTimeImmutable;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface as ServerRequestHandlerInterface;
use Renesans\Application\AbstractServiceProvider;
use Renesans\Application\Application;
use Renesans\Config\Config;
use Renesans\Config\Dotenv;
use Renesans\Config\Env;
use Renesans\Console\AbstractCommand;
use Renesans\Console\Console;
use Renesans\Console\Input;
use Renesans\Console\InputArgument;
use Renesans\Console\InputDefinition;
use Renesans\Console\InputOption;
use Renesans\Console\Output;
use Renesans\Coroutine\Coroutine;
use Renesans\Coroutine\Deferred;
use Renesans\Coroutine\Future;
use Renesans\DI\AsyncDisposableInterface;
use Renesans\DI\Container;
use Renesans\DI\Lifetime;
use Renesans\Dns\DnsCodec;
use Renesans\Dns\Message as DnsMessage;
use Renesans\Dns\MxRecord;
use Renesans\Dns\Question;
use Renesans\Dns\RecordClass;
use Renesans\Dns\RecordType;
use Renesans\Dns\ResourceRecord;
use Renesans\Dns\TxtRecord;
use Renesans\EventLoop\Loop;
use Renesans\Http\HttpServerOptions;
use Renesans\Http\Internal\ConnectionReader;
use Renesans\Http\Internal\HttpRequestParser;
use Renesans\Http\Internal\ResponseSerializer;
use Renesans\Http\Message\Request;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\Http\Message\Stream;
use Renesans\Http\Message\Uri;
use Renesans\Http\MiddlewareDispatcher;
use Renesans\Http\Router;
use Renesans\Http2\Flags;
use Renesans\Http2\Frame;
use Renesans\Http2\FrameCodec as Http2FrameCodec;
use Renesans\Http2\FrameParser as Http2FrameParser;
use Renesans\Http2\FrameType;
use Renesans\Http2\Hpack\HpackDecoder;
use Renesans\Http2\Hpack\HpackEncoder;
use Renesans\Logger\LineFormatter;
use Renesans\Logger\LogRecord;
use Renesans\Logger\Logger;
use Renesans\Logger\StreamHandler;
use Renesans\Reflection\ReflectionCache;
use Renesans\Server\Connection;
use Renesans\Server\ServerOptions;
use Renesans\StateMachine\StateMachine;
use Renesans\StateMachine\TransitionContext;
use Renesans\WebSocket\Internal\FrameCodec as WebSocketFrameCodec;
use Renesans\WebSocket\Internal\FrameParser as WebSocketFrameParser;
use Renesans\WebSocket\Opcode;
use Throwable;

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 3) . '/vendor/autoload.php';

#[Attribute(Attribute::TARGET_ALL | Attribute::IS_REPEATABLE)]
final class BenchMarker
{
    public function __construct(public string $name, public int $priority = 0)
    {
    }
}

class BenchReflectionBase
{
    public function baseMethod(int $x): string
    {
        return (string) $x;
    }
}

#[BenchMarker('service', priority: 5)]
#[BenchMarker('secondary')]
final class BenchReflectionFixture extends BenchReflectionBase
{
    public const string VERSION = '1';

    private string $privateProp = 'x';

    public int $count = 3;

    public ?string $label = null;

    public function __construct(
        public readonly string $id = 'id',
        protected int $priority = 1,
        private array $options = ['a' => 1],
    ) {
    }

    #[BenchMarker('method', priority: 2)]
    public function process(int $a, string $b = 'x'): array
    {
        return [$a, $b];
    }

    public function other(bool $flag): void
    {
    }
}

interface DiLoggerInterface
{
    public function log(string $message): void;
}

final class DiLogger implements DiLoggerInterface
{
    public function log(string $message): void
    {
    }
}

final class DiSimple
{
}

final class DiWithDeps
{
    public function __construct(
        public readonly DiLoggerInterface $logger,
        public readonly DiSimple $simple,
    ) {
    }
}

final class DiInvokeTarget
{
    public function handle(DiLoggerInterface $logger, DiSimple $simple, string $suffix = '?'): string
    {
        return $suffix;
    }
}

final class DiBenchAsyncDisposable implements AsyncDisposableInterface
{
    public function disposeAsync(): Future
    {
        $loop = Loop::get();
        $deferred = new Deferred($loop);
        $loop->queue(static function () use ($deferred): void {
            $deferred->resolve(null);
        });

        return $deferred->getFuture();
    }
}

final class BenchProviderA extends AbstractServiceProvider
{
    public function register(Application $app): void
    {
        $app->getContainer()->value('bench.provider.a', 'a');
    }
}

final class BenchProviderB extends AbstractServiceProvider
{
    public function register(Application $app): void
    {
        $app->getContainer()->value('bench.provider.b', 'b');
    }
}

final class BenchProviderC extends AbstractServiceProvider
{
    public function register(Application $app): void
    {
        $app->getContainer()->value('bench.provider.c', 'c');
    }
}

final class BenchGreetCommand extends AbstractCommand
{
    public function name(): string
    {
        return 'greet';
    }

    public function description(): string
    {
        return 'Greet someone';
    }

    public function configure(InputDefinition $definition): void
    {
        $definition->addArgument(new InputArgument('name', 'Person', false, 'world'));
        $definition->addOption(new InputOption('verbose', 'v', InputOption::VALUE_NONE, 'Verbose'));
        $definition->addOption(new InputOption('times', 't', InputOption::VALUE_REQUIRED, 'Times', 1));
        $definition->addOption(new InputOption('tag', 'T', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Tag'));
    }

    public function execute(Input $input, Output $output): int
    {
        $times = (int) $input->getOption('times');

        if ($times < 1) {
            $times = 1;
        }

        for ($i = 0; $i < $times; $i++) {
            $output->writeln('Hello, ' . (string) $input->getArgument('name') . '!');
        }

        return 0;
    }
}

ini_set('display_errors', '0');
error_reporting(E_ALL);

$quick = in_array('--quick', $argv, true);
$budget = $quick ? 0.12 : 0.4;
$warmup = 100;

$emit = static function (array $record): void {
    echo json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
};

$runBench = static function (string $name, string $package, string $notes, callable $factory) use ($budget, $warmup, $emit): void {
    try {
        $operation = $factory();

        if (!is_callable($operation)) {
            throw new \RuntimeException('Benchmark factory did not return a callable');
        }

        for ($i = 0; $i < $warmup; $i++) {
            $operation();
        }

        $ops = 0;
        $elapsedNs = 0;
        $chunk = 64;

        while ($elapsedNs < (int) ($budget * 1_000_000_000)) {
            $start = hrtime(true);

            for ($i = 0; $i < $chunk; $i++) {
                $operation();
            }

            $elapsedNs += hrtime(true) - $start;
            $ops += $chunk;
            $chunk = min($chunk * 2, 262144);
        }

        $seconds = $elapsedNs / 1_000_000_000;
        $opsPerSec = $seconds > 0.0 ? $ops / $seconds : 0.0;

        $emit([
            'benchmark' => $name,
            'package' => $package,
            'ops' => $ops,
            'seconds' => $seconds,
            'ops_per_sec' => $opsPerSec,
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

$runCoroutineBench = static function (string $name, string $package, string $notes, callable $factory) use ($budget, $warmup, $emit): void {
    try {
        $operation = $factory();

        if (!is_callable($operation)) {
            throw new \RuntimeException('Benchmark factory did not return a callable');
        }

        $record = null;
        $error = null;
        $done = false;
        $loop = Loop::get();

        Coroutine::create(static function () use ($operation, $name, $package, $notes, $budget, $warmup, $emit, &$record, &$error, &$done): void {
            try {
                for ($i = 0; $i < $warmup; $i++) {
                    $operation();
                }

                $ops = 0;
                $elapsedNs = 0;
                $chunk = 64;

                while ($elapsedNs < (int) ($budget * 1_000_000_000)) {
                    $start = hrtime(true);

                    for ($i = 0; $i < $chunk; $i++) {
                        $operation();
                    }

                    $elapsedNs += hrtime(true) - $start;
                    $ops += $chunk;
                    $chunk = min($chunk * 2, 262144);
                }

                $seconds = $elapsedNs / 1_000_000_000;
                $record = [
                    'benchmark' => $name,
                    'package' => $package,
                    'ops' => $ops,
                    'seconds' => $seconds,
                    'ops_per_sec' => $seconds > 0.0 ? $ops / $seconds : 0.0,
                    'rtt_avg_ms' => null,
                    'rtt_p99_ms' => null,
                    'memory_peak_bytes' => memory_get_peak_usage(true),
                    'notes' => $notes,
                ];
            } catch (Throwable $caught) {
                $error = $caught;
            } finally {
                $done = true;
            }
        });

        while (!$done) {
            if (!$loop->runOnce()) {
                break;
            }
        }

        if ($error !== null) {
            throw $error;
        }

        if ($record === null) {
            throw new \RuntimeException('Coroutine benchmark did not complete');
        }

        $emit($record);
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

$runBench('reflection_class_cold', 'reflection', 'new ReflectionCache()->class(fixture) with attributes/methods/properties', static function (): callable {
    return static function (): void {
        (new ReflectionCache())->class(BenchReflectionFixture::class);
    };
});

$runBench('reflection_class_warm', 'reflection', 'cached ReflectionCache::class(fixture)', static function (): callable {
    $cache = new ReflectionCache();
    $cache->class(BenchReflectionFixture::class);

    return static function () use ($cache): void {
        $cache->class(BenchReflectionFixture::class);
    };
});

$runBench('reflection_method_warm', 'reflection', 'cached ReflectionCache::method(fixture, process)', static function (): callable {
    $cache = new ReflectionCache();
    $cache->method(BenchReflectionFixture::class, 'process');

    return static function () use ($cache): void {
        $cache->method(BenchReflectionFixture::class, 'process');
    };
});

$runBench('di_singleton_get', 'di', 'Container singleton with autowired interface dependency', static function (): callable {
    $container = new Container();
    $container->singleton(DiLoggerInterface::class, DiLogger::class);
    $container->singleton(DiWithDeps::class);
    $container->get(DiWithDeps::class);

    return static function () use ($container): void {
        $container->get(DiWithDeps::class);
    };
});

$runBench('di_transient_get', 'di', 'Container transient with singleton dependency', static function (): callable {
    $container = new Container();
    $container->singleton(DiLoggerInterface::class, DiLogger::class);
    $container->transient('bench.transient', DiWithDeps::class);
    $container->get('bench.transient');

    return static function () use ($container): void {
        $container->get('bench.transient');
    };
});

$runBench('di_autowire_get', 'di', 'Container unregistered no-arg class autowiring', static function (): callable {
    $container = new Container();
    $container->get(DiSimple::class);

    return static function () use ($container): void {
        $container->get(DiSimple::class);
    };
});

$runBench('di_invoke_closure', 'di', 'Container::invoke closure with 2 autowired deps and default string', static function (): callable {
    $container = new Container();
    $container->singleton(DiLoggerInterface::class, DiLogger::class);
    $container->singleton(DiSimple::class);
    $closure = static function (DiLoggerInterface $logger, DiSimple $simple, string $suffix = '!'): string {
        return $suffix;
    };
    $container->invoke($closure);

    return static function () use ($container, $closure): void {
        $container->invoke($closure);
    };
});

$runBench('di_invoke_method', 'di', 'Container::invoke [$target, handle] with autowired deps', static function (): callable {
    $container = new Container();
    $container->singleton(DiLoggerInterface::class, DiLogger::class);
    $container->singleton(DiSimple::class);
    $target = new DiInvokeTarget();
    $container->invoke([$target, 'handle']);

    return static function () use ($container, $target): void {
        $container->invoke([$target, 'handle']);
    };
});

$runBench('di_scoped_get', 'di', 'cached scoped service lookup in root scope', static function (): callable {
    $container = new Container();
    $container->scoped('bench.scoped', DiSimple::class);
    $container->get('bench.scoped');

    return static function () use ($container): void {
        $container->get('bench.scoped');
    };
});

$runBench('di_with_scope', 'di', 'Container::withScope empty callback outside coroutine', static function (): callable {
    $container = new Container();

    return static function () use ($container): void {
        $container->withScope(static fn (): int => 42);
    };
});

$runCoroutineBench('di_with_scope_coroutine', 'di', 'Container::withScope empty callback inside coroutine', static function (): callable {
    $container = new Container();

    return static function () use ($container): void {
        $container->withScope(static fn (): int => 42);
    };
});

$runCoroutineBench('di_with_scope_async_service_ready', 'di', 'Container::withScope inside coroutine with settled scoped async factory', static function (): callable {
    $container = new Container();
    $container->factory(
        'bench.async.scoped.ready',
        static function (): Future {
            $deferred = new Deferred();
            $deferred->resolve(new \stdClass());

            return $deferred->getFuture();
        },
        Lifetime::Scoped,
    );

    return static function () use ($container): void {
        $container->withScope(static function () use ($container): void {
            $container->get('bench.async.scoped.ready');
        });
    };
});

$runCoroutineBench('di_with_scope_async_service', 'di', 'Container::withScope inside coroutine awaiting scoped async factory', static function (): callable {
    $container = new Container();
    $container->factory(
        'bench.async.scoped',
        static function (): Future {
            $loop = Loop::get();
            $deferred = new Deferred($loop);
            $loop->queue(static function () use ($deferred): void {
                $deferred->resolve(new \stdClass());
            });

            return $deferred->getFuture();
        },
        Lifetime::Scoped,
    );

    return static function () use ($container): void {
        $container->withScope(static function () use ($container): void {
            $container->get('bench.async.scoped');
        });
    };
});

$runBench('di_with_scope_return_future', 'di', 'Container::withScope outside coroutine awaiting returned Future', static function (): callable {
    $container = new Container();

    return static function () use ($container): void {
        $container->withScope(static function (): Future {
            $loop = Loop::get();
            $deferred = new Deferred($loop);
            $loop->queue(static function () use ($deferred): void {
                $deferred->resolve(42);
            });

            return $deferred->getFuture();
        });
    };
});

$runBench('di_with_scope_async_dispose', 'di', 'Container::withScope outside coroutine awaiting async disposal', static function (): callable {
    $container = new Container();
    $container->scoped('bench.async.disposable', DiBenchAsyncDisposable::class);

    return static function () use ($container): void {
        $container->withScope(static function () use ($container): void {
            $container->get('bench.async.disposable');
        });
    };
});

$runBench('config_get_nested', 'config', 'Config::get 5-level nested key', static function (): callable {
    $config = new Config([
        'app' => ['name' => 'bench', 'env' => 'testing'],
        'database' => [
            'default' => 'mysql',
            'connections' => [
                'mysql' => [
                    'host' => '127.0.0.1',
                    'port' => 3306,
                    'options' => ['charset' => 'utf8mb4', 'timeout' => 5, 'strict' => true],
                ],
            ],
        ],
    ]);

    return static function () use ($config): void {
        $config->get('database.connections.mysql.options.charset');
    };
});

$runBench('config_has_nested', 'config', 'Config::has 5-level nested key', static function (): callable {
    $config = new Config([
        'app' => ['name' => 'bench', 'env' => 'testing'],
        'database' => [
            'default' => 'mysql',
            'connections' => [
                'mysql' => [
                    'host' => '127.0.0.1',
                    'port' => 3306,
                    'options' => ['charset' => 'utf8mb4', 'timeout' => 5, 'strict' => true],
                ],
            ],
        ],
    ]);

    return static function () use ($config): void {
        $config->has('database.connections.mysql.options.charset');
    };
});

$runBench('config_set_nested', 'config', 'Config::set 5-level nested key', static function (): callable {
    $config = new Config(['database' => ['connections' => ['mysql' => ['options' => []]]]]);

    return static function () use ($config): void {
        $config->set('database.connections.mysql.options.timeout', 10);
    };
});

$runBench('config_dotenv_parse', 'config', 'Dotenv::parse 28-line fixture with quotes/comments/interpolation', static function (): callable {
    $contents = implode("\n", [
        'APP_NAME=Renesans',
        'APP_ENV=production',
        'APP_DEBUG=false',
        'APP_URL=http://localhost',
        'APP_PORT=8080',
        'DB_CONNECTION=mysql',
        'DB_HOST=127.0.0.1',
        'DB_PORT=3306',
        'DB_DATABASE=app',
        'DB_USERNAME=root',
        'DB_PASSWORD="secret value"',
        "DB_CHARSET='utf8mb4'",
        'CACHE_DRIVER=redis',
        'CACHE_PREFIX=${APP_NAME}_cache',
        'QUOTED="line1\\nline2 ${APP_ENV}"',
        "SINGLE='literal value'",
        'ESCAPED_DOLLAR="price \\$5"',
        'INLINE=value # trailing comment',
        'EMPTY=',
        '# comment line',
        'export EXPORTED=yes',
        'MAIL_MAILER=smtp',
        'MAIL_HOST=localhost',
        'MAIL_PORT=1025',
        'MAIL_FROM=test@example.com',
        'QUEUE_CONNECTION=sync',
        'LOG_CHANNEL=stack',
        'LOG_LEVEL=info',
    ]);

    return static function () use ($contents): void {
        Dotenv::parse($contents);
    };
});

$runBench('config_env_from_globals', 'config', 'Env::fromGlobals with current process environment', static function (): callable {
    return static function (): void {
        Env::fromGlobals();
    };
});

$runBench('config_env_with', 'config', 'Env::with 8 values over 12-value base', static function (): callable {
    $env = new Env([
        'APP_ENV' => 'testing',
        'APP_DEBUG' => '1',
        'APP_NAME' => 'Renesans',
        'APP_URL' => 'http://localhost',
        'DB_HOST' => '127.0.0.1',
        'DB_PORT' => '3306',
        'DB_DATABASE' => 'app',
        'DB_USERNAME' => 'root',
        'CACHE_DRIVER' => 'redis',
        'QUEUE_CONNECTION' => 'sync',
        'LOG_LEVEL' => 'debug',
        'MAIL_HOST' => 'localhost',
    ]);
    $values = [
        'APP_ENV' => 'production',
        'APP_DEBUG' => '0',
        'DB_HOST' => 'db',
        'DB_PASSWORD' => 'secret',
        'REDIS_HOST' => 'redis',
        'REDIS_PORT' => '6379',
        'SESSION_DRIVER' => 'file',
        'LOG_CHANNEL' => 'stack',
    ];

    return static function () use ($env, $values): void {
        $env->with($values);
    };
});

$runBench('application_create', 'application', 'new Application with empty nonexistent base path', static function (): callable {
    $basePath = sys_get_temp_dir() . '/renesans-bench-application-unused';

    return static function () use ($basePath): void {
        new Application($basePath);
    };
});

$runBench('application_boot_providers', 'application', 'create Application + register 3 providers + boot (creation included)', static function (): callable {
    $basePath = sys_get_temp_dir() . '/renesans-bench-application-unused';

    return static function () use ($basePath): void {
        $app = new Application($basePath);
        $app->register(new BenchProviderA());
        $app->register(new BenchProviderB());
        $app->register(new BenchProviderC());
        $app->boot();
    };
});

$runBench('console_parse_definition', 'console', 'InputDefinition::parse 2 options + array option + argument', static function (): callable {
    $definition = new InputDefinition();
    $definition->addArgument(new InputArgument('name', 'Person', false, 'world'));
    $definition->addOption(new InputOption('verbose', 'v', InputOption::VALUE_NONE, 'Verbose'));
    $definition->addOption(new InputOption('times', 't', InputOption::VALUE_REQUIRED, 'Times', 1));
    $definition->addOption(new InputOption('tag', 'T', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Tag'));
    $tokens = ['Alice', '-v', '--times=3', '--tag=one', '-Ttwo'];

    return static function () use ($definition, $tokens): void {
        $definition->parse($tokens);
    };
});

$runBench('console_run_command', 'console', 'Console::run greet command with Output in php://memory', static function (): callable {
    $console = new Console();
    $console->add(new BenchGreetCommand());
    $stream = fopen('php://memory', 'r+b');

    if ($stream === false) {
        throw new \RuntimeException('Unable to open memory stream');
    }

    $output = new Output($stream, $stream);
    $argv = ['console', 'greet', 'Alice', '-v', '--times=2', '-Tone', '-T', 'two'];

    return static function () use ($console, $output, $stream, $argv): void {
        ftruncate($stream, 0);
        rewind($stream);
        $console->run($argv, $output);
    };
});

$runBench('logger_stream_info', 'logger', 'Logger + StreamHandler(php://memory) + LineFormatter with context', static function (): callable {
    $stream = fopen('php://memory', 'r+b');

    if ($stream === false) {
        throw new \RuntimeException('Unable to open memory stream');
    }

    $logger = new Logger('bench', [new StreamHandler($stream)]);
    $context = ['id' => 42, 'path' => '/api/items', 'user' => ['id' => 7, 'role' => 'admin']];

    return static function () use ($logger, $context): void {
        $logger->info('request handled id={id} path={path}', $context);
    };
});

$runBench('logger_line_format_context', 'logger', 'LineFormatter::format prebuilt LogRecord with nested context', static function (): callable {
    $formatter = new LineFormatter();
    $record = new LogRecord(
        'app',
        'info',
        'User {id} logged in',
        ['id' => 42, 'user' => ['name' => 'alice', 'roles' => ['admin', 'editor']]],
        new DateTimeImmutable('2026-01-01T00:00:00Z'),
    );

    return static function () use ($formatter, $record): void {
        $formatter->format($record);
    };
});

$runBench('state_machine_fire_guard_action', 'state-machine', 'fire alternating idle<->busy transitions with guard + action', static function (): callable {
    $counter = 0;
    $machine = StateMachine::define('idle')
        ->state('idle')
        ->onEnter('idle', static function (TransitionContext $context) use (&$counter): void {
            $counter++;
        })
        ->state('busy')
        ->onEnter('busy', static function (TransitionContext $context) use (&$counter): void {
            $counter++;
        })
        ->transition(
            'idle',
            'busy',
            'tick',
            static fn (TransitionContext $context): bool => $context->payload !== null,
            static function (TransitionContext $context) use (&$counter): void {
                $counter++;
            },
        )
        ->transition(
            'busy',
            'idle',
            'tick',
            static fn (TransitionContext $context): bool => $context->payload !== null,
            static function (TransitionContext $context) use (&$counter): void {
                $counter++;
            },
        )
        ->build();

    return static function () use ($machine): void {
        $machine->fire('tick', 1);
    };
});

$runBench('http2_frame_codec_roundtrip', 'http2', 'encode+decode batch of DATA/HEADERS/SETTINGS/PING/WINDOW_UPDATE frames', static function (): callable {
    $frames = [
        new Frame(FrameType::DATA->value, Flags::END_STREAM, 1, str_repeat('d', 512)),
        new Frame(FrameType::HEADERS->value, Flags::END_HEADERS, 1, str_repeat('h', 128)),
        new Frame(FrameType::SETTINGS->value, 0, 0, "\x00\x03\x00\x00\x00\x64"),
        new Frame(FrameType::PING->value, 0, 0, '12345678'),
        new Frame(FrameType::WINDOW_UPDATE->value, 0, 1, pack('N', 65535)),
    ];

    return static function () use ($frames): void {
        foreach ($frames as $frame) {
            Http2FrameCodec::decode(Http2FrameCodec::encode($frame));
        }
    };
});

$runBench('http2_frame_parser_push', 'http2', 'FrameParser::push buffered batch of 5 typical frames', static function (): callable {
    $frames = [
        new Frame(FrameType::DATA->value, Flags::END_STREAM, 1, str_repeat('d', 512)),
        new Frame(FrameType::HEADERS->value, Flags::END_HEADERS, 1, str_repeat('h', 128)),
        new Frame(FrameType::SETTINGS->value, 0, 0, "\x00\x03\x00\x00\x00\x64"),
        new Frame(FrameType::PING->value, 0, 0, '12345678'),
        new Frame(FrameType::WINDOW_UPDATE->value, 0, 1, pack('N', 65535)),
    ];
    $wire = '';

    foreach ($frames as $frame) {
        $wire .= Http2FrameCodec::encode($frame);
    }

    $parser = new Http2FrameParser();

    return static function () use ($parser, $wire): void {
        $parser->push($wire);
    };
});

$runBench('http2_hpack_roundtrip', 'http2', 'HpackEncoder+HpackDecoder 8 typical headers, persistent dynamic tables', static function (): callable {
    $headers = [
        [':method', 'GET'],
        [':scheme', 'https'],
        [':path', '/api/v1/items?page=2&sort=desc'],
        [':authority', 'example.com'],
        ['user-agent', 'RenesansBench/1.0'],
        ['accept', 'application/json'],
        ['accept-encoding', 'gzip, deflate, br'],
        ['content-type', 'application/json'],
    ];
    $encoder = new HpackEncoder();
    $decoder = new HpackDecoder();

    return static function () use ($encoder, $decoder, $headers): void {
        $decoder->decode($encoder->encode($headers));
    };
});

$runBench('dns_codec_query_roundtrip', 'dns', 'DnsCodec encode+decode query with EDNS0 OPT additional', static function (): callable {
    $query = DnsMessage::query('api.example.com', RecordType::A, true, 0x1234);
    $query->additionals[] = new ResourceRecord('', RecordType::OPT, 0, '', 1232);

    return static function () use ($query): void {
        DnsCodec::decode(DnsCodec::encode($query));
    };
});

$runBench('dns_codec_response_roundtrip', 'dns', 'DnsCodec encode+decode response with A/AAAA/MX/TXT answers and OPT', static function (): callable {
    $response = new DnsMessage(
        id: 0x1234,
        qr: true,
        aa: true,
        rd: true,
        ra: true,
        questions: [new Question('example.com', RecordType::A)],
        answers: [
            new ResourceRecord('example.com', RecordType::A, 300, '192.0.2.10'),
            new ResourceRecord('example.com', RecordType::AAAA, 300, '2001:db8::10'),
            new ResourceRecord('example.com', RecordType::MX, 600, new MxRecord(10, 'mail.example.com')),
            new ResourceRecord('example.com', RecordType::TXT, 60, new TxtRecord(['v=spf1 -all', 'google-site-verification=abc'])),
        ],
        authorities: [
            new ResourceRecord('example.com', RecordType::NS, 3600, 'ns1.example.com'),
        ],
        additionals: [
            new ResourceRecord('', RecordType::OPT, 0, '', 1232),
        ],
    );

    return static function () use ($response): void {
        DnsCodec::decode(DnsCodec::encode($response));
    };
});

$runBench('websocket_frame_roundtrip_unmasked', 'websocket', 'FrameCodec encode + FrameParser push unmasked Text 256-byte frame', static function (): callable {
    $payload = str_repeat('abcdefgh', 32);
    $parser = new WebSocketFrameParser(false);

    return static function () use ($payload, $parser): void {
        $parser->push(WebSocketFrameCodec::encode(Opcode::Text, $payload, true, false));
    };
});

$runBench('websocket_frame_roundtrip_masked', 'websocket', 'FrameCodec encode + FrameParser push masked Binary 256-byte frame, fixed mask key', static function (): callable {
    $payload = str_repeat('abcdefgh', 32);
    $parser = new WebSocketFrameParser(true);

    return static function () use ($payload, $parser): void {
        $parser->push(WebSocketFrameCodec::encode(Opcode::Binary, $payload, true, true, "\x01\x02\x03\x04"));
    };
});

$runBench('http_message_request_create', 'http-message', 'new Request with Uri string, 5 headers and JSON body', static function (): callable {
    $headers = [
        'Host' => 'example.com',
        'User-Agent' => 'RenesansBench/1.0',
        'Accept' => 'application/json',
        'Content-Type' => 'application/json',
        'X-Request-Id' => 'abc-123',
    ];
    $body = '{"name":"widget","count":3}';

    return static function () use ($headers, $body): void {
        new Request('POST', 'https://example.com/api/v1/items?page=2&sort=desc', $headers, $body);
    };
});

$runBench('http_message_response_create', 'http-message', 'new Response with 4 headers and body', static function (): callable {
    $headers = [
        'Content-Type' => 'application/json',
        'Cache-Control' => 'no-cache',
        'X-Request-Id' => 'abc-123',
        'Vary' => 'Accept-Encoding',
    ];
    $body = '{"ok":true,"items":[1,2,3]}';

    return static function () use ($headers, $body): void {
        new Response(200, $headers, $body);
    };
});

$runBench('http_message_with_header', 'http-message', 'Response::withHeader adding header (clone path)', static function (): callable {
    $base = new Response(200, ['Content-Type' => 'application/json'], '{"ok":true}');

    return static function () use ($base): void {
        $base->withHeader('X-Request-Id', 'abc-123');
    };
});

$runBench('http_message_uri_parse', 'http-message', 'new Uri full URI with userinfo, port, path, query, fragment', static function (): callable {
    return static function (): void {
        new Uri('https://user:pass@example.com:8080/a/b/c?x=1&y=2#frag');
    };
});

$runBench('http_message_stream_small', 'http-message', 'new Stream + getContents for 64-byte string body', static function (): callable {
    $body = str_repeat('a', 64);

    return static function () use ($body): void {
        (new Stream($body))->getContents();
    };
});

$runBench('http_message_stream_large', 'http-message', 'new Stream + getContents for 64 KiB string body', static function (): callable {
    $body = str_repeat('a', 65536);

    return static function () use ($body): void {
        (new Stream($body))->getContents();
    };
});

$runBench('http_router_add_route', 'http', 'new Router + addRoute dynamic regex route (construction included)', static function (): callable {
    $handler = static fn (): ResponseInterface => new Response(200, [], 'ok');

    return static function () use ($handler): void {
        $router = new Router();
        $router->addRoute('GET', '/users/{id:\d+}/posts/{slug}', $handler);
    };
});

$runBench('http_router_dispatch_static', 'http', 'Router::handle static GET /health among 4 routes', static function (): callable {
    $response = new Response(200, ['Content-Type' => 'text/plain'], 'ok');
    $handler = static fn (ServerRequestInterface $request): ResponseInterface => $response;
    $router = new Router();
    $router->get('/health', $handler);
    $router->get('/api/items', $handler);
    $router->post('/api/items', $handler);
    $router->get('/api/users/{id}', $handler);
    $request = new ServerRequest('GET', 'http://localhost/health');

    return static function () use ($router, $request): void {
        $router->handle($request);
    };
});

$runBench('http_router_dispatch_dynamic', 'http', 'Router::handle dynamic GET /api/users/42 among 4 routes', static function (): callable {
    $response = new Response(200, ['Content-Type' => 'text/plain'], 'ok');
    $handler = static fn (ServerRequestInterface $request): ResponseInterface => $response;
    $router = new Router();
    $router->get('/health', $handler);
    $router->get('/api/items', $handler);
    $router->post('/api/items', $handler);
    $router->get('/api/users/{id}', $handler);
    $request = new ServerRequest('GET', 'http://localhost/api/users/42');

    return static function () use ($router, $request): void {
        $router->handle($request);
    };
});

$runBench('http_middleware_dispatch', 'http', 'MiddlewareDispatcher cached pipeline with 3 callable middlewares + handler', static function (): callable {
    $response = new Response(200, ['Content-Type' => 'text/plain'], 'ok');
    $middleware = static fn (ServerRequestInterface $request, ServerRequestHandlerInterface $next): ResponseInterface => $next->handle($request);
    $dispatcher = (new MiddlewareDispatcher(static fn (ServerRequestInterface $request): ResponseInterface => $response))
        ->withMiddleware($middleware, $middleware, $middleware);
    $request = new ServerRequest('GET', 'http://localhost/test');

    return static function () use ($dispatcher, $request): void {
        $dispatcher->handle($request);
    };
});

$runBench('http_request_parse', 'http', 'HttpRequestParser::parse synthetic POST with 5 headers and JSON body', static function (): callable {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

    if ($pair === false) {
        throw new \RuntimeException('Unable to create socket pair');
    }

    $connection = new Connection(1, $pair[0], '127.0.0.1:54321', '127.0.0.1:8080', new ServerOptions(), Loop::get());
    $options = new HttpServerOptions();
    $parser = new HttpRequestParser($options);
    $raw = "POST /api/items?x=1&y=two HTTP/1.1\r\n"
        . "Host: example.com\r\n"
        . "User-Agent: RenesansBench/1.0\r\n"
        . "Accept: application/json\r\n"
        . "Content-Type: application/json\r\n"
        . "Content-Length: 15\r\n"
        . "\r\n"
        . '{"name":"test"}';

    return static function () use ($pair, $connection, $parser, $raw): void {
        fwrite($pair[1], $raw);
        $parser->parse(new ConnectionReader($connection, 8192), $connection);
    };
});

$runBench('http_response_serialize', 'http', 'ResponseSerializer::send known-length 200 JSON response with Date header', static function (): callable {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

    if ($pair === false) {
        throw new \RuntimeException('Unable to create socket pair');
    }

    stream_set_blocking($pair[1], false);
    $connection = new Connection(2, $pair[0], '127.0.0.1:54321', '127.0.0.1:8080', new ServerOptions(), Loop::get());
    $options = new HttpServerOptions();
    $response = new Response(
        200,
        ['Content-Type' => 'application/json', 'X-Request-Id' => 'abc-123', 'Cache-Control' => 'no-cache'],
        '{"ok":true,"items":[1,2,3]}',
    );

    return static function () use ($pair, $connection, $options, $response): void {
        fread($pair[1], 65536);
        ResponseSerializer::send($response, $options, $connection, 'GET', '1.1', []);
    };
});
