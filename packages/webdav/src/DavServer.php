<?php

declare(strict_types=1);

namespace Renesans\WebDav;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Http\Message\Response;
use Renesans\WebDav\Exceptions\MethodNotAllowedException;
use Renesans\WebDav\Internal\DavXml;
use Renesans\WebDav\Internal\FileMutex;
use Renesans\WebDav\Internal\Handlers\CollectionHandler;
use Renesans\WebDav\Internal\Handlers\ContentHandler;
use Renesans\WebDav\Internal\Handlers\LockHandler;
use Renesans\WebDav\Internal\Handlers\PropfindHandler;
use Renesans\WebDav\Internal\Handlers\ProppatchHandler;
use Renesans\WebDav\Internal\Handlers\TransferHandler;
use Renesans\WebDav\Internal\IfHeader;
use Renesans\WebDav\Internal\RequestContext;
use Throwable;

final class DavServer implements RequestHandlerInterface
{
    private const ALLOWED_METHODS = 'OPTIONS, GET, HEAD, PUT, DELETE, PROPFIND, PROPPATCH, MKCOL, COPY, MOVE, LOCK, UNLOCK';

    private const WRITE_METHODS = ['PUT', 'DELETE', 'PROPPATCH', 'MKCOL', 'COPY', 'MOVE', 'LOCK', 'UNLOCK'];

    /**
     * @var \Closure(ServerRequestInterface): DavBackendInterface
     */
    private readonly \Closure $backendResolver;

    private readonly ?DavBackendInterface $backend;

    private readonly PropertyStoreInterface $properties;

    private readonly LockManager $lockManager;

    private readonly DavServerOptions $options;

    private readonly PropfindHandler $propfindHandler;

    private readonly ProppatchHandler $proppatchHandler;

    private readonly ContentHandler $contentHandler;

    private readonly CollectionHandler $collectionHandler;

    private readonly TransferHandler $transferHandler;

    private readonly LockHandler $lockHandler;

    /**
     * @param DavBackendInterface|callable(ServerRequestInterface): DavBackendInterface $backend
     */
    public function __construct(
        DavBackendInterface|callable $backend,
        ?PropertyStoreInterface $properties = null,
        ?LockStoreInterface $locks = null,
        ?DavServerOptions $options = null,
        ?FileMutex $mutex = null,
    ) {
        if ($backend instanceof DavBackendInterface) {
            $this->backend = $backend;
            $this->backendResolver = static fn (ServerRequestInterface $request): DavBackendInterface => $backend;
        } else {
            $this->backend = null;
            $this->backendResolver = \Closure::fromCallable($backend);
        }

        $this->options = $options ?? new DavServerOptions();
        $this->properties = $properties ?? new InMemoryPropertyStore();
        $this->lockManager = new LockManager(
            $locks ?? new InMemoryLockStore(),
            $this->options->defaultLockTimeout,
            $this->options->maxLockTimeout,
            $mutex,
        );
        $this->propfindHandler = new PropfindHandler();
        $this->proppatchHandler = new ProppatchHandler();
        $this->contentHandler = new ContentHandler();
        $this->collectionHandler = new CollectionHandler();
        $this->transferHandler = new TransferHandler();
        $this->lockHandler = new LockHandler();
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $backend = $this->backend ?? ($this->backendResolver)($request);
            $method = \strtoupper($request->getMethod());
            $path = PathNormalizer::fromUriPath($request->getUri()->getPath(), $this->options->basePath);

            if (PathNormalizer::containsReservedSegment($path)) {
                throw new Exceptions\NotFoundException('Resource not found');
            }

            $ifHeader = $this->parseIfHeader($request);
            $context = new RequestContext(
                $backend,
                $request,
                $path,
                $this->options,
                $ifHeader,
                $this->lockManager,
                $this->properties,
            );
            $dispatch = function () use ($context, $method, $path): ResponseInterface {
                $context->evaluateIfHeader($path, true);

                return match ($method) {
                    'OPTIONS' => $this->handleOptions(),
                    'PROPFIND' => $this->propfindHandler->handle($context),
                    'PROPPATCH' => $this->proppatchHandler->handle($context),
                    'MKCOL' => $this->collectionHandler->handleMkcol($context),
                    'GET', 'HEAD' => $this->contentHandler->handleGet($context, $method === 'HEAD'),
                    'PUT' => $this->contentHandler->handlePut($context),
                    'DELETE' => $this->collectionHandler->handleDelete($context),
                    'COPY' => $this->transferHandler->handleCopy($context),
                    'MOVE' => $this->transferHandler->handleMove($context),
                    'LOCK' => $this->lockHandler->handleLock($context),
                    'UNLOCK' => $this->lockHandler->handleUnlock($context),
                    default => throw new MethodNotAllowedException(),
                };
            };

            if (in_array($method, self::WRITE_METHODS, true)) {
                return $this->lockManager->exclusive($dispatch);
            }

            return $dispatch();
        } catch (DavException $exception) {
            return $this->errorResponse($exception);
        } catch (Throwable) {
            return new Response(
                500,
                ['Content-Type' => 'text/plain; charset=utf-8'],
                'Internal Server Error',
            );
        }
    }

    private function handleOptions(): ResponseInterface
    {
        return new Response(200, [
            'DAV' => '1, 2',
            'Allow' => self::ALLOWED_METHODS,
            'MS-Author-Via' => 'DAV',
            'Content-Length' => '0',
        ]);
    }

    private function parseIfHeader(ServerRequestInterface $request): ?IfHeader
    {
        if (!$request->hasHeader('If')) {
            return null;
        }

        $header = \trim($request->getHeaderLine('If'));

        if ($header === '') {
            return null;
        }

        return IfHeader::parse($header);
    }

    private function errorResponse(DavException $exception): ResponseInterface
    {
        $status = $exception->getStatus();
        $headers = [];

        if ($status === 405) {
            $headers['Allow'] = self::ALLOWED_METHODS;
        }

        $condition = $exception->getCondition();

        if ($condition !== null) {
            $headers['Content-Type'] = 'application/xml; charset=utf-8';

            return new Response($status, $headers, DavXml::buildError($condition));
        }

        return new Response(
            $status,
            $headers + ['Content-Type' => 'text/plain; charset=utf-8'],
            $exception->getMessage() !== '' ? $exception->getMessage() : 'WebDAV error',
        );
    }
}
