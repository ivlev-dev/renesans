<?php

declare(strict_types=1);

use Renesans\Cache\CacheItemPool;
use Renesans\Cache\SimpleCache;
use Renesans\Cache\Store\CacheEntry;
use Renesans\Cache\Store\FileStore;
use Renesans\Cache\Store\MemoryStore;
use Renesans\Cache\Store\RedisStore;
use Renesans\Cache\Store\StoreInterface;
use Renesans\Coroutine\Coroutine;
use Renesans\Coroutine\Future;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Redis\Internal\RespDecoder;
use Renesans\Redis\Internal\RespEncoder;
use Renesans\Redis\RedisClient;
use Renesans\Redis\RedisConnection;
use Renesans\Redis\RedisOptions;
use Renesans\Redis\RedisPoolOptions;
use Time\Duration;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\await;

ini_set('display_errors', 'stderr');

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 3) . '/vendor/autoload.php';

final class RedisCacheBench
{
    private const EPSILON = 1.0e-9;

    private bool $quick;

    private string $package = 'redis';

    public function __construct(array $argv)
    {
        $this->quick = in_array('--quick', array_slice($argv, 1), true);
    }

    public function run(): void
    {
        $this->runRespEncode();
        $this->runRespDecode();

        $options = self::redisOptions();
        $configError = self::redisConfigError();
        $available = $configError === null && self::redisAvailable($options);

        if ($available) {
            $this->runRedisCommand($options);
            $this->runRedisPipeline($options);
            $this->runRedisMulti($options);
            $this->runRedisPoolConcurrent($options);
        } else {
            $reason = $configError ?? 'Redis is not available on ' . $options->host . ':' . $options->port;

            foreach (['redis_command', 'redis_pipeline', 'redis_multi', 'redis_pool_concurrent'] as $name) {
                $this->skip($name, 'redis', $reason);
            }
        }

        $this->package = 'cache';
        $this->runCacheMemoryPsr6();
        $this->runCacheMemoryPsr16();
        $this->runCacheFilePsr6();
        $this->runCacheItemTtl();
        $this->runCacheKeyValidation();
        $this->runCacheRedisPsr16($options, $available, $configError);
    }

    private function runRespEncode(): void
    {
        try {
            $commands = [
                ['SET', 'renesans:bench:key:123456', 'value-abcdefghijklmnopqrstuvwxyz'],
                ['GET', 'renesans:bench:key:123456'],
                ['DEL', 'renesans:bench:key:123456'],
                ['HSET', 'renesans:bench:hash:1', 'field', 'value'],
                ['INCR', 'renesans:bench:counter'],
                ['EXPIRE', 'renesans:bench:key:123456', 60],
                ['MGET', 'renesans:bench:a', 'renesans:bench:b', 'renesans:bench:c'],
                ['SETEX', 'renesans:bench:ttl', 120, 'payload'],
            ];
            $count = count($commands);
            $iterations = $this->quick ? 100000 : 300000;
            $latencies = [];
            $started = hrtime(true);

            for ($i = 0; $i < $iterations; $i++) {
                foreach ($commands as $command) {
                    $opStarted = hrtime(true);
                    RespEncoder::encodeCommand($command[0], array_slice($command, 1));
                    $latencies[] = (hrtime(true) - $opStarted) / 1_000_000;
                }
            }

            $seconds = (hrtime(true) - $started) / 1_000_000_000;
            $this->emit('redis_resp_encode', 'redis', $iterations * $count, $seconds, $latencies, 'ops=encoded commands; 8 command shapes');
        } catch (\Throwable $error) {
            $this->skip('redis_resp_encode', 'redis', $error->getMessage());
        }
    }

    private function runRespDecode(): void
    {
        try {
            $frames = [
                "*2\r\n$5\r\nvalue\r\n$3\r\n123\r\n",
                "%2\r\n+name\r\n+renesans\r\n+count\r\n:2\r\n",
                "\$11\r\nhello world\r\n",
                ":12345\r\n",
                "+OK\r\n",
                "*3\r\n$3\r\nfoo\r\n:42\r\n_\r\n",
            ];
            $count = count($frames);
            $iterations = $this->quick ? 100000 : 300000;
            $latencies = [];
            $started = hrtime(true);

            for ($i = 0; $i < $iterations; $i++) {
                foreach ($frames as $frame) {
                    $opStarted = hrtime(true);
                    $end = 0;
                    RespDecoder::decode($frame, 0, $end);
                    $latencies[] = (hrtime(true) - $opStarted) / 1_000_000;
                }
            }

            $seconds = (hrtime(true) - $started) / 1_000_000_000;
            $this->emit('redis_resp_decode', 'redis', $iterations * $count, $seconds, $latencies, 'ops=decoded replies; array,map,bulk,int,simple,nested');
        } catch (\Throwable $error) {
            $this->skip('redis_resp_decode', 'redis', $error->getMessage());
        }
    }

    private function runRedisCommand(RedisOptions $options): void
    {
        try {
            $cycles = $this->quick ? 2000 : 6000;
            $result = self::runCoroutine(function () use ($options, $cycles): array {
                $prefix = self::prefix();
                $connection = RedisConnection::connect($options);
                $latencies = [];

                try {
                    $key = $prefix . 'string';
                    $started = hrtime(true);

                    for ($i = 0; $i < $cycles; $i++) {
                        $value = 'value-' . $i;

                        $opStarted = hrtime(true);
                        $connection->command('SET', $key, $value);
                        $latencies[] = (hrtime(true) - $opStarted) / 1_000_000;

                        $opStarted = hrtime(true);
                        $read = $connection->command('GET', $key);
                        $latencies[] = (hrtime(true) - $opStarted) / 1_000_000;

                        if ($read !== $value) {
                            throw new RuntimeException('Redis GET returned unexpected value');
                        }

                        $opStarted = hrtime(true);
                        $connection->command('DEL', $key);
                        $latencies[] = (hrtime(true) - $opStarted) / 1_000_000;
                    }

                    $seconds = (hrtime(true) - $started) / 1_000_000_000;

                    return ['ops' => $cycles * 3, 'seconds' => $seconds, 'latencies' => $latencies];
                } finally {
                    self::cleanupConnection($connection, $prefix);
                }
            });

            $this->emit(
                'redis_command',
                'redis',
                $result['ops'],
                $result['seconds'],
                $result['latencies'],
                'ops=commands; sequential SET/GET/DEL on one connection',
            );
        } catch (\Throwable $error) {
            $this->skip('redis_command', 'redis', $error->getMessage());
        }
    }

    private function runRedisPipeline(RedisOptions $options): void
    {
        try {
            $batches = $this->quick ? 500 : 2000;
            $result = self::runCoroutine(function () use ($options, $batches): array {
                $prefix = self::prefix();
                $connection = RedisConnection::connect($options);
                $latencies = [];

                try {
                    $key = $prefix . 'pipeline';
                    $commands = [];

                    for ($i = 0; $i < 50; $i++) {
                        $commands[] = ['SET', $key, 'value-' . $i];
                        $commands[] = ['GET', $key];
                    }

                    $started = hrtime(true);

                    for ($i = 0; $i < $batches; $i++) {
                        $opStarted = hrtime(true);
                        $results = $connection->pipeline($commands);
                        $elapsedMs = (hrtime(true) - $opStarted) / 1_000_000;

                        if (count($results) !== 100) {
                            throw new RuntimeException('Unexpected pipeline result count');
                        }

                        $latencies[] = $elapsedMs / 100.0;
                    }

                    $seconds = (hrtime(true) - $started) / 1_000_000_000;

                    return ['ops' => $batches * 100, 'seconds' => $seconds, 'latencies' => $latencies];
                } finally {
                    self::cleanupConnection($connection, $prefix);
                }
            });

            $this->emit(
                'redis_pipeline',
                'redis',
                $result['ops'],
                $result['seconds'],
                $result['latencies'],
                'ops=commands; batches of 100 commands; rtt=elapsed/batch size',
            );
        } catch (\Throwable $error) {
            $this->skip('redis_pipeline', 'redis', $error->getMessage());
        }
    }

    private function runRedisMulti(RedisOptions $options): void
    {
        try {
            $transactions = $this->quick ? 800 : 2500;
            $result = self::runCoroutine(function () use ($options, $transactions): array {
                $prefix = self::prefix();
                $connection = RedisConnection::connect($options);
                $latencies = [];

                try {
                    $key = $prefix . 'multi';
                    $started = hrtime(true);

                    for ($i = 0; $i < $transactions; $i++) {
                        $opStarted = hrtime(true);
                        $results = $connection->multi(static function ($transaction) use ($key): void {
                            for ($j = 0; $j < 10; $j++) {
                                $transaction->queue('SET', $key, 'value-' . $j);
                                $transaction->queue('GET', $key);
                            }
                        });
                        $elapsedMs = (hrtime(true) - $opStarted) / 1_000_000;

                        if (count($results) !== 20) {
                            throw new RuntimeException('Unexpected MULTI result count');
                        }

                        $latencies[] = $elapsedMs / 20.0;
                    }

                    $seconds = (hrtime(true) - $started) / 1_000_000_000;

                    return ['ops' => $transactions * 20, 'seconds' => $seconds, 'latencies' => $latencies];
                } finally {
                    self::cleanupConnection($connection, $prefix);
                }
            });

            $this->emit(
                'redis_multi',
                'redis',
                $result['ops'],
                $result['seconds'],
                $result['latencies'],
                'ops=commands; MULTI/EXEC with 20 commands; rtt=elapsed/20',
            );
        } catch (\Throwable $error) {
            $this->skip('redis_multi', 'redis', $error->getMessage());
        }
    }

    private function runRedisPoolConcurrent(RedisOptions $options): void
    {
        try {
            $result = self::runCoroutine(function () use ($options): array {
                $prefix = self::prefix();
                $client = new RedisClient(
                    $options,
                    new RedisPoolOptions(maxConnections: 4, maxIdle: 4, acquireTimeout: 3.0),
                    Loop::get(),
                );

                try {
                    $coroutines = 10;
                    $iterations = $this->quick ? 250 : 800;
                    $latencies = [];
                    $futures = [];
                    $started = hrtime(true);

                    for ($worker = 0; $worker < $coroutines; $worker++) {
                        $futures[] = async(function () use ($client, $prefix, $worker, $iterations, &$latencies): void {
                            $key = $prefix . 'pool:' . $worker;

                            for ($i = 0; $i < $iterations; $i++) {
                                $value = 'value-' . $i;

                                $opStarted = hrtime(true);
                                $client->set($key, $value);
                                $latencies[] = (hrtime(true) - $opStarted) / 1_000_000;

                                $opStarted = hrtime(true);
                                $read = $client->get($key);
                                $latencies[] = (hrtime(true) - $opStarted) / 1_000_000;

                                if ($read !== $value) {
                                    throw new RuntimeException('Pool GET returned unexpected value');
                                }
                            }
                        });
                    }

                    await(Future::all($futures));
                    $seconds = (hrtime(true) - $started) / 1_000_000_000;

                    return [
                        'ops' => $coroutines * $iterations * 2,
                        'seconds' => $seconds,
                        'latencies' => $latencies,
                    ];
                } finally {
                    self::cleanupClient($client, $prefix);
                }
            });

            $this->emit(
                'redis_pool_concurrent',
                'redis',
                $result['ops'],
                $result['seconds'],
                $result['latencies'],
                'ops=commands; 10 coroutines, pool max 4, concurrent SET/GET',
            );
        } catch (\Throwable $error) {
            $this->skip('redis_pool_concurrent', 'redis', $error->getMessage());
        }
    }

    private function runCacheMemoryPsr6(): void
    {
        try {
            $pool = new CacheItemPool(new MemoryStore());
            $cycles = $this->quick ? 100000 : 300000;
            $latencies = [];
            $started = hrtime(true);

            for ($i = 0; $i < $cycles; $i++) {
                $key = 'bench_key_' . ($i & 63);

                $opStarted = hrtime(true);
                $item = $pool->getItem($key);
                $item->set('value');
                $pool->save($item);
                $latencies[] = (hrtime(true) - $opStarted) / 1_000_000;

                $opStarted = hrtime(true);
                $hit = $pool->getItem($key);
                $latencies[] = (hrtime(true) - $opStarted) / 1_000_000;

                if (!$hit->isHit() || $hit->get() !== 'value') {
                    throw new RuntimeException('Memory PSR-6 hit failed');
                }

                $opStarted = hrtime(true);
                $pool->deleteItem($key);
                $latencies[] = (hrtime(true) - $opStarted) / 1_000_000;

                $opStarted = hrtime(true);
                $miss = $pool->getItem($key);
                $latencies[] = (hrtime(true) - $opStarted) / 1_000_000;

                if ($miss->isHit()) {
                    throw new RuntimeException('Memory PSR-6 miss failed');
                }
            }

            $seconds = (hrtime(true) - $started) / 1_000_000_000;
            $this->emit('cache_memory_psr6', 'cache', $cycles * 4, $seconds, $latencies, 'ops=actions; set,get-hit,delete,get-miss');
        } catch (\Throwable $error) {
            $this->skip('cache_memory_psr6', 'cache', $error->getMessage());
        }
    }

    private function runCacheMemoryPsr16(): void
    {
        try {
            $cache = new SimpleCache(new MemoryStore());
            $cycles = $this->quick ? 100000 : 300000;
            $latencies = [];
            $started = hrtime(true);

            for ($i = 0; $i < $cycles; $i++) {
                $key = 'bench_key_' . ($i & 63);

                $opStarted = hrtime(true);
                $cache->set($key, 'value');
                $latencies[] = (hrtime(true) - $opStarted) / 1_000_000;

                $opStarted = hrtime(true);
                $value = $cache->get($key);
                $latencies[] = (hrtime(true) - $opStarted) / 1_000_000;

                if ($value !== 'value') {
                    throw new RuntimeException('Memory PSR-16 hit failed');
                }

                $opStarted = hrtime(true);
                $exists = $cache->has($key);
                $latencies[] = (hrtime(true) - $opStarted) / 1_000_000;

                if (!$exists) {
                    throw new RuntimeException('Memory PSR-16 has failed');
                }

                $opStarted = hrtime(true);
                $values = $cache->getMultiple([$key, 'missing_0', 'missing_1', 'missing_2', 'missing_3', 'missing_4', 'missing_5', 'missing_6', 'missing_7']);
                $latencies[] = (hrtime(true) - $opStarted) / 1_000_000;

                if (($values[$key] ?? null) !== 'value') {
                    throw new RuntimeException('Memory PSR-16 getMultiple failed');
                }
            }

            $seconds = (hrtime(true) - $started) / 1_000_000_000;
            $this->emit('cache_memory_psr16', 'cache', $cycles * 4, $seconds, $latencies, 'ops=actions; set,get-hit,has,getMultiple(9 keys)');
        } catch (\Throwable $error) {
            $this->skip('cache_memory_psr16', 'cache', $error->getMessage());
        }
    }

    private function runCacheFilePsr6(): void
    {
        $directory = sys_get_temp_dir() . '/renesans-bench-cache-' . bin2hex(random_bytes(8));

        try {
            $pool = new CacheItemPool(new FileStore($directory, 'bench'));
            $cycles = $this->quick ? 2000 : 6000;
            $latencies = [];
            $started = hrtime(true);

            for ($i = 0; $i < $cycles; $i++) {
                $key = 'bench_key_' . ($i & 31);

                $opStarted = hrtime(true);
                $item = $pool->getItem($key);
                $item->set('value-' . $i);
                $pool->save($item);
                $latencies[] = (hrtime(true) - $opStarted) / 1_000_000;

                $opStarted = hrtime(true);
                $hit = $pool->getItem($key);
                $latencies[] = (hrtime(true) - $opStarted) / 1_000_000;

                if (!$hit->isHit() || $hit->get() !== 'value-' . $i) {
                    throw new RuntimeException('File PSR-6 hit failed');
                }
            }

            $seconds = (hrtime(true) - $started) / 1_000_000_000;
            $this->emit('cache_file_psr6', 'cache', $cycles * 2, $seconds, $latencies, 'ops=actions; file set,get-hit incl. fsync-free temp+rename');
        } catch (\Throwable $error) {
            $this->skip('cache_file_psr6', 'cache', $error->getMessage());
        } finally {
            self::removeDirectory($directory);
        }
    }

    private function runCacheItemTtl(): void
    {
        try {
            $pool = new CacheItemPool(new MemoryStore());
            $cycles = $this->quick ? 80000 : 250000;
            $latencies = [];
            $started = hrtime(true);

            for ($i = 0; $i < $cycles; $i++) {
                $key = 'bench_ttl_' . ($i & 63);

                $opStarted = hrtime(true);
                $item = $pool->getItem($key);
                $item->set('value')->expiresAfter(60);
                $pool->save($item);
                $latencies[] = (hrtime(true) - $opStarted) / 1_000_000;

                $opStarted = hrtime(true);
                $hit = $pool->getItem($key);
                $latencies[] = (hrtime(true) - $opStarted) / 1_000_000;

                if (!$hit->isHit() || $hit->getExpiresAt() === null) {
                    throw new RuntimeException('TTL PSR-6 hit failed');
                }
            }

            $seconds = (hrtime(true) - $started) / 1_000_000_000;
            $this->emit('cache_item_ttl', 'cache', $cycles * 2, $seconds, $latencies, 'ops=actions; expiresAfter(60)+save, get-hit');
        } catch (\Throwable $error) {
            $this->skip('cache_item_ttl', 'cache', $error->getMessage());
        }
    }

    private function runCacheKeyValidation(): void
    {
        try {
            $store = new class implements StoreInterface {
                public function get(string $key): ?CacheEntry
                {
                    return null;
                }

                public function set(string $key, mixed $value, ?float $expiresAt): void
                {
                }

                public function delete(string $key): bool
                {
                    return false;
                }

                public function clear(): bool
                {
                    return true;
                }

                public function has(string $key): bool
                {
                    return false;
                }
            };
            $pool = new CacheItemPool($store);
            $cache = new SimpleCache($store);
            $cycles = $this->quick ? 200000 : 600000;
            $latencies = [];
            $started = hrtime(true);

            for ($i = 0; $i < $cycles; $i++) {
                $key = 'bench_key_valid_' . $i;

                $opStarted = hrtime(true);
                $pool->getItem($key);
                $latencies[] = (hrtime(true) - $opStarted) / 1_000_000;

                $opStarted = hrtime(true);
                $cache->get($key);
                $latencies[] = (hrtime(true) - $opStarted) / 1_000_000;
            }

            $seconds = (hrtime(true) - $started) / 1_000_000_000;
            $this->emit('cache_key_validation', 'cache', $cycles * 2, $seconds, $latencies, 'ops=calls; unique valid keys through PSR-6 getItem and PSR-16 get');
        } catch (\Throwable $error) {
            $this->skip('cache_key_validation', 'cache', $error->getMessage());
        }
    }

    private function runCacheRedisPsr16(RedisOptions $options, bool $available, ?string $configError = null): void
    {
        if (!$available) {
            $this->skip(
                'cache_redis_psr16',
                'cache',
                $configError ?? 'Redis is not available on ' . $options->host . ':' . $options->port,
            );

            return;
        }

        try {
            $result = self::runCoroutine(function () use ($options): array {
                $prefix = self::prefix();
                $client = new RedisClient($options, new RedisPoolOptions(maxConnections: 2, maxIdle: 2, acquireTimeout: 3.0), Loop::get());
                $store = new RedisStore($client, $prefix);
                $cache = new SimpleCache($store, 'bench');
                $cycles = $this->quick ? 1500 : 5000;
                $latencies = [];

                try {
                    $started = hrtime(true);

                    for ($i = 0; $i < $cycles; $i++) {
                        $key = 'bench_key_' . ($i & 63);

                        $opStarted = hrtime(true);
                        $cache->set($key, ['value' => $i]);
                        $latencies[] = (hrtime(true) - $opStarted) / 1_000_000;

                        $opStarted = hrtime(true);
                        $value = $cache->get($key);
                        $latencies[] = (hrtime(true) - $opStarted) / 1_000_000;

                        if (($value['value'] ?? null) !== $i) {
                            throw new RuntimeException('Redis PSR-16 hit failed');
                        }

                        $opStarted = hrtime(true);
                        $deleted = $cache->delete($key);
                        $latencies[] = (hrtime(true) - $opStarted) / 1_000_000;

                        if (!$deleted) {
                            throw new RuntimeException('Redis PSR-16 delete failed');
                        }
                    }

                    $seconds = (hrtime(true) - $started) / 1_000_000_000;

                    return ['ops' => $cycles * 3, 'seconds' => $seconds, 'latencies' => $latencies];
                } finally {
                    self::cleanupClient($client, $prefix);
                }
            });

            $this->emit(
                'cache_redis_psr16',
                'cache',
                $result['ops'],
                $result['seconds'],
                $result['latencies'],
                'ops=actions; SimpleCache+RedisStore real Redis set,get-hit,delete',
            );
        } catch (\Throwable $error) {
            $this->skip('cache_redis_psr16', 'cache', $error->getMessage());
        }
    }

    private function emit(
        string $benchmark,
        string $package,
        int $ops,
        float $seconds,
        array $latencies,
        string $notes,
    ): void {
        $seconds = max($seconds, self::EPSILON);
        $avg = null;
        $p99 = null;

        if ($latencies !== []) {
            $count = count($latencies);
            $sum = array_sum($latencies);
            sort($latencies);
            $index = (int) ceil(0.99 * $count) - 1;
            $index = max(0, min($count - 1, $index));
            $avg = round($sum / $count, 4);
            $p99 = round($latencies[$index], 4);
        }

        $payload = [
            'benchmark' => $benchmark,
            'package' => $package,
            'ops' => $ops,
            'seconds' => round($seconds, 6),
            'ops_per_sec' => round($ops / $seconds, 2),
            'rtt_avg_ms' => $avg,
            'rtt_p99_ms' => $p99,
            'memory_peak_bytes' => memory_get_peak_usage(true),
            'notes' => $notes,
        ];
        $payload = \Renesans\Benchmarks\BenchmarkRunner::adapterRecord(
            $payload,
            $this->quick ? 'quick' : 'full',
            $latencies,
            0,
            0.0,
        );

        echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), PHP_EOL;
    }

    private function skip(string $benchmark, string $package, string $reason): void
    {
        echo json_encode([
            'benchmark' => $benchmark,
            'package' => $package,
            'ops' => 0,
            'seconds' => 0.0,
            'ops_per_sec' => 0.0,
            'rtt_avg_ms' => null,
            'rtt_p99_ms' => null,
            'memory_peak_bytes' => null,
            'notes' => 'skipped: ' . $reason,
            'skipped' => true,
            'reason' => $reason,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), PHP_EOL;
    }

    private static function runCoroutine(callable $callback, float $timeout = 15.0): mixed
    {
        $loop = new EventLoop();
        Loop::set($loop);
        $coroutine = Coroutine::createOn($loop, $callback);
        $future = $coroutine->getFuture();
        $deadline = hrtime(true) + (int) ($timeout * 1_000_000_000);

        try {
            while (!$future->isSettled()) {
                $now = hrtime(true);

                if ($now >= $deadline) {
                    if (!$coroutine->isTerminated()) {
                        try {
                            $coroutine->cancel();
                        } catch (\Throwable) {
                        }
                    }

                    throw new RuntimeException('Benchmark coroutine timed out');
                }

                $remaining = min(10_000_000, max(1, $deadline - $now));
                $loop->runOnce(Duration::fromNanoseconds($remaining));
            }

            return $future->await();
        } finally {
            Loop::reset();
        }
    }

    private static function redisConfigError(): ?string
    {
        $password = getenv('REDIS_PASSWORD');

        if (!is_string($password) || $password === '') {
            return 'REDIS_PASSWORD is not configured; Redis requires AUTH (set it in .env)';
        }

        return null;
    }

    private static function redisOptions(): RedisOptions
    {
        $host = getenv('REDIS_HOST');
        $port = getenv('REDIS_PORT');
        $password = getenv('REDIS_PASSWORD');
        $database = getenv('REDIS_DB');

        return new RedisOptions(
            host: is_string($host) && $host !== '' ? $host : 'redis',
            port: is_string($port) && $port !== '' ? (int) $port : 6379,
            password: is_string($password) && $password !== '' ? $password : null,
            database: is_string($database) && $database !== '' ? (int) $database : 15,
            connectTimeout: 2.0,
            commandTimeout: 3.0,
            clientName: 'renesans-bench-redis-cache',
            tls: false,
        );
    }

    private static function redisAvailable(RedisOptions $options): bool
    {
        $errno = 0;
        $errstr = '';
        $stream = @stream_socket_client(
            sprintf('tcp://%s:%d', $options->host, $options->port),
            $errno,
            $errstr,
            1.0,
        );

        if (!is_resource($stream)) {
            return false;
        }

        @fclose($stream);

        return true;
    }

    private static function prefix(): string
    {
        return 'renesans:bench:redis_cache:' . bin2hex(random_bytes(8)) . ':';
    }

    private static function cleanupConnection(RedisConnection $connection, string $prefix): void
    {
        try {
            $keys = $connection->command('KEYS', $prefix . '*');

            if (is_array($keys) && $keys !== []) {
                foreach (array_chunk(array_values(array_map(static fn (mixed $key): string => (string) $key, $keys)), 500) as $chunk) {
                    $connection->command('DEL', ...$chunk);
                }
            }
        } catch (\Throwable) {
        }

        $connection->close();
    }

    private static function cleanupClient(RedisClient $client, string $prefix): void
    {
        try {
            $keys = $client->command('KEYS', $prefix . '*');

            if (is_array($keys) && $keys !== []) {
                foreach (array_chunk(array_values(array_map(static fn (mixed $key): string => (string) $key, $keys)), 500) as $chunk) {
                    $client->command('DEL', ...$chunk);
                }
            }
        } catch (\Throwable) {
        }

        $client->close();
    }

    private static function removeDirectory(string $directory): void
    {
        if (is_dir($directory) && !is_link($directory)) {
            @chmod($directory, 0777);
            $entries = @scandir($directory);

            if ($entries !== false) {
                foreach ($entries as $entry) {
                    if ($entry === '.' || $entry === '..') {
                        continue;
                    }

                    self::removeDirectory($directory . '/' . $entry);
                }
            }

            @rmdir($directory);

            return;
        }

        if (is_link($directory)) {
            @unlink($directory);

            return;
        }

        if (file_exists($directory)) {
            @chmod($directory, 0666);
            @unlink($directory);
        }
    }
}

(new RedisCacheBench($argv))->run();
