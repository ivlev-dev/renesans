<?php

declare(strict_types=1);

use Psr\Http\Message\StreamInterface;
use Renesans\Http\Message\ServerRequest;
use Renesans\Http\Message\Stream;
use Renesans\Http\Message\Uri;
use Renesans\WebDav\DavBackendInterface;
use Renesans\WebDav\DavResource;
use Renesans\WebDav\DavServer;
use Renesans\WebDav\DavServerOptions;
use Renesans\WebDav\Exceptions\ConflictException;
use Renesans\WebDav\Exceptions\NotFoundException;
use Renesans\WebDav\Exceptions\UnsupportedMediaTypeException;
use Renesans\WebDav\InMemoryPropertyStore;
use Renesans\WebDav\PathNormalizer;
use Renesans\WebDav\ResourceType;

ini_set('display_errors', '0');
error_reporting(E_ALL);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 3) . '/vendor/autoload.php';

final class BenchWebDavBackend implements DavBackendInterface
{
    /** @var array<string, array{type: ResourceType, content: string, mtime: int}> */
    private array $entries = [];

    public function __construct()
    {
        $this->entries['/'] = [
            'type' => ResourceType::Collection,
            'content' => '',
            'mtime' => 1_700_000_000,
        ];
    }

    public function seedCollection(string $path): void
    {
        $path = PathNormalizer::normalize($path);

        if (!isset($this->entries[$path])) {
            $this->entries[$path] = [
                'type' => ResourceType::Collection,
                'content' => '',
                'mtime' => 1_700_000_000,
            ];
        }
    }

    public function seedFile(string $path, string $content): void
    {
        $path = PathNormalizer::normalize($path);
        $this->entries[$path] = [
            'type' => ResourceType::File,
            'content' => $content,
            'mtime' => 1_700_000_000,
        ];
    }

    public function stat(string $path): ?DavResource
    {
        $path = PathNormalizer::normalize($path);
        $entry = $this->entries[$path] ?? null;

        return $entry === null ? null : $this->resource($path, $entry);
    }

    public function list(string $path): array
    {
        $path = PathNormalizer::normalize($path);
        $entry = $this->entries[$path] ?? throw new NotFoundException();
        if ($entry['type'] !== ResourceType::Collection) {
            throw new ConflictException();
        }
        $prefix = $path === '/' ? '/' : $path . '/';
        $resources = [];

        foreach ($this->entries as $entryPath => $child) {
            if ($entryPath === $path || !str_starts_with($entryPath, $prefix)) {
                continue;
            }
            $remainder = substr($entryPath, strlen($prefix));
            if (str_contains($remainder, '/')) {
                continue;
            }
            $resources[] = $this->resource($entryPath, $child);
        }

        return $resources;
    }

    public function read(string $path): StreamInterface
    {
        $path = PathNormalizer::normalize($path);
        $entry = $this->entries[$path] ?? throw new NotFoundException();
        if ($entry['type'] !== ResourceType::File) {
            throw new UnsupportedMediaTypeException();
        }

        return new Stream($entry['content']);
    }

    public function write(string $path, StreamInterface $content): void
    {
        $path = PathNormalizer::normalize($path);
        if ($content->isSeekable()) {
            $content->rewind();
        }
        $this->entries[$path] = [
            'type' => ResourceType::File,
            'content' => $content->getContents(),
            'mtime' => 1_700_000_000,
        ];
    }

    public function createCollection(string $path): void
    {
        $this->seedCollection($path);
    }

    public function delete(string $path): void
    {
        $path = PathNormalizer::normalize($path);
        foreach (array_keys($this->entries) as $entryPath) {
            if ($entryPath === $path || PathNormalizer::isDescendant($entryPath, $path)) {
                unset($this->entries[$entryPath]);
            }
        }
    }

    public function copy(string $source, string $destination, bool $deep = true): void
    {
        $source = PathNormalizer::normalize($source);
        $destination = PathNormalizer::normalize($destination);
        $entry = $this->entries[$source] ?? throw new NotFoundException();
        $this->entries[$destination] = $entry;

        if ($entry['type'] !== ResourceType::Collection || !$deep) {
            return;
        }

        foreach ($this->entries as $entryPath => $child) {
            if (!PathNormalizer::isDescendant($entryPath, $source)) {
                continue;
            }
            $this->entries[$destination . substr($entryPath, strlen($source))] = $child;
        }
    }

    public function move(string $source, string $destination): void
    {
        $source = PathNormalizer::normalize($source);
        $destination = PathNormalizer::normalize($destination);
        $this->copy($source, $destination);
        $this->delete($source);
    }

    /**
     * @param array{type: ResourceType, content: string, mtime: int} $entry
     */
    private function resource(string $path, array $entry): DavResource
    {
        $isCollection = $entry['type'] === ResourceType::Collection;

        return new DavResource(
            $path,
            $entry['type'],
            $isCollection ? null : strlen($entry['content']),
            $isCollection ? null : 'application/octet-stream',
            $isCollection ? null : md5($entry['content']),
            new DateTimeImmutable('@' . $entry['mtime']),
            $path === '/' ? '' : basename($path),
        );
    }
}

$quick = in_array('--quick', $argv, true);
$budget = $quick ? 0.12 : 0.4;
$warmup = 100;

$emit = static function (array $record): void {
    echo json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
};

$runBench = static function (string $name, string $notes, callable $operation) use ($budget, $warmup, $emit): void {
    try {
        for ($i = 0; $i < $warmup; $i++) {
            $operation();
        }

        $ops = 0;
        $elapsedNs = 0;
        $chunk = 32;

        while ($elapsedNs < (int) ($budget * 1_000_000_000)) {
            $start = hrtime(true);

            for ($i = 0; $i < $chunk; $i++) {
                $operation();
            }

            $elapsedNs += hrtime(true) - $start;
            $ops += $chunk;
            $chunk = min($chunk * 2, 4096);
        }

        $seconds = $elapsedNs / 1_000_000_000;
        $emit([
            'benchmark' => $name,
            'package' => 'webdav',
            'ops' => $ops,
            'seconds' => $seconds,
            'ops_per_sec' => $seconds > 0.0 ? $ops / $seconds : 0.0,
            'rtt_avg_ms' => null,
            'rtt_p99_ms' => null,
            'memory_peak_bytes' => memory_get_peak_usage(true),
            'notes' => $notes,
        ]);
    } catch (Throwable $error) {
        $emit([
            'benchmark' => $name,
            'package' => 'webdav',
            'skipped' => true,
            'reason' => $error::class . ': ' . $error->getMessage(),
            'notes' => $notes,
        ]);
    }
};

$request = static fn (string $method, string $uri, array $headers = [], string $body = ''): ServerRequest => new ServerRequest(
    $method,
    new Uri($uri),
    ['Host' => 'localhost'] + $headers,
    $body,
);

$backend = new BenchWebDavBackend();
$backend->seedCollection('/tree');
$backend->seedCollection('/tree/a');
$backend->seedCollection('/tree/b');

for ($i = 0; $i < 64; $i++) {
    $dir = $i % 4 === 0 ? '/tree/a' : ($i % 4 === 1 ? '/tree/b' : '/tree');
    $backend->seedFile($dir . '/file-' . $i . '.txt', str_repeat('x', 128 + $i));
}
$backend->seedCollection('/deep');
$parent = '/deep';
for ($d = 0; $d < 4; $d++) {
    $parent .= '/d' . $d;
    $backend->seedCollection($parent);
    for ($i = 0; $i < 8; $i++) {
        $backend->seedFile($parent . '/f' . $i . '.txt', 'payload-' . $d . '-' . $i);
    }
}

$properties = new InMemoryPropertyStore();
$server = new DavServer(
    $backend,
    $properties,
    options: new DavServerOptions(allowInfinitePropfind: true),
);

for ($i = 0; $i < 16; $i++) {
    $server->handle($request(
        'PROPPATCH',
        '/tree/file-' . $i . '.txt',
        [],
        '<d:propertyupdate xmlns:d="DAV:" xmlns:x="urn:test"><d:set><d:prop><x:title>file-' . $i . '</x:title></d:prop></d:set></d:propertyupdate>',
    ));
}

$lockBody = '<d:lockinfo xmlns:d="DAV:"><d:lockscope><d:exclusive/></d:lockscope><d:locktype><d:write/></d:locktype></d:lockinfo>';

$runBench('webdav_propfind_depth1', 'PROPFIND Depth 1 on collection with 64 files', static function () use ($server, $request): void {
    $server->handle($request('PROPFIND', '/tree', ['Depth' => '1']));
});

$runBench('webdav_propfind_infinity_with_lock', 'PROPFIND Depth infinity on 4-level tree with active deep lock', static function () use ($server, $request, $lockBody): void {
    $lock = $server->handle($request('LOCK', '/deep', ['Depth' => 'infinity'], $lockBody));
    $server->handle($request('PROPFIND', '/deep', ['Depth' => 'infinity']));
    $token = trim($lock->getHeaderLine('Lock-Token'), '<>');
    $server->handle($request('UNLOCK', '/deep', ['Lock-Token' => '<' . $token . '>']));
});

$runBench('webdav_get_file', 'GET 200-byte file', static function () use ($server, $request): void {
    $server->handle($request('GET', '/tree/file-2.txt'));
});

$runBench('webdav_put_file', 'PUT overwrite existing 128-byte file with 512-byte body', static function () use ($server, $request): void {
    $server->handle($request('PUT', '/tree/file-2.txt', [], str_repeat('y', 512)));
});

$runBench('webdav_proppatch', 'PROPPATCH set dead property on file', static function () use ($server, $request): void {
    $server->handle($request(
        'PROPPATCH',
        '/tree/file-3.txt',
        [],
        '<d:propertyupdate xmlns:d="DAV:" xmlns:x="urn:test"><d:set><d:prop><x:title>bench</x:title></d:prop></d:set></d:propertyupdate>',
    ));
});

$runBench('webdav_lock_unlock', 'LOCK exclusive file + UNLOCK', static function () use ($server, $request, $lockBody): void {
    $lock = $server->handle($request('LOCK', '/tree/file-4.txt', [], $lockBody));
    $token = trim($lock->getHeaderLine('Lock-Token'), '<>');
    $server->handle($request('UNLOCK', '/tree/file-4.txt', ['Lock-Token' => '<' . $token . '>']));
});

$runBench('webdav_copy_file', 'COPY file with Overwrite T', static function () use ($server, $request): void {
    $server->handle($request('COPY', '/tree/file-5.txt', ['Destination' => '/tree/copy.txt']));
});

$runBench('webdav_move_file', 'MOVE file with Overwrite T and property transfer', static function () use ($server, $request): void {
    $server->handle($request('MOVE', '/tree/file-6.txt', ['Destination' => '/tree/moved.txt']));
    $server->handle($request('MOVE', '/tree/moved.txt', ['Destination' => '/tree/file-6.txt']));
});
