<?php

declare(strict_types=1);

namespace Renesans\WebDav\Internal\Handlers;

use Psr\Http\Message\ResponseInterface;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\Stream;
use Renesans\WebDav\Exceptions\BadRequestException;
use Renesans\WebDav\Exceptions\ConflictException;
use Renesans\WebDav\Exceptions\LockedException;
use Renesans\WebDav\Exceptions\NotFoundException;
use Renesans\WebDav\Exceptions\PreconditionFailedException;
use Renesans\WebDav\Internal\DavXml;
use Renesans\WebDav\Internal\HttpSupport;
use Renesans\WebDav\Internal\RequestContext;
use Renesans\WebDav\Lock;
use Renesans\WebDav\PathNormalizer;

final class LockHandler
{
    public function handleLock(RequestContext $context): ResponseInterface
    {
        $request = $context->request;
        $path = $context->path;
        $ifHeader = $context->ifHeader;
        $body = (string) $request->getBody();
        $timeout = HttpSupport::parseTimeout($request, $context->options->maxLockTimeout);

        if ($body === '' || \trim($body) === '') {
            if ($ifHeader === null || $ifHeader->isEmpty()) {
                throw new BadRequestException('LOCK requires a request body or an If header');
            }

            $existingLock = null;
            $locks = $context->locks();

            foreach ($ifHeader->positiveTokens() as $token) {
                $candidate = $locks->get($token);

                if ($candidate !== null) {
                    $existingLock = $candidate;

                    break;
                }
            }

            if ($existingLock === null) {
                throw new PreconditionFailedException('Lock token is not valid');
            }

            if ($existingLock->path !== $path) {
                throw new ConflictException('Lock token does not match request URI');
            }

            $refreshed = $context->lockManager->refresh($existingLock->token, $timeout);

            if ($refreshed === null) {
                throw new PreconditionFailedException('Lock token is not valid');
            }

            $locks->addLock($refreshed);

            return new Response(
                200,
                [
                    'Content-Type' => 'application/xml; charset=utf-8',
                    'Timeout' => 'Second-' . $refreshed->timeout,
                ],
                DavXml::buildLockResponse($refreshed),
            );
        }

        $lockInfo = DavXml::parseLockInfo($body);
        $depthHeader = HttpSupport::parseDepth($request, Lock::DEPTH_INFINITY, false);
        $resource = $context->backend->stat($path);

        if ($resource === null) {
            if (!$context->options->createLockNullResources) {
                throw new NotFoundException('Resource not found');
            }

            $parentPath = PathNormalizer::parent($path);

            if ($parentPath === null) {
                throw new ConflictException('Parent collection does not exist');
            }

            $parent = $context->backend->stat($parentPath);

            if ($parent === null || !$parent->isCollection()) {
                throw new ConflictException('Parent collection does not exist');
            }

            $context->assertWriteLock([$path, $parentPath], false);
            $context->backend->write($path, new Stream(''));
            $resource = $context->backend->stat($path);

            if ($resource === null) {
                throw new ConflictException('Unable to create lock-null resource');
            }
        }

        $depth = $resource->isCollection() ? $depthHeader : Lock::DEPTH_ZERO;

        $locks = $context->locks();

        if ($locks->findConflicts($path, $lockInfo->scope, $depth) !== []) {
            throw new LockedException('Resource is already locked', 'no-conflicting-lock');
        }

        $lock = $context->lockManager->createUnchecked(
            $path,
            $lockInfo->scope,
            $depth,
            $lockInfo->ownerXml,
            $timeout,
        );
        $locks->addLock($lock);

        return new Response(
            200,
            [
                'Content-Type' => 'application/xml; charset=utf-8',
                'Lock-Token' => '<' . $lock->token . '>',
                'Timeout' => 'Second-' . $lock->timeout,
            ],
            DavXml::buildLockResponse($lock),
        );
    }

    public function handleUnlock(RequestContext $context): ResponseInterface
    {
        $lockTokenHeader = \trim($context->request->getHeaderLine('Lock-Token'));

        if ($lockTokenHeader === '') {
            throw new BadRequestException('Lock-Token header is required');
        }

        $token = \trim($lockTokenHeader, "<> \t");

        if ($token === '') {
            throw new BadRequestException('Lock-Token header is invalid');
        }

        $lock = $context->lockManager->get($token) ?? throw new ConflictException('Lock token is not valid');

        if ($lock->path !== $context->path) {
            throw new ConflictException('Lock token does not match request URI');
        }

        $context->lockManager->release($token);
        $context->locks()->remove($token);

        return new Response(204);
    }
}
