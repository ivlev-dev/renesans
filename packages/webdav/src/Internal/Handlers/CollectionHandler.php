<?php

declare(strict_types=1);

namespace Renesans\WebDav\Internal\Handlers;

use Psr\Http\Message\ResponseInterface;
use Renesans\Http\Message\Response;
use Renesans\WebDav\Exceptions\ConflictException;
use Renesans\WebDav\Exceptions\MethodNotAllowedException;
use Renesans\WebDav\Exceptions\NotFoundException;
use Renesans\WebDav\Exceptions\UnsupportedMediaTypeException;
use Renesans\WebDav\Internal\RequestContext;
use Renesans\WebDav\PathNormalizer;

final class CollectionHandler
{
    public function handleMkcol(RequestContext $context): ResponseInterface
    {
        $body = (string) $context->request->getBody();

        if ($body !== '' && \trim($body) !== '') {
            throw new UnsupportedMediaTypeException('MKCOL request body is not supported');
        }

        $path = $context->path;

        if ($context->backend->stat($path) !== null) {
            throw new MethodNotAllowedException('Resource already exists');
        }

        $parentPath = PathNormalizer::parent($path);
        $parent = $parentPath === null ? null : $context->backend->stat($parentPath);

        if ($parentPath === null || $parent === null || !$parent->isCollection()) {
            throw new ConflictException('Parent collection does not exist');
        }

        $context->assertWriteLock([$path, $parentPath], false);
        $context->backend->createCollection($path);

        return new Response(201, ['Content-Length' => '0']);
    }

    public function handleDelete(RequestContext $context): ResponseInterface
    {
        $path = $context->path;
        $resource = $context->backend->stat($path) ?? throw new NotFoundException('Resource not found');
        $lockPaths = [$path];
        $parentPath = PathNormalizer::parent($path);

        if ($parentPath !== null) {
            $lockPaths[] = $parentPath;
        }

        $context->assertWriteLock($lockPaths, true);
        $tree = $context->tree()->collectAll($resource->path, $resource);
        $context->backend->delete($path);
        $context->removePropertiesAndLocks($tree, $path);

        return new Response(204);
    }
}
