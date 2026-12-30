<?php

declare(strict_types=1);

namespace Renesans\WebDav\Internal\Handlers;

use Psr\Http\Message\ResponseInterface;
use Renesans\Http\Message\Response;
use Renesans\WebDav\AtomicPropertyStoreInterface;
use Renesans\WebDav\DavProperty;
use Renesans\WebDav\Exceptions\NotFoundException;
use Renesans\WebDav\Internal\DavXml;
use Renesans\WebDav\Internal\HttpSupport;
use Renesans\WebDav\Internal\RequestContext;
use Renesans\WebDav\PathNormalizer;
use Renesans\WebDav\PropertyResult;

final class ProppatchHandler
{
    private const DAV_NAMESPACE = 'DAV:';

    public function handle(RequestContext $context): ResponseInterface
    {
        $resource = $context->backend->stat($context->path) ?? throw new NotFoundException('Resource not found');
        $context->assertWriteLock([PathNormalizer::normalize($resource->path)], false);

        $update = DavXml::parseProppatch((string) $context->request->getBody());
        $results = [];
        $failed = false;

        foreach ($update->items as $item) {
            if ($item->name->namespace === self::DAV_NAMESPACE) {
                $failed = true;
                $results[] = new PropertyResult($item->name, 403);

                continue;
            }

            $results[] = new PropertyResult($item->name, 200);
        }

        if ($failed) {
            $results = \array_map(
                static fn (PropertyResult $result): PropertyResult => $result->status === 403
                    ? $result
                    : new PropertyResult($result->name, 424),
                $results,
            );
        } else {
            $path = $context->path;
            $mutate = static function (array $existing) use ($update): array {
                $stored = [];

                foreach ($existing as $property) {
                    $stored[$property->name->key()] = $property;
                }

                foreach ($update->items as $item) {
                    $key = $item->name->key();

                    if ($item->set) {
                        $stored[$key] = new DavProperty($item->name, $item->xmlValue);
                    } else {
                        unset($stored[$key]);
                    }
                }

                return \array_values($stored);
            };

            if ($context->properties instanceof AtomicPropertyStoreInterface) {
                $context->properties->update($path, $mutate);
            } else {
                $context->properties->set($path, $mutate($context->properties->get($path)));
            }
        }

        return new Response(
            207,
            ['Content-Type' => 'application/xml; charset=utf-8'],
            DavXml::buildProppatchResponse(
                HttpSupport::hrefFor($context->path, $context->options->basePath),
                $results,
            ),
        );
    }
}
