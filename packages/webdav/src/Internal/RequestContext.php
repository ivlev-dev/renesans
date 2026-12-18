<?php

declare(strict_types=1);

namespace Renesans\WebDav\Internal;

use Psr\Http\Message\ServerRequestInterface;
use Renesans\WebDav\DavBackendInterface;
use Renesans\WebDav\DavResource;
use Renesans\WebDav\DavServerOptions;
use Renesans\WebDav\Exceptions\LockedException;
use Renesans\WebDav\Exceptions\PreconditionFailedException;
use Renesans\WebDav\Lock;
use Renesans\WebDav\LockManager;
use Renesans\WebDav\LockScope;
use Renesans\WebDav\PathNormalizer;
use Renesans\WebDav\PropertyStoreInterface;

final class RequestContext
{
    private ?LockIndex $lockIndex = null;

    private ?ResourceTree $resourceTree = null;

    private ?PropertyBuilder $builder = null;

    public function __construct(
        public readonly DavBackendInterface $backend,
        public readonly ServerRequestInterface $request,
        public readonly string $path,
        public readonly DavServerOptions $options,
        public readonly ?IfHeader $ifHeader,
        public readonly LockManager $lockManager,
        public readonly PropertyStoreInterface $properties,
    ) {
    }

    public function locks(): LockIndex
    {
        return $this->lockIndex ??= new LockIndex($this->lockManager);
    }

    public function tree(): ResourceTree
    {
        return $this->resourceTree ??= new ResourceTree($this->backend);
    }

    public function propertyBuilder(): PropertyBuilder
    {
        return $this->builder ??= new PropertyBuilder($this->properties, $this->locks());
    }

    public function evaluateIfHeader(string $path, bool $includeUntagged): void
    {
        if ($this->ifHeader === null) {
            return;
        }

        $locks = $this->locks();
        $result = $this->ifHeader->evaluate(
            $path,
            fn (string $token): bool => $locks->tokenValidForPath($token, $path),
            function () use ($path): ?string {
                $resource = $this->backend->stat($path);

                return $resource?->getQuotedEtag();
            },
            $includeUntagged,
            $this->options->basePath,
        );

        if ($result === false) {
            throw new PreconditionFailedException('If header condition failed');
        }
    }

    /**
     * @param list<DavResource> $tree
     */
    public function removePropertiesAndLocks(array $tree, string $rootPath): void
    {
        $normalizedRoot = PathNormalizer::normalize($rootPath);

        foreach ($tree as $item) {
            $itemPath = PathNormalizer::normalize($item->path);

            if ($itemPath !== $normalizedRoot) {
                $this->properties->remove($itemPath);
            }
        }

        $this->properties->remove($normalizedRoot);
        $locks = $this->locks();

        if ($locks->hasAnyLocks()) {
            $this->lockManager->deleteUnderPath($normalizedRoot);
            $locks->removeUnderPath($normalizedRoot);
        }
    }

    /**
     * @param list<string> $paths
     */
    public function assertWriteLock(array $paths, bool $includeDescendants): void
    {
        $locks = $this->locks();

        if (!$locks->hasAnyLocks()) {
            return;
        }

        /** @var list<string> $tokens */
        $tokens = $this->ifHeader !== null ? $this->ifHeader->positiveTokens() : [];
        /** @var list<list<Lock>> $groups */
        $groups = [];

        foreach ($paths as $path) {
            $applicable = $locks->getApplicableLocks($path);

            if ($applicable !== []) {
                $groups[] = $applicable;
            }

            if ($includeDescendants) {
                $descendants = [];

                foreach ($locks->getDescendantLocks($path) as $lock) {
                    $descendants[$lock->path][] = $lock;
                }

                foreach ($descendants as $group) {
                    $groups[] = $group;
                }
            }
        }

        foreach ($groups as $group) {
            if (!$this->groupSatisfied($group, $tokens)) {
                throw new LockedException('Resource is locked', 'lock-token-submitted');
            }
        }
    }

    /**
     * @param list<Lock> $group
     * @param list<string> $tokens
     */
    private function groupSatisfied(array $group, array $tokens): bool
    {
        foreach ($group as $lock) {
            if ($lock->scope === LockScope::Exclusive) {
                return \in_array($lock->token, $tokens, true);
            }
        }

        foreach ($group as $lock) {
            if (\in_array($lock->token, $tokens, true)) {
                return true;
            }
        }

        return false;
    }
}
