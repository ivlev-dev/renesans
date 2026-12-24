<?php

declare(strict_types=1);

namespace Renesans\WebDav\Tests\Support;

use DateTimeImmutable;
use Psr\Http\Message\StreamInterface;
use Renesans\Http\Message\StreamFactory;
use Renesans\WebDav\AtomicDavBackendInterface;
use Renesans\WebDav\DavResource;
use Renesans\WebDav\Exceptions\ConflictException;
use Renesans\WebDav\Exceptions\NotFoundException;
use Renesans\WebDav\Exceptions\UnsupportedMediaTypeException;
use Renesans\WebDav\PathNormalizer;
use Renesans\WebDav\ResourceType;

final class InMemoryDavBackend implements AtomicDavBackendInterface
{
    /**
     * @var array<string, array{type: ResourceType, content: string, mtime: int}>
     */
    private array $entries = [];

    private StreamFactory $streams;

    public function __construct(?int $now = null)
    {
        $this->streams = new StreamFactory();
        $time = $now ?? \time();
        $this->entries['/'] = [
            'type' => ResourceType::Collection,
            'content' => '',
            'mtime' => $time,
        ];
    }

    public function seedFile(string $path, string $content = '', ?int $mtime = null): void
    {
        $path = PathNormalizer::normalize($path);
        $this->ensureParents($path);
        $this->assertNotCollection($path);
        $this->entries[$path] = [
            'type' => ResourceType::File,
            'content' => $content,
            'mtime' => $mtime ?? \time(),
        ];
    }

    public function seedCollection(string $path = '/', ?int $mtime = null): void
    {
        $path = PathNormalizer::normalize($path);

        if ($path === '/') {
            return;
        }

        $this->ensureParents($path);

        if (isset($this->entries[$path])) {
            if ($this->entries[$path]['type'] !== ResourceType::Collection) {
                throw new ConflictException('Path already exists as a file');
            }

            return;
        }

        $this->entries[$path] = [
            'type' => ResourceType::Collection,
            'content' => '',
            'mtime' => $mtime ?? \time(),
        ];
    }

    public function stat(string $path): ?DavResource
    {
        $path = PathNormalizer::normalize($path);
        $entry = $this->entries[$path] ?? null;

        if ($entry === null) {
            return null;
        }

        return $this->toResource($path, $entry);
    }

    public function list(string $path): array
    {
        $path = PathNormalizer::normalize($path);
        $entry = $this->requireEntry($path);

        if ($entry['type'] !== ResourceType::Collection) {
            throw new ConflictException('Cannot list a non-collection resource');
        }

        $prefix = $path === '/' ? '/' : $path . '/';
        $resources = [];

        foreach ($this->entries as $entryPath => $childEntry) {
            if ($entryPath === $path || !\str_starts_with($entryPath, $prefix)) {
                continue;
            }

            $remainder = \substr($entryPath, \strlen($prefix));

            if (\str_contains($remainder, '/')) {
                continue;
            }

            $resources[] = $this->toResource($entryPath, $childEntry);
        }

        \usort(
            $resources,
            static fn (DavResource $left, DavResource $right): int => \strcmp($left->path, $right->path),
        );

        return $resources;
    }

    public function read(string $path): StreamInterface
    {
        $path = PathNormalizer::normalize($path);
        $entry = $this->requireEntry($path);

        if ($entry['type'] !== ResourceType::File) {
            throw new UnsupportedMediaTypeException('Cannot read a collection as a file');
        }

        return $this->streams->createStream($entry['content']);
    }

    public function write(string $path, StreamInterface $content): void
    {
        $path = PathNormalizer::normalize($path);
        $this->assertNotRoot($path);
        $this->ensureParentExists($path);
        $this->assertNotCollection($path);

        if ($content->isSeekable()) {
            $content->rewind();
        }

        $this->entries[$path] = [
            'type' => ResourceType::File,
            'content' => $content->getContents(),
            'mtime' => \time(),
        ];
    }

    public function createCollection(string $path): void
    {
        $path = PathNormalizer::normalize($path);
        $this->assertNotRoot($path);
        $this->ensureParentExists($path);

        if (isset($this->entries[$path])) {
            throw new ConflictException('Resource already exists');
        }

        $this->entries[$path] = [
            'type' => ResourceType::Collection,
            'content' => '',
            'mtime' => \time(),
        ];
    }

    public function delete(string $path): void
    {
        $path = PathNormalizer::normalize($path);
        $this->assertNotRoot($path);
        $this->requireEntry($path);

        foreach (\array_keys($this->entries) as $entryPath) {
            if ($entryPath === $path || PathNormalizer::isDescendant($entryPath, $path)) {
                unset($this->entries[$entryPath]);
            }
        }
    }

    public function copy(string $source, string $destination, bool $deep = true): void
    {
        $source = PathNormalizer::normalize($source);
        $destination = PathNormalizer::normalize($destination);
        $this->assertNotRoot($destination);

        if ($source === $destination) {
            throw new ConflictException('Source and destination are the same');
        }

        if (PathNormalizer::isDescendant($destination, $source)) {
            throw new ConflictException('Cannot copy a resource into itself');
        }

        $entry = $this->requireEntry($source);
        $this->ensureParentExists($destination);

        if (isset($this->entries[$destination])) {
            throw new ConflictException('Destination already exists');
        }

        $this->entries[$destination] = [
            'type' => $entry['type'],
            'content' => $entry['content'],
            'mtime' => $entry['mtime'],
        ];

        if ($entry['type'] !== ResourceType::Collection || !$deep) {
            return;
        }

        foreach ($this->entries as $entryPath => $childEntry) {
            if (!PathNormalizer::isDescendant($entryPath, $source)) {
                continue;
            }

            $relative = \substr($entryPath, \strlen($source));
            $this->entries[$destination . $relative] = [
                'type' => $childEntry['type'],
                'content' => $childEntry['content'],
                'mtime' => $childEntry['mtime'],
            ];
        }
    }

    public function move(string $source, string $destination): void
    {
        $source = PathNormalizer::normalize($source);
        $destination = PathNormalizer::normalize($destination);
        $this->assertNotRoot($source);
        $this->assertNotRoot($destination);

        if ($source === $destination) {
            throw new ConflictException('Source and destination are the same');
        }

        if (PathNormalizer::isDescendant($destination, $source)) {
            throw new ConflictException('Cannot move a resource into itself');
        }

        $this->requireEntry($source);
        $this->ensureParentExists($destination);

        if (isset($this->entries[$destination])) {
            throw new ConflictException('Destination already exists');
        }

        foreach (\array_keys($this->entries) as $entryPath) {
            if ($entryPath !== $source && !PathNormalizer::isDescendant($entryPath, $source)) {
                continue;
            }

            $relative = \substr($entryPath, \strlen($source));
            $this->entries[$destination . $relative] = $this->entries[$entryPath];
            unset($this->entries[$entryPath]);
        }
    }

    public function replace(string $source, string $destination): void
    {
        $source = PathNormalizer::normalize($source);
        $destination = PathNormalizer::normalize($destination);
        $this->assertNotRoot($source);
        $this->assertNotRoot($destination);

        if ($source === $destination) {
            throw new ConflictException('Source and destination are the same');
        }

        if (
            PathNormalizer::isDescendant($destination, $source)
            || PathNormalizer::isDescendant($source, $destination)
        ) {
            throw new ConflictException('Cannot replace a resource with its descendant');
        }

        $this->requireEntry($source);
        $this->ensureParentExists($destination);
        $sourceEntries = [];

        foreach ($this->entries as $entryPath => $entry) {
            if ($entryPath === $source || PathNormalizer::isDescendant($entryPath, $source)) {
                $relative = \substr($entryPath, \strlen($source));
                $sourceEntries[$destination . $relative] = $entry;
            }
        }

        foreach (\array_keys($this->entries) as $entryPath) {
            if ($entryPath === $destination || PathNormalizer::isDescendant($entryPath, $destination)) {
                unset($this->entries[$entryPath]);
            }
        }

        foreach (\array_keys($this->entries) as $entryPath) {
            if ($entryPath === $source || PathNormalizer::isDescendant($entryPath, $source)) {
                unset($this->entries[$entryPath]);
            }
        }

        foreach ($sourceEntries as $entryPath => $entry) {
            $this->entries[$entryPath] = $entry;
        }
    }

    /**
     * @param array{type: ResourceType, content: string, mtime: int} $entry
     */
    private function toResource(string $path, array $entry): DavResource
    {
        $isFile = $entry['type'] === ResourceType::File;
        $displayName = $path === '/' ? '' : PathNormalizer::basename($path);

        return new DavResource(
            path: $path,
            type: $entry['type'],
            contentLength: $isFile ? \strlen($entry['content']) : null,
            contentType: $isFile ? 'application/octet-stream' : null,
            etag: $isFile ? \md5($entry['content']) : null,
            lastModified: new DateTimeImmutable('@' . $entry['mtime']),
            displayName: $displayName,
        );
    }

    /**
     * @return array{type: ResourceType, content: string, mtime: int}
     */
    private function requireEntry(string $path): array
    {
        $entry = $this->entries[$path] ?? null;

        if ($entry === null) {
            throw new NotFoundException('Resource not found: ' . $path);
        }

        return $entry;
    }

    private function ensureParents(string $path): void
    {
        $parent = PathNormalizer::parent($path);

        if ($parent === null || $parent === '/') {
            return;
        }

        $this->seedCollection($parent);
    }

    private function ensureParentExists(string $path): void
    {
        $parent = PathNormalizer::parent($path);

        if ($parent === null) {
            throw new ConflictException('Path has no parent');
        }

        $entry = $this->entries[$parent] ?? null;

        if ($entry === null) {
            throw new ConflictException('Parent collection does not exist');
        }

        if ($entry['type'] !== ResourceType::Collection) {
            throw new ConflictException('Parent is not a collection');
        }
    }

    private function assertNotCollection(string $path): void
    {
        if (($this->entries[$path]['type'] ?? null) === ResourceType::Collection) {
            throw new ConflictException('Path is a collection');
        }
    }

    private function assertNotRoot(string $path): void
    {
        if ($path === '/') {
            throw new ConflictException('Operation is not allowed on the root collection');
        }
    }
}
