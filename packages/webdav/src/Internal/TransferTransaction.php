<?php

declare(strict_types=1);

namespace Renesans\WebDav\Internal;

use Renesans\WebDav\DavBackendInterface;
use Renesans\WebDav\DavResource;
use Renesans\WebDav\Exceptions\ConflictException;
use Renesans\WebDav\PathNormalizer;
use RuntimeException;
use Throwable;

final class TransferTransaction
{
    public function __construct(
        private readonly DavBackendInterface $backend,
    ) {
    }

    public function stageCopy(string $source, string $destination, bool $deep): string
    {
        $staging = $this->temporaryPath($destination);

        try {
            $this->backend->copy($source, $staging, $deep);

            if ($this->backend->stat($staging) === null) {
                throw new RuntimeException('Transfer staging verification failed');
            }
        } catch (Throwable $exception) {
            $this->cleanup($staging);
            throw $exception;
        }

        return $staging;
    }

    public function commitReplacement(
        string $staging,
        string $destination,
        bool $destinationExists,
    ): ?string {
        $backup = null;

        if ($destinationExists) {
            $backup = $this->temporaryPath($destination);

            try {
                $this->backend->move($destination, $backup);

                if ($this->backend->stat($backup) === null) {
                    throw new RuntimeException('Destination backup verification failed');
                }
            } catch (Throwable $exception) {
                $this->cleanup($staging);
                $this->cleanup($backup);
                throw $exception;
            }
        }

        try {
            $this->backend->move($staging, $destination);

            if ($this->backend->stat($destination) === null) {
                throw new RuntimeException('Destination commit verification failed');
            }
        } catch (Throwable $exception) {
            $this->rollbackDestination($backup, $destination);
            $this->cleanup($staging);
            throw $exception;
        }

        return $backup;
    }

    /**
     * @param list<DavResource> $sourceTree
     */
    public function removeMovedSource(
        string $source,
        string $destination,
        ?string $backup,
        array $sourceTree,
    ): void {
        try {
            $this->backend->delete($source);
        } catch (Throwable $exception) {
            $this->rollbackMove($source, $destination, $backup, $sourceTree);
            throw $exception;
        }
    }

    public function discardBackup(?string $backup): void
    {
        if ($backup === null) {
            return;
        }

        $this->cleanup($backup);
    }

    /**
     * @param list<DavResource> $sourceTree
     */
    private function rollbackMove(
        string $source,
        string $destination,
        ?string $backup,
        array $sourceTree,
    ): void {
        if (!$this->restoreSource($source, $destination, $sourceTree)) {
            return;
        }

        $this->rollbackDestination($backup, $destination);
    }

    /**
     * @param list<DavResource> $sourceTree
     */
    private function restoreSource(string $source, string $destination, array $sourceTree): bool
    {
        if ($this->sourceIntact($sourceTree)) {
            return true;
        }

        try {
            if ($this->backend->stat($source) !== null) {
                $this->backend->delete($source);
            }
        } catch (Throwable) {
            if ($this->backend->stat($source) !== null) {
                return false;
            }
        }

        try {
            $this->backend->copy($destination, $source, true);
        } catch (Throwable) {
            return $this->backend->stat($source) !== null;
        }

        return $this->backend->stat($source) !== null;
    }

    /**
     * @param list<DavResource> $sourceTree
     */
    private function sourceIntact(array $sourceTree): bool
    {
        foreach ($sourceTree as $expected) {
            $current = $this->backend->stat($expected->path);

            if ($current === null) {
                return false;
            }

            if ($current->type !== $expected->type) {
                return false;
            }

            if ($current->contentLength !== $expected->contentLength) {
                return false;
            }

            if ($current->etag !== $expected->etag) {
                return false;
            }
        }

        return true;
    }

    private function rollbackDestination(?string $backup, string $destination): void
    {
        try {
            if ($this->backend->stat($destination) !== null) {
                $this->backend->delete($destination);
            }
        } catch (Throwable) {
        }

        if ($backup === null) {
            return;
        }

        try {
            if ($this->backend->stat($backup) !== null) {
                $this->backend->move($backup, $destination);
            }
        } catch (Throwable) {
        }
    }

    private function temporaryPath(string $destination): string
    {
        $parent = PathNormalizer::parent($destination);

        if ($parent === null) {
            throw new ConflictException('Destination parent does not exist');
        }

        for ($attempt = 0; $attempt < 16; $attempt++) {
            $candidate = PathNormalizer::join(
                $parent,
                '.renesans-transfer-' . \bin2hex(\random_bytes(16)),
            );

            if ($this->backend->stat($candidate) === null) {
                return $candidate;
            }
        }

        throw new RuntimeException('Unable to allocate temporary transfer path');
    }

    private function cleanup(string $path): void
    {
        try {
            if ($this->backend->stat($path) !== null) {
                $this->backend->delete($path);
            }
        } catch (Throwable) {
        }
    }
}
