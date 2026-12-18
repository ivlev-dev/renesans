<?php

declare(strict_types=1);

namespace Renesans\WebDav\Internal\Handlers;

use Psr\Http\Message\ResponseInterface;
use Renesans\Http\Message\Response;
use Renesans\WebDav\Exceptions\AccessDeniedException;
use Renesans\WebDav\Exceptions\NotFoundException;
use Renesans\WebDav\Internal\DavXml;
use Renesans\WebDav\Internal\HttpSupport;
use Renesans\WebDav\Internal\RequestContext;
use Renesans\WebDav\Lock;

final class PropfindHandler
{
    public function handle(RequestContext $context): ResponseInterface
    {
        $depth = HttpSupport::parseDepth($context->request, Lock::DEPTH_INFINITY, true);

        if ($depth === Lock::DEPTH_INFINITY && !$context->options->allowInfinitePropfind) {
            throw new AccessDeniedException('Infinite depth is not allowed', 'propfind-finite-depth');
        }

        $propfind = DavXml::parsePropfind((string) $context->request->getBody());
        $resource = $context->backend->stat($context->path) ?? throw new NotFoundException('Resource not found');
        $resources = $context->tree()->collectForPropfind($context->path, $resource, $depth);
        $basePath = $context->options->basePath;
        $propertyBuilder = $context->propertyBuilder();
        $prefixes = [];
        $counter = 0;
        $body = '';

        foreach ($resources as $item) {
            $body .= $propertyBuilder->renderResponse(
                $item,
                $propfind,
                HttpSupport::hrefFor($item->path, $basePath),
                $prefixes,
                $counter,
            );
        }

        $xml = DavXml::assembleMultistatus($prefixes, $body);

        return new Response(
            207,
            ['Content-Type' => 'application/xml; charset=utf-8'],
            $xml,
        );
    }
}
