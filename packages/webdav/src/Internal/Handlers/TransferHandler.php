<?php

declare(strict_types=1);

namespace Renesans\WebDav\Internal\Handlers;

use Psr\Http\Message\ResponseInterface;
use Renesans\Http\Message\Response;
use Renesans\WebDav\DavResource;
use Renesans\WebDav\Exceptions\AccessDeniedException;
use Renesans\WebDav\Exceptions\BadRequestException;
use Renesans\WebDav\Exceptions\ConflictException;
use Renesans\WebDav\Exceptions\NotFoundException;
use Renesans\WebDav\Exceptions\PreconditionFailedException;
use Renesans\WebDav\Internal\HttpSupport;
use Renesans\WebDav\Internal\RequestContext;
use Renesans\WebDav\Internal\TransferTransaction;
use Renesans\WebDav\Lock;
use Renesans\WebDav\PathNormalizer;

final class TransferHandler
{
    public function handleCopy(RequestContext $context): ResponseInterface
    {
        $path = $context->path;
        $request = $context->request;
        $source = $context->backend->stat($path) ?? throw new NotFoundException('Resource not found');
        $destination = HttpSupport::parseDestination($request, $context->options->basePath);
        $depth = HttpSupport::parseDepth($request, Lock::DEPTH_INFINITY, false);
        $overwrite = HttpSupport::parseOverwrite($request);

        if (
            $destination === '/'
            || $destination === $path
            || PathNormalizer::containsReservedSegment($destination)
        ) {
            throw new AccessDeniedException('Invalid destination');
        }

        if ($source->isCollection() && PathNormalizer::isDescendant($destination, $path)) {
            throw new AccessDeniedException('Destination is inside source collection');
        }

        $destinationParentPath = PathNormalizer::parent($destination);

        if ($destinationParentPath === null) {
            throw new ConflictException('Destination parent does not exist');
        }

        if (PathNormalizer::parent($path) !== $destinationParentPath) {
            $destinationParent = $context->backend->stat($destinationParentPath);

            if ($destinationParent === null || !$destinationParent->isCollection()) {
                throw new ConflictException('Destination parent does not exist');
            }
        }

        $context->evaluateIfHeader($destination, false);
        $existing = $context->backend->stat($destination);

        if ($existing !== null && !$overwrite) {
            throw new PreconditionFailedException('Destination already exists');
        }

        $context->assertWriteLock([$destination, $destinationParentPath], $existing !== null);

        $destinationTree = $existing !== null
            ? ($existing->isCollection() ? $context->tree()->collectAll($destination, $existing) : [$existing])
            : [];
        $sourceTree = $source->isCollection() && $depth === Lock::DEPTH_INFINITY
            ? $context->tree()->collectAll($path, $source)
            : [$source];
        $transaction = new TransferTransaction($context->backend);
        $staging = $transaction->stageCopy($path, $destination, $depth === Lock::DEPTH_INFINITY);
        $backup = $transaction->commitReplacement($staging, $destination, $existing !== null);

        if ($existing !== null) {
            $context->removePropertiesAndLocks($destinationTree, $destination);
        }

        $this->copyProperties($context, $sourceTree, $path, $destination);
        $transaction->discardBackup($backup);

        return new Response($existing === null ? 201 : 204, ['Content-Length' => '0']);
    }

    public function handleMove(RequestContext $context): ResponseInterface
    {
        $path = $context->path;
        $request = $context->request;
        $source = $context->backend->stat($path) ?? throw new NotFoundException('Resource not found');
        $destination = HttpSupport::parseDestination($request, $context->options->basePath);
        $depthHeader = \trim($request->getHeaderLine('Depth'));

        if ($depthHeader !== '' && \strtolower($depthHeader) !== 'infinity') {
            throw new BadRequestException('MOVE requires Depth: infinity');
        }

        $overwrite = HttpSupport::parseOverwrite($request);

        if (
            $destination === '/'
            || $destination === $path
            || PathNormalizer::containsReservedSegment($destination)
        ) {
            throw new AccessDeniedException('Invalid destination');
        }

        if ($source->isCollection() && PathNormalizer::isDescendant($destination, $path)) {
            throw new AccessDeniedException('Destination is inside source collection');
        }

        $destinationParentPath = PathNormalizer::parent($destination);

        if ($destinationParentPath === null) {
            throw new ConflictException('Destination parent does not exist');
        }

        $sourceParentPath = PathNormalizer::parent($path);

        if ($sourceParentPath !== $destinationParentPath) {
            $destinationParent = $context->backend->stat($destinationParentPath);

            if ($destinationParent === null || !$destinationParent->isCollection()) {
                throw new ConflictException('Destination parent does not exist');
            }
        }

        $context->evaluateIfHeader($destination, false);
        $existing = $context->backend->stat($destination);

        if ($existing !== null && !$overwrite) {
            throw new PreconditionFailedException('Destination already exists');
        }

        $lockPaths = [$path, $destination, $destinationParentPath];

        if ($sourceParentPath !== null) {
            $lockPaths[] = $sourceParentPath;
        }

        $context->assertWriteLock($lockPaths, true);

        $destinationTree = $existing !== null
            ? ($existing->isCollection() ? $context->tree()->collectAll($destination, $existing) : [$existing])
            : [];
        $sourceTree = $source->isCollection() ? $context->tree()->collectAll($path, $source) : [$source];
        $transaction = new TransferTransaction($context->backend);
        $staging = $transaction->stageCopy($path, $destination, true);
        $backup = $transaction->commitMoveReplacement(
            $path,
            $staging,
            $destination,
            $existing !== null,
            $sourceTree,
        );

        if ($existing !== null) {
            $context->removePropertiesAndLocks($destinationTree, $destination);
        }

        foreach ($sourceTree as $item) {
            if ($item->path === $path) {
                $targetPath = $destination;
            } else {
                $relative = HttpSupport::relativePath($item->path, $path);
                $targetPath = HttpSupport::joinRelativePath($destination, $relative);
            }

            $context->properties->set($targetPath, $context->properties->get($item->path));
            $context->properties->remove($item->path);
        }

        $locks = $context->locks();

        if ($locks->hasAnyLocks()) {
            $context->lockManager->deleteUnderPath($path);
            $locks->removeUnderPath($path);
        }

        $transaction->discardBackup($backup);

        return new Response($existing === null ? 201 : 204, ['Content-Length' => '0']);
    }

    /**
     * @param list<DavResource> $sourceTree
     */
    private function copyProperties(
        RequestContext $context,
        array $sourceTree,
        string $path,
        string $destination,
    ): void {
        foreach ($sourceTree as $item) {
            if ($item->path === $path) {
                $targetPath = $destination;
            } else {
                $relative = HttpSupport::relativePath($item->path, $path);
                $targetPath = HttpSupport::joinRelativePath($destination, $relative);
            }

            $context->properties->set($targetPath, $context->properties->get($item->path));
        }
    }
}
