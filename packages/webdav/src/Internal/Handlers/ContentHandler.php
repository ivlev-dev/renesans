<?php

declare(strict_types=1);

namespace Renesans\WebDav\Internal\Handlers;

use Psr\Http\Message\ResponseInterface;
use Renesans\Http\Message\Response;
use Renesans\WebDav\Exceptions\ConflictException;
use Renesans\WebDav\Exceptions\MethodNotAllowedException;
use Renesans\WebDav\Exceptions\NotFoundException;
use Renesans\WebDav\Exceptions\PayloadTooLargeException;
use Renesans\WebDav\Internal\HttpSupport;
use Renesans\WebDav\Internal\LimitedStream;
use Renesans\WebDav\Internal\RequestContext;
use Renesans\WebDav\PathNormalizer;

final class ContentHandler
{
    public function handleGet(RequestContext $context, bool $headOnly): ResponseInterface
    {
        $resource = $context->backend->stat($context->path) ?? throw new NotFoundException('Resource not found');

        if ($resource->isCollection()) {
            throw new MethodNotAllowedException('GET is not supported for collections');
        }

        $headers = [];
        $etag = $resource->getQuotedEtag();

        if ($etag !== null) {
            $headers['ETag'] = $etag;
        }

        if ($resource->lastModified !== null) {
            $headers['Last-Modified'] = HttpSupport::formatHttpDate($resource->lastModified);
        }

        $request = $context->request;

        if (
            ($request->hasHeader('If-None-Match') || $request->hasHeader('If-Modified-Since'))
            && HttpSupport::isNotModified($request, $resource)
        ) {
            return new Response(304, $headers);
        }

        $headers['Content-Type'] = $resource->contentType ?? 'application/octet-stream';

        if ($resource->contentLength !== null) {
            $headers['Content-Length'] = (string) $resource->contentLength;
        }

        if ($headOnly) {
            return new Response(200, $headers);
        }

        return new Response(200, $headers, $context->backend->read($context->path));
    }

    public function handlePut(RequestContext $context): ResponseInterface
    {
        $path = $context->path;
        $existing = $context->backend->stat($path);

        if ($existing !== null && $existing->isCollection()) {
            throw new MethodNotAllowedException('Cannot write to a collection');
        }

        $parentPath = PathNormalizer::parent($path);
        $parent = $parentPath === null ? null : $context->backend->stat($parentPath);

        if ($parentPath === null || $parent === null || !$parent->isCollection()) {
            throw new ConflictException('Parent collection does not exist');
        }

        $lockPaths = [$path];

        if ($existing === null) {
            $lockPaths[] = $parentPath;
        }

        $maxBytes = $context->options->maxUploadBytes;
        $limit = $context->request->getHeaderLine('Content-Length');

        if ($limit !== '' && ctype_digit($limit) && strlen($limit) <= 18 && (int) $limit > $maxBytes) {
            throw new PayloadTooLargeException('Upload exceeds the configured maximum size');
        }

        $body = $context->request->getBody();
        $size = $body->getSize();

        if ($size !== null && $size > $maxBytes) {
            throw new PayloadTooLargeException('Upload exceeds the configured maximum size');
        }

        $context->assertWriteLock($lockPaths, false);
        $context->backend->write($path, new LimitedStream($body, $maxBytes));

        $status = $existing === null ? 201 : 204;
        $headers = ['Content-Length' => '0'];
        $updated = $context->backend->stat($path);

        if ($updated !== null) {
            $etag = $updated->getQuotedEtag();

            if ($etag !== null) {
                $headers['ETag'] = $etag;
            }
        }

        return new Response($status, $headers);
    }
}
