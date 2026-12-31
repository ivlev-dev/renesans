<?php

declare(strict_types=1);

namespace Renesans\Http\Client;

use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Renesans\Coroutine\Channel;
use Renesans\Coroutine\Coroutine;
use Renesans\Coroutine\Deferred;
use Renesans\Coroutine\Exception\ChannelClosedException;
use Renesans\Coroutine\Exception\StreamClosedException;
use Renesans\Coroutine\Future;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Http\Client\Exception\HttpClientException;
use Renesans\Http\Client\Exception\NetworkException;
use Renesans\Http\Client\Exception\RequestException;
use Renesans\Http\Client\Exception\TimeoutException;
use Renesans\Http\Client\Exception\TooManyRedirectsException;
use Renesans\Http\Client\Internal\Connection;
use Renesans\Http\Client\Internal\ConnectionPool;
use Renesans\Http\Client\Internal\HostResolver;
use Renesans\Http\Client\Internal\Http1ResponseHead;
use Renesans\Http\Client\Internal\Http1ResponseReader;
use Renesans\Http\Client\Internal\Http1ResponseSource;
use Renesans\Http\Client\Internal\Http2\Http2Connection;
use Renesans\Http\Client\Internal\Http2\Http2ConnectionPool;
use Renesans\Http\Client\Internal\Http2\Http2Response;
use Renesans\Http\Client\Internal\Origin;
use Renesans\Http\Client\Internal\ProtocolException;
use Renesans\Http\Client\Internal\RedirectResolver;
use Renesans\Http\Client\Internal\RequestBody;
use Renesans\Http\Client\Internal\RequestSerializer;
use Renesans\Http\Client\Internal\ResponseBodySource;
use Renesans\Http\Client\Internal\ResponseBodyStream;
use Renesans\Http\Client\Internal\ResponseDecoder;
use Renesans\Http\Client\Internal\SerializedRequest;
use Renesans\Http\Client\Internal\SyncResult;
use Renesans\Http\Client\Internal\TimeoutManager;
use Renesans\Http\Client\Internal\TransportException;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\Stream;

use function Renesans\Coroutine\await;

final class HttpClient implements ClientInterface
{
    private const IDEMPOTENT_METHODS = ['GET', 'HEAD', 'PUT', 'DELETE', 'OPTIONS', 'TRACE'];

    private const REDIRECT_STATUSES = [301, 302, 303, 307, 308];

    private readonly HttpClientOptions $options;

    private readonly EventLoop $loop;

    private readonly ConnectionPool $pool;

    private readonly Http2ConnectionPool $http2Pool;

    private readonly TimeoutManager $timeouts;

    private readonly HostResolver $resolver;

    private readonly Http1ResponseReader $reader;

    /** @var array<int, array{connection: Http2Connection, origin: Origin}> */
    private array $http2Slots = [];

    /** @var (\Closure(RequestInterface, ResponseInterface): void)|null */
    private ?\Closure $pushHandler = null;

    /** @var Channel<RequestInterface>|null */
    private ?Channel $syncChannel = null;

    private readonly SyncResult $syncResult;

    /** @var array<string, Deferred<mixed>> */
    private array $pendingConnections = [];

    public function __construct(?HttpClientOptions $options = null, ?EventLoop $loop = null)
    {
        $this->options = $options ?? new HttpClientOptions();
        $this->loop = $loop ?? Loop::get();
        $this->pool = new ConnectionPool($this->options, $this->loop);
        $this->http2Pool = new Http2ConnectionPool($this->options, $this->loop, $this->onHttp2PoolDiscard(...));
        $this->resolver = new HostResolver($this->options, $this->loop);
        $this->timeouts = new TimeoutManager($this->loop);
        $this->reader = new Http1ResponseReader($this->options);
        $this->syncResult = new SyncResult();
    }

    public function getOptions(): HttpClientOptions
    {
        return $this->options;
    }

    /**
     * Creates an independent client instance using the same event loop and the
     * supplied options. The caller owns the returned client and should close it.
     */
    public function withOptions(HttpClientOptions $options): self
    {
        return new self($options, $this->loop);
    }

    /**
     * @param (callable(RequestInterface, ResponseInterface): void)|null $handler
     */
    public function setPushHandler(?callable $handler): self
    {
        $this->pushHandler = $handler === null ? null : \Closure::fromCallable($handler);

        return $this;
    }

    /**
     * @param (callable(RequestInterface, ResponseInterface): void)|null $handler
     */
    public function onPush(?callable $handler): self
    {
        return $this->setPushHandler($handler);
    }

    private function dispatchPush(RequestInterface $request, ResponseInterface $response): void
    {
        $handler = $this->pushHandler;

        if ($handler === null) {
            return;
        }

        $handler($request, $response);
    }

    public function close(): void
    {
        $this->closeHttp2Pool();
        $this->pool->close();
        $this->resolver->close();
        $this->timeouts->close();

        if ($this->syncChannel !== null) {
            $this->syncChannel->close();
            $this->syncChannel = null;
        }
    }

    private function closeHttp2Pool(): void
    {
        foreach ($this->http2Slots as $id => $entry) {
            unset($this->http2Slots[$id]);
            $this->pool->releaseReservation($entry['origin']);
        }

        $this->http2Pool->close();
    }

    private function registerHttp2(Origin $origin, Http2Connection $connection): void
    {
        $this->http2Pool->register($origin, $connection);
        $this->http2Slots[spl_object_id($connection)] = ['connection' => $connection, 'origin' => $origin];
    }

    private function onHttp2PoolDiscard(Origin $origin, Http2Connection $connection): void
    {
        $id = spl_object_id($connection);

        if (isset($this->http2Slots[$id])) {
            $entry = $this->http2Slots[$id];
            unset($this->http2Slots[$id]);
            $this->pool->releaseReservation($entry['origin']);
        }
    }

    private function discardHttp2(Origin $origin, Http2Connection $connection): void
    {
        $this->http2Pool->discard($origin, $connection);
    }

    private function releaseHttp2AfterError(Origin $origin, Http2Connection $connection): void
    {
        if ($connection->isClosed() || ($connection->isClosedToNew() && $connection->getActiveStreamCount() === 0)) {
            $this->discardHttp2($origin, $connection);
        }
    }

    private function reconcileHttp2Slots(): void
    {
        $slots = $this->http2Slots;

        foreach ($slots as $entry) {
            if ($entry['connection']->isClosed()) {
                $this->discardHttp2($entry['origin'], $entry['connection']);
            }
        }
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        if (Coroutine::getCurrent() !== null) {
            return $this->sendInternal($request);
        }

        if ($this->loop->isRunning()) {
            throw new \LogicException(
                'HttpClient::sendRequest() cannot be called outside a coroutine while the event loop is running',
            );
        }

        $channel = $this->syncChannel;

        if ($channel === null) {
            $channel = new Channel(1);
            $this->syncChannel = $channel;
            Coroutine::createOn($this->loop, fn () => $this->runSyncWorker($channel));
        }

        $result = $this->syncResult;
        $result->reset();

        if (!$channel->trySend($request)) {
            throw new HttpClientException('Synchronous HTTP client queue is full');
        }

        while (!$result->isDone()) {
            $this->loop->runOnce();

            if (!$result->isDone() && $this->loop->isIdle()) {
                throw new HttpClientException('Event loop became idle before HTTP request completed');
            }
        }

        return $result->take();
    }

    /**
     * @param Channel<RequestInterface> $channel
     */
    private function runSyncWorker(Channel $channel): void
    {
        while (true) {
            try {
                $request = $channel->receive();
            } catch (ChannelClosedException) {
                return;
            }

            try {
                $this->syncResult->complete($this->sendInternal($request));
            } catch (\Throwable $error) {
                $this->syncResult->fail($error);
            }

            $this->loop->stop();
        }
    }

    private function sendInternal(RequestInterface $request): ResponseInterface
    {
        $deadline = $this->options->requestTimeout > 0.0
            ? (int) hrtime(true) + (int) ($this->options->requestTimeout * 1_000_000_000)
            : null;

        $currentRequest = $request;
        $body = RequestBody::fromRequest($request, $this->options);
        $redirects = 0;
        $suppressedHeaders = [];

        while (true) {
            $uri = $currentRequest->getUri();
            $scheme = strtolower($uri->getScheme());

            if ($scheme !== 'http' && $scheme !== 'https') {
                throw new RequestException('Unsupported URI scheme: ' . $scheme, $currentRequest);
            }

            if ($uri->getHost() === '') {
                throw new RequestException('Request URI must include a host', $currentRequest);
            }

            if ($scheme === 'https' && !extension_loaded('openssl')) {
                throw new RequestException('HTTPS requests require the OpenSSL extension', $currentRequest);
            }

            $origin = Origin::fromUri($uri);
            $response = $this->sendOnce($currentRequest, $body, $origin, $deadline, array_keys($suppressedHeaders));

            if (!$this->options->followRedirects) {
                return $response;
            }

            $status = $response->getStatusCode();

            if (!in_array($status, self::REDIRECT_STATUSES, true)) {
                return $response;
            }

            $locations = $response->getHeader('Location');
            $location = $locations === [] ? '' : trim($locations[0]);

            if ($location === '') {
                return $response;
            }

            if ($redirects >= $this->options->maxRedirects) {
                $this->discardResponseBody($response);

                throw new TooManyRedirectsException(
                    'Too many redirects (maximum ' . $this->options->maxRedirects . ')',
                );
            }

            $redirects++;
            $this->discardResponseBody($response);

            try {
                $newUri = RedirectResolver::resolve($currentRequest->getUri(), $location);
            } catch (\Throwable $error) {
                throw new HttpClientException('Invalid redirect location: ' . $location, 0, $error);
            }

            $newScheme = strtolower($newUri->getScheme());

            if ($newScheme !== 'http' && $newScheme !== 'https') {
                throw new RequestException('Redirect to unsupported URI scheme: ' . $newScheme, $currentRequest);
            }

            $oldOrigin = $origin;
            $newOrigin = Origin::fromUri($newUri);
            $newRequest = $currentRequest->withUri($newUri)->withoutHeader('Host');
            $newBody = $body;
            $method = $currentRequest->getMethod();
            $upperMethod = strtoupper($method);

            if ($status === 303 || (($status === 301 || $status === 302) && $upperMethod === 'POST')) {
                $method = 'GET';
                $newBody = RequestBody::empty($newRequest);
                $newRequest = $newRequest
                    ->withMethod($method)
                    ->withoutHeader('Content-Type')
                    ->withoutHeader('Content-Length')
                    ->withoutHeader('Transfer-Encoding');
            } elseif (!$body->rewind()) {
                throw new RequestException(
                    'Cannot resend non-rewindable request body after redirect',
                    $currentRequest,
                );
            }

            if (!$oldOrigin->equals($newOrigin)) {
                foreach ($this->options->sensitiveHeaders as $sensitiveName) {
                    $suppressedHeaders[$sensitiveName] = true;
                    $newRequest = $newRequest->withoutHeader($sensitiveName);
                }
            }

            $currentRequest = $newRequest;
            $body = $newBody;
        }
    }

    /**
     * @param list<string> $suppressedHeaders
     */
    private function sendOnce(
        RequestInterface $request,
        RequestBody $body,
        Origin $origin,
        ?int $deadline,
        array $suppressedHeaders = [],
    ): ResponseInterface {
        if ($origin->scheme === 'http' && $this->options->http2) {
            if ($this->options->h2c) {
                return $this->sendHttp2Cleartext($request, $body, $origin, $deadline, $suppressedHeaders);
            }

            if ($this->options->h2cUpgrade) {
                return $this->sendH2cUpgrade($request, $body, $origin, $deadline, $suppressedHeaders);
            }
        }

        if ($origin->scheme === 'https' && $this->options->http2) {
            return $this->sendHttps($request, $body, $origin, $deadline, $suppressedHeaders);
        }

        return $this->sendHttp1Once($request, $body, $origin, $deadline, null, false, $suppressedHeaders);
    }

    /**
     * @param list<string> $suppressedHeaders
     */
    private function sendHttp1Once(
        RequestInterface $request,
        RequestBody $body,
        Origin $origin,
        ?int $deadline,
        ?Connection $presetConnection = null,
        bool $presetReused = false,
        array $suppressedHeaders = [],
    ): ResponseInterface {
        $length = $body->getLength();
        $chunked = $length === null;
        $serialized = RequestSerializer::buildHead(
            $request,
            $this->options,
            $length,
            $chunked,
            origin: $origin,
            suppressedHeaders: $suppressedHeaders,
        );
        $method = strtoupper($request->getMethod());
        $retried = false;
        $provided = $presetConnection;

        while (true) {
            if ($provided !== null) {
                $connection = $provided;
                $provided = null;
                $isReused = $presetReused;
                $presetReused = false;
            } else {
                $connection = $this->pool->acquire($origin);
                $isReused = $connection !== null;

                if ($connection === null) {
                    try {
                        while (true) {
                            $this->reconcileHttp2Slots();

                            if ($this->pool->tryReserve($origin)) {
                                try {
                                    $connection = Connection::connect(
                                        $origin,
                                        $this->options,
                                        $this->connectDeadline($deadline),
                                        $this->loop,
                                        $this->timeouts,
                                        [],
                                        $this->resolver,
                                    );
                                } catch (\Throwable $error) {
                                    $this->pool->releaseReservation($origin);
                                    throw $error;
                                }

                                $this->pool->trackReserved($connection, $origin);
                                break;
                            }

                            $this->pool->waitForAvailability($origin, $deadline);
                            $this->reconcileHttp2Slots();
                            $connection = $this->pool->acquire($origin);

                            if ($connection !== null) {
                                $isReused = true;
                                break;
                            }
                        }
                    } catch (TransportException $error) {
                        throw $this->mapTransportException($error, $request);
                    }
                }
            }

            $bytesBefore = $connection->getBytesRead();
            $connection->setHoldOpen(true);

            try {
                if ($chunked || $length > 0) {
                    [$head, $bodyWritten] = $this->exchangeHttp1Head(
                        $request,
                        $connection,
                        $serialized,
                        $body,
                        $length,
                        $chunked,
                        $method,
                        $deadline,
                    );
                    $baseReusable = $bodyWritten && $this->canReuseHttp1Base($serialized, $head);
                } else {
                    $connection->writeAll($serialized->data, $deadline);
                    $head = $this->reader->readHead($connection, $method, $deadline);
                    $baseReusable = $this->canReuseHttp1Base($serialized, $head);
                }

                $source = new Http1ResponseSource(
                    $connection,
                    $head,
                    $this->options,
                    $baseReusable,
                    $this->pool,
                    $origin,
                );

                return $this->buildResponseFromSource(
                    $request,
                    $head->status,
                    $head->version,
                    $head->reason,
                    $head->headers,
                    $source,
                    $deadline,
                );
            } catch (TransportException $error) {
                $received = $connection->getBytesRead() - $bytesBefore;
                $connection->close();
                $this->pool->discard($origin, $connection);

                if (
                    $isReused
                    && $received === 0
                    && !$retried
                    && self::isIdempotent($method)
                    && $body->rewind()
                ) {
                    $retried = true;

                    continue;
                }

                throw $this->mapTransportException($error, $request);
            } catch (StreamClosedException $error) {
                $connection->close();
                $this->pool->discard($origin, $connection);

                throw $this->mapTransportException(
                    new TransportException('Connection closed by peer', false, $error),
                    $request,
                );
            } catch (ProtocolException $error) {
                $connection->close();
                $this->pool->discard($origin, $connection);

                throw new HttpClientException($error->getMessage(), 0, $error);
            } catch (\Throwable $error) {
                $connection->close();
                $this->pool->discard($origin, $connection);

                throw $error;
            }
        }
    }

    /**
     * @param list<string> $suppressedHeaders
     */
    private function sendHttps(
        RequestInterface $request,
        RequestBody $body,
        Origin $origin,
        ?int $deadline,
        array $suppressedHeaders = [],
    ): ResponseInterface {
        $method = strtoupper($request->getMethod());
        $retried = false;

        while (true) {
            $h2 = $this->http2Pool->acquire($origin);
            $this->reconcileHttp2Slots();

            if ($h2 !== null) {
                try {
                    return $this->sendHttp2Attempt($request, $body, $origin, $h2, $deadline, $suppressedHeaders);
                } catch (TransportException $error) {
                    $this->releaseHttp2AfterError($origin, $h2);

                    if (
                        !$retried
                        && !$error->isTimeout()
                        && self::isIdempotent($method)
                        && $body->rewind()
                    ) {
                        $retried = true;

                        continue;
                    }

                    throw $this->mapTransportException($error, $request);
                } catch (ProtocolException $error) {
                    $this->releaseHttp2AfterError($origin, $h2);

                    throw new HttpClientException($error->getMessage(), 0, $error);
                }
            }

            $connection = $this->pool->acquire($origin);

            if ($connection !== null) {
                return $this->sendHttp1Once($request, $body, $origin, $deadline, $connection, true, $suppressedHeaders);
            }

            $key = $origin->getKey();

            if (isset($this->pendingConnections[$key])) {
                $pending = $this->pendingConnections[$key];

                try {
                    await($pending->getFuture());
                } catch (\Throwable $error) {
                    $this->throwMappedConnectionError($error, $request);
                }

                continue;
            }

            $pending = new Deferred($this->loop);
            $this->pendingConnections[$key] = $pending;
            $slotReserved = false;
            $reusedConnection = false;
            $connection = null;
            $h2 = null;

            try {
                while (true) {
                    $this->reconcileHttp2Slots();

                    if ($this->pool->tryReserve($origin)) {
                        $slotReserved = true;
                        break;
                    }

                    $this->pool->waitForAvailability($origin, $deadline);
                    $this->reconcileHttp2Slots();
                    $connection = $this->pool->acquire($origin);

                    if ($connection !== null) {
                        $reusedConnection = true;
                        break;
                    }
                }

                if ($slotReserved) {
                    $connectDeadline = $this->connectDeadline($deadline);

                    try {
                        $connection = Connection::connect(
                            $origin,
                            $this->options,
                            $connectDeadline,
                            $this->loop,
                            $this->timeouts,
                            ['h2', 'http/1.1'],
                            $this->resolver,
                        );
                    } catch (\Throwable $error) {
                        $slotReserved = false;
                        $this->pool->releaseReservation($origin);

                        throw $error;
                    }

                    if ($connection->getAlpnProtocol() === 'h2') {
                        $h2 = new Http2Connection(
                            $connection,
                            $this->options,
                            $this->loop,
                            $this->dispatchPush(...),
                            $origin,
                            $this->timeouts,
                        );
                        $h2->start($connectDeadline);
                        $this->registerHttp2($origin, $h2);
                        $slotReserved = false;
                    } else {
                        $this->pool->trackReserved($connection, $origin);
                        $slotReserved = false;
                    }
                }

                if (!$pending->isSettled()) {
                    $pending->resolve(null);
                }
            } catch (\Throwable $error) {
                if ($slotReserved) {
                    $this->pool->releaseReservation($origin);
                    $slotReserved = false;
                }

                if ($connection !== null) {
                    $connection->close();
                    $this->pool->discard($origin, $connection);
                }

                if (!$pending->isSettled()) {
                    $pending->reject($error);
                }

                $this->throwMappedConnectionError($error, $request);
            } finally {
                unset($this->pendingConnections[$key]);
            }

            if ($h2 !== null) {
                try {
                    return $this->sendHttp2Attempt($request, $body, $origin, $h2, $deadline, $suppressedHeaders);
                } catch (TransportException $error) {
                    $this->releaseHttp2AfterError($origin, $h2);

                    throw $this->mapTransportException($error, $request);
                } catch (ProtocolException $error) {
                    $this->releaseHttp2AfterError($origin, $h2);

                    throw new HttpClientException($error->getMessage(), 0, $error);
                }
            }

            return $this->sendHttp1Once(
                $request,
                $body,
                $origin,
                $deadline,
                $connection,
                $reusedConnection,
                $suppressedHeaders,
            );
        }
    }

    /**
     * @param list<string> $suppressedHeaders
     */
    private function sendHttp2Cleartext(
        RequestInterface $request,
        RequestBody $body,
        Origin $origin,
        ?int $deadline,
        array $suppressedHeaders = [],
    ): ResponseInterface {
        $method = strtoupper($request->getMethod());
        $retried = false;

        while (true) {
            $h2 = $this->http2Pool->acquire($origin);
            $this->reconcileHttp2Slots();
            $isReused = $h2 !== null;

            if ($h2 === null) {
                $key = $origin->getKey();

                if (isset($this->pendingConnections[$key])) {
                    $pending = $this->pendingConnections[$key];

                    try {
                        await($pending->getFuture());
                    } catch (\Throwable $error) {
                        $this->throwMappedConnectionError($error, $request);
                    }

                    continue;
                }

                $pending = new Deferred($this->loop);
                $this->pendingConnections[$key] = $pending;
                $connection = null;
                $slotReserved = false;

                try {
                    while (true) {
                        $this->reconcileHttp2Slots();

                        if ($this->pool->tryReserve($origin)) {
                            $slotReserved = true;
                            break;
                        }

                        $this->pool->waitForAvailability($origin, $deadline);
                        $this->reconcileHttp2Slots();
                    }

                    $connectDeadline = $this->connectDeadline($deadline);

                    try {
                        $connection = Connection::connect(
                            $origin,
                            $this->options,
                            $connectDeadline,
                            $this->loop,
                            $this->timeouts,
                            [],
                            $this->resolver,
                        );
                    } catch (\Throwable $error) {
                        $slotReserved = false;
                        $this->pool->releaseReservation($origin);

                        throw $error;
                    }

                    $h2 = new Http2Connection(
                        $connection,
                        $this->options,
                        $this->loop,
                        $this->dispatchPush(...),
                        $origin,
                        $this->timeouts,
                    );
                    $h2->start($connectDeadline);
                    $this->registerHttp2($origin, $h2);
                    $slotReserved = false;

                    if (!$pending->isSettled()) {
                        $pending->resolve(null);
                    }
                } catch (\Throwable $error) {
                    if ($slotReserved) {
                        $this->pool->releaseReservation($origin);
                        $slotReserved = false;
                    }

                    if ($connection !== null) {
                        $connection->close();
                        $this->pool->discard($origin, $connection);
                    }

                    if (!$pending->isSettled()) {
                        $pending->reject($error);
                    }

                    $this->throwMappedConnectionError($error, $request);
                } finally {
                    unset($this->pendingConnections[$key]);
                }
            }

            try {
                return $this->sendHttp2Attempt($request, $body, $origin, $h2, $deadline, $suppressedHeaders);
            } catch (TransportException $error) {
                $this->releaseHttp2AfterError($origin, $h2);

                if (
                    $isReused
                    && !$retried
                    && !$error->isTimeout()
                    && self::isIdempotent($method)
                    && $body->rewind()
                ) {
                    $retried = true;

                    continue;
                }

                throw $this->mapTransportException($error, $request);
            } catch (ProtocolException $error) {
                $this->releaseHttp2AfterError($origin, $h2);

                throw new HttpClientException($error->getMessage(), 0, $error);
            }
        }
    }

    /**
     * @param list<string> $suppressedHeaders
     */
    private function sendH2cUpgrade(
        RequestInterface $request,
        RequestBody $body,
        Origin $origin,
        ?int $deadline,
        array $suppressedHeaders = [],
    ): ResponseInterface {
        $method = strtoupper($request->getMethod());
        $retried = false;

        while (true) {
            $response = $this->trySendPooledH2c(
                $request,
                $body,
                $origin,
                $deadline,
                $method,
                $retried,
                $suppressedHeaders,
            );

            if ($response !== null) {
                return $response;
            }

            $connection = $this->pool->acquire($origin);

            if ($connection !== null) {
                return $this->sendHttp1Once($request, $body, $origin, $deadline, $connection, true, $suppressedHeaders);
            }

            $key = $origin->getKey();

            if (isset($this->pendingConnections[$key])) {
                $pending = $this->pendingConnections[$key];

                try {
                    await($pending->getFuture());
                } catch (\Throwable $error) {
                    $this->throwMappedConnectionError($error, $request);
                }

                continue;
            }

            return $this->performH2cUpgrade($request, $body, $origin, $deadline, $method, $key, $suppressedHeaders);
        }
    }

    /**
     * @param list<string> $suppressedHeaders
     */
    private function trySendPooledH2c(
        RequestInterface $request,
        RequestBody $body,
        Origin $origin,
        ?int $deadline,
        string $method,
        bool &$retried,
        array $suppressedHeaders = [],
    ): ?ResponseInterface {
        while (true) {
            $h2 = $this->http2Pool->acquire($origin);
            $this->reconcileHttp2Slots();

            if ($h2 === null) {
                return null;
            }

            try {
                return $this->sendHttp2Attempt($request, $body, $origin, $h2, $deadline, $suppressedHeaders);
            } catch (TransportException $error) {
                $this->releaseHttp2AfterError($origin, $h2);

                if (
                    !$retried
                    && !$error->isTimeout()
                    && self::isIdempotent($method)
                    && $body->rewind()
                ) {
                    $retried = true;

                    continue;
                }

                throw $this->mapTransportException($error, $request);
            } catch (ProtocolException $error) {
                $this->releaseHttp2AfterError($origin, $h2);

                throw new HttpClientException($error->getMessage(), 0, $error);
            }
        }
    }

    /**
     * @param list<string> $suppressedHeaders
     */
    private function performH2cUpgrade(
        RequestInterface $request,
        RequestBody $body,
        Origin $origin,
        ?int $deadline,
        string $method,
        string $key,
        array $suppressedHeaders = [],
    ): ResponseInterface {
        $pending = new Deferred($this->loop);
        $this->pendingConnections[$key] = $pending;
        $connection = null;
        $h2 = null;
        $slotReserved = false;
        $reusedConnection = false;
        $source = null;

        try {
            $slot = $this->acquireH2cSlot($origin, $deadline);
            $connection = $slot['connection'];
            $slotReserved = $slot['slotReserved'];
            $reusedConnection = $slot['reusedConnection'];

            if ($reusedConnection) {
                if (!$pending->isSettled()) {
                    $pending->resolve(null);
                }
            } else {
                $connectDeadline = $this->connectDeadline($deadline);
                $opened = $this->openH2cUpgradeStream(
                    $request,
                    $body,
                    $origin,
                    $deadline,
                    $connectDeadline,
                    $method,
                    $slotReserved,
                    $suppressedHeaders,
                );
                $connection = $opened['connection'];
                $head = $opened['head'];
                $bodyWritten = $opened['bodyWritten'];
                $serialized = $opened['serialized'];

                if ($head->status === 101) {
                    return $this->completeH2cUpgrade(
                        $request,
                        $origin,
                        $deadline,
                        $connectDeadline,
                        $key,
                        $pending,
                        $connection,
                        $head,
                        $bodyWritten,
                        $h2,
                        $slotReserved,
                    );
                }

                $this->pool->trackReserved($connection, $origin);
                $slotReserved = false;
                $baseReusable = $bodyWritten && $this->canReuseHttp1Base($serialized, $head);
                $source = new Http1ResponseSource(
                    $connection,
                    $head,
                    $this->options,
                    $baseReusable,
                    $this->pool,
                    $origin,
                );

                if (!$pending->isSettled()) {
                    $pending->resolve(null);
                }
            }
        } catch (\Throwable $error) {
            if ($slotReserved) {
                $this->pool->releaseReservation($origin);
                $slotReserved = false;
            }

            if ($h2 !== null) {
                $this->discardHttp2($origin, $h2);
            } elseif ($connection !== null) {
                $connection->close();
                $this->pool->discard($origin, $connection);
            }

            if (!$pending->isSettled()) {
                $pending->reject($error);
            }

            $this->throwMappedConnectionError($error, $request);
        } finally {
            unset($this->pendingConnections[$key]);
        }

        if ($reusedConnection) {
            return $this->sendHttp1Once($request, $body, $origin, $deadline, $connection, true, $suppressedHeaders);
        }

        return $this->buildResponseFromSource(
            $request,
            $head->status,
            $head->version,
            $head->reason,
            $head->headers,
            $source,
            $deadline,
        );
    }

    /**
     * @return array{connection: ?Connection, slotReserved: bool, reusedConnection: bool}
     */
    private function acquireH2cSlot(Origin $origin, ?int $deadline): array
    {
        $slotReserved = false;
        $reusedConnection = false;
        $connection = null;

        while (true) {
            $this->reconcileHttp2Slots();

            if ($this->pool->tryReserve($origin)) {
                $slotReserved = true;
                break;
            }

            $this->pool->waitForAvailability($origin, $deadline);
            $this->reconcileHttp2Slots();
            $connection = $this->pool->acquire($origin);

            if ($connection !== null) {
                $reusedConnection = true;
                break;
            }
        }

        return [
            'connection' => $connection,
            'slotReserved' => $slotReserved,
            'reusedConnection' => $reusedConnection,
        ];
    }

    /**
     * @param list<string> $suppressedHeaders
     * @return array{
     *     connection: Connection,
     *     head: Http1ResponseHead,
     *     bodyWritten: bool,
     *     serialized: SerializedRequest
     * }
     */
    private function openH2cUpgradeStream(
        RequestInterface $request,
        RequestBody $body,
        Origin $origin,
        ?int $deadline,
        ?int $connectDeadline,
        string $method,
        bool &$slotReserved,
        array $suppressedHeaders = [],
    ): array {
        try {
            $connection = Connection::connect(
                $origin,
                $this->options,
                $connectDeadline,
                $this->loop,
                $this->timeouts,
                [],
                $this->resolver,
            );
        } catch (\Throwable $error) {
            $slotReserved = false;
            $this->pool->releaseReservation($origin);

            throw $error;
        }

        try {
            $connection->setHoldOpen(true);
            $settingsPayload = Http2Connection::createLocalSettings($this->options)->toFrame()->payload;
            $encodedSettings = rtrim(strtr(base64_encode($settingsPayload), '+/', '-_'), '=');
            $length = $body->getLength();
            $chunked = $length === null;
            $serialized = RequestSerializer::buildHead(
                $request,
                $this->options,
                $length,
                $chunked,
                'Upgrade, HTTP2-Settings',
                'h2c',
                $encodedSettings,
                $origin,
                $suppressedHeaders,
            );
            $connection->writeAll($serialized->data, $deadline);
            [$head, $bodyWritten] = $this->exchangeH2cUpgradeHead(
                $request,
                $connection,
                $body,
                $length,
                $chunked,
                $method,
                $deadline,
            );
        } catch (\Throwable $error) {
            if ($slotReserved) {
                $this->pool->releaseReservation($origin);
                $slotReserved = false;
            }

            $connection->close();
            $this->pool->discard($origin, $connection);

            throw $error;
        }

        return [
            'connection' => $connection,
            'head' => $head,
            'bodyWritten' => $bodyWritten,
            'serialized' => $serialized,
        ];
    }

    /**
     * @param Deferred<mixed> $pending
     * @param-out Http2Connection $h2
     */
    private function completeH2cUpgrade(
        RequestInterface $request,
        Origin $origin,
        ?int $deadline,
        ?int $connectDeadline,
        string $key,
        Deferred $pending,
        Connection $connection,
        Http1ResponseHead $head,
        bool $bodyWritten,
        ?Http2Connection &$h2,
        bool &$slotReserved,
    ): ResponseInterface {
        if (!$bodyWritten) {
            throw new ProtocolException('Server switched protocols before request body was fully sent');
        }

        if (
            $head->version !== '1.1'
            || !self::hasHeaderToken($head->headers, 'upgrade', 'h2c')
            || !self::hasHeaderToken($head->headers, 'connection', 'upgrade')
        ) {
            throw new ProtocolException('Invalid HTTP/1.1 101 response for h2c upgrade');
        }

        $h2 = new Http2Connection(
            $connection,
            $this->options,
            $this->loop,
            $this->dispatchPush(...),
            $origin,
            $this->timeouts,
        );
        $response = $this->awaitH2cUpgrade($request, $origin, $h2, $connectDeadline, $deadline, $key, $pending, $slotReserved);

        return $this->buildHttp2Response(
            $request,
            $origin,
            $h2,
            $response,
            $deadline,
        );
    }

    /**
     * @param Deferred<mixed> $pending
     */
    private function awaitH2cUpgrade(
        RequestInterface $request,
        Origin $origin,
        Http2Connection $h2,
        ?int $connectDeadline,
        ?int $deadline,
        string $key,
        Deferred $pending,
        bool &$slotReserved,
    ): Http2Response {
        $upgradeStream = $h2->beginUpgrade($request, $connectDeadline);
        $this->registerHttp2($origin, $h2);
        $slotReserved = false;

        if (!$pending->isSettled()) {
            $pending->resolve(null);
        }

        unset($this->pendingConnections[$key]);

        return $h2->awaitUpgradedResponse($upgradeStream, $deadline);
    }

    /**
     * @return array{0: Http1ResponseHead, 1: bool}
     */
    private function exchangeHttp1Head(
        RequestInterface $request,
        Connection $connection,
        SerializedRequest $serialized,
        RequestBody $body,
        ?int $length,
        bool $chunked,
        string $method,
        ?int $deadline,
    ): array {
        $writer = Coroutine::createOn(
            $this->loop,
            function () use ($connection, $serialized, $request, $body, $length, $chunked, $deadline): void {
                $connection->writeAll($serialized->data, $deadline);
                $this->writeRequestBodyHttp1($request, $connection, $body, $length, $chunked, $deadline);
            },
        );
        $reader = Coroutine::createOn(
            $this->loop,
            fn (): Http1ResponseHead => $this->reader->readHead($connection, $method, $deadline),
        );

        return $this->awaitHttp1Head($reader->getFuture(), $writer->getFuture(), $writer, $reader);
    }

    /**
     * @param Future<mixed> $headFuture
     * @param Future<mixed> $writeFuture
     * @return array{0: Http1ResponseHead, 1: bool}
     */
    private function awaitHttp1Head(
        Future $headFuture,
        Future $writeFuture,
        Coroutine $writer,
        Coroutine $reader,
    ): array {
        $race = new Deferred($this->loop);
        $writeError = null;
        $writeFuture->then(
            static function (): void {
            },
            static function (\Throwable $error) use (&$writeError, $race): void {
                $writeError = $error;

                if (!$race->isSettled()) {
                    $race->reject($error);
                }
            },
        );
        $headFuture->then(
            static function (mixed $head) use ($race): void {
                if (!$race->isSettled()) {
                    $race->resolve($head);
                }
            },
            static function (\Throwable $error) use ($race): void {
                if (!$race->isSettled()) {
                    $race->reject($error);
                }
            },
        );

        try {
            $head = await($race->getFuture());
        } catch (\Throwable $error) {
            if ($writeError !== null && $error === $writeError) {
                if (!$writeError instanceof TransportException) {
                    $this->cancelCoroutine($writer);
                    $this->cancelCoroutine($reader);

                    throw $writeError;
                }

                try {
                    $head = await($headFuture);
                } catch (\Throwable $headError) {
                    $this->cancelCoroutine($writer);
                    $this->cancelCoroutine($reader);

                    if ($headError instanceof ProtocolException) {
                        throw $headError;
                    }

                    throw $writeError;
                }

                $this->cancelCoroutine($writer);

                if (!$head instanceof Http1ResponseHead) {
                    $this->cancelCoroutine($reader);

                    throw new ProtocolException('Unexpected HTTP/1.1 response head state');
                }

                return [$head, false];
            }

            $this->cancelCoroutine($writer);
            $this->cancelCoroutine($reader);

            throw $error;
        }

        if (!$head instanceof Http1ResponseHead) {
            $this->cancelCoroutine($writer);
            $this->cancelCoroutine($reader);

            throw new ProtocolException('Unexpected HTTP/1.1 response head state');
        }

        if ($writeError !== null) {
            $this->cancelCoroutine($writer);

            return [$head, false];
        }

        if (!$writeFuture->isFulfilled()) {
            $this->cancelCoroutine($writer);

            return [$head, false];
        }

        return [$head, true];
    }

    /**
     * @return array{0: Http1ResponseHead, 1: bool}
     */
    private function exchangeH2cUpgradeHead(
        RequestInterface $request,
        Connection $connection,
        RequestBody $body,
        ?int $length,
        bool $chunked,
        string $method,
        ?int $deadline,
    ): array {
        if (!$chunked && ($length === null || $length === 0)) {
            return [$this->reader->readHead($connection, $method, $deadline, true), true];
        }

        $writer = Coroutine::createOn(
            $this->loop,
            function () use ($request, $connection, $body, $length, $chunked, $deadline): void {
                $this->writeRequestBodyHttp1($request, $connection, $body, $length, $chunked, $deadline);
            },
        );
        $reader = Coroutine::createOn(
            $this->loop,
            fn (): Http1ResponseHead => $this->reader->readHead($connection, $method, $deadline, true),
        );

        return $this->awaitHttp1Head($reader->getFuture(), $writer->getFuture(), $writer, $reader);
    }

    private function cancelCoroutine(Coroutine $coroutine): void
    {
        if ($coroutine->isTerminated()) {
            return;
        }

        $coroutine->cancel();

        try {
            await($coroutine->getFuture());
        } catch (\Throwable) {
            // Cancellation rejection from the abandoned coroutine is expected.
        }
    }

    /**
     * @param list<string> $suppressedHeaders
     */
    private function sendHttp2Attempt(
        RequestInterface $request,
        RequestBody $body,
        Origin $origin,
        Http2Connection $connection,
        ?int $deadline,
        array $suppressedHeaders = [],
    ): ResponseInterface {
        $response = $connection->sendRequest($request, $body, $deadline, $suppressedHeaders);

        return $this->buildHttp2Response($request, $origin, $connection, $response, $deadline);
    }

    private function buildHttp2Response(
        RequestInterface $request,
        Origin $origin,
        Http2Connection $connection,
        Http2Response $response,
        ?int $deadline,
    ): ResponseInterface {
        try {
            $result = $this->buildResponseFromSource(
                $request,
                $response->status,
                '2.0',
                '',
                $response->headers,
                $response->body,
                $deadline,
            );
        } catch (\Throwable $error) {
            $this->releaseHttp2AfterError($origin, $connection);

            throw $error;
        }

        if (!$this->options->keepAlive) {
            try {
                $bodyStream = $result->getBody();

                if ($bodyStream instanceof ResponseBodyStream) {
                    $result = $result->withBody(new Stream($bodyStream->getContents()));
                }
            } catch (\Throwable $error) {
                $this->releaseHttp2AfterError($origin, $connection);

                throw $error;
            }

            $this->discardHttp2($origin, $connection);

            return $result;
        }

        if ($connection->isClosed()) {
            $this->discardHttp2($origin, $connection);
        } else {
            $this->http2Pool->touch($origin, $connection);
        }

        return $result;
    }

    private function writeRequestBodyHttp1(
        RequestInterface $request,
        Connection $connection,
        RequestBody $body,
        ?int $length,
        bool $chunked,
        ?int $deadline,
    ): void {
        if ($chunked) {
            while (true) {
                $chunk = $body->read(65536);

                if ($chunk === '') {
                    break;
                }

                $connection->writeAll(dechex(strlen($chunk)) . "\r\n" . $chunk . "\r\n", $deadline);
            }

            $connection->writeAll("0\r\n\r\n", $deadline);

            return;
        }

        if ($length === null || $length === 0) {
            return;
        }

        $remaining = $length;

        while ($remaining > 0) {
            $chunk = $body->read(min(65536, $remaining));

            if ($chunk === '') {
                throw new RequestException('Request body ended before declared Content-Length', $request);
            }

            $take = substr($chunk, 0, $remaining);
            $connection->writeAll($take, $deadline);
            $remaining -= strlen($take);
        }
    }

    /**
     * @param array<string, list<string>> $headers
     */
    private function buildResponseFromSource(
        RequestInterface $request,
        int $status,
        string $version,
        string $reason,
        array $headers,
        ResponseBodySource $source,
        ?int $deadline,
    ): ResponseInterface {
        $codings = ResponseDecoder::codingsForResponse($headers, $this->options, $request->getMethod(), $status);

        if ($codings !== null) {
            $raw = $this->readSourceEager($source, $request, $deadline);

            try {
                $decoded = ResponseDecoder::decodeWithCodings($headers, $raw, $this->options, $codings);
            } catch (ProtocolException $error) {
                $source->close();

                throw new HttpClientException($error->getMessage(), 0, $error);
            }

            return new Response($status, $decoded['headers'], $decoded['body'], $version, $reason);
        }

        $threshold = $this->options->responseBufferThreshold;
        $prefetched = '';
        $prefetchedLength = 0;
        $knownLength = $source->getLength();
        $waitForBody = $knownLength !== null && $knownLength <= $threshold;

        try {
            while ($prefetchedLength < $threshold && !$source->isComplete()) {
                $chunk = $source->readChunk($threshold - $prefetchedLength, $waitForBody, $deadline);

                if ($chunk === '') {
                    break;
                }

                $prefetched .= $chunk;
                $prefetchedLength += strlen($chunk);
            }
        } catch (TransportException $error) {
            $source->close();

            throw $this->mapSourceTransportException($error, $request);
        } catch (ProtocolException $error) {
            $source->close();

            throw new HttpClientException($error->getMessage(), 0, $error);
        }

        if ($source->isComplete()) {
            return new Response($status, $headers, $prefetched, $version, $reason);
        }

        $body = new ResponseBodyStream($source, $prefetched, $request, $this->loop, $deadline);

        return new Response($status, $headers, $body, $version, $reason);
    }

    private function readSourceEager(
        ResponseBodySource $source,
        RequestInterface $request,
        ?int $deadline,
    ): string {
        $result = '';

        try {
            while (true) {
                if ($source->isComplete()) {
                    break;
                }

                $chunk = $source->readChunk(65536, true, $deadline);

                if ($chunk === '') {
                    continue;
                }

                $result .= $chunk;
            }
        } catch (TransportException $error) {
            $source->close();

            throw $this->mapSourceTransportException($error, $request);
        } catch (ProtocolException $error) {
            $source->close();

            throw new HttpClientException($error->getMessage(), 0, $error);
        }

        return $result;
    }

    private function discardResponseBody(ResponseInterface $response): void
    {
        $body = $response->getBody();

        if ($body instanceof ResponseBodyStream) {
            $body->close();
        }
    }

    private function canReuseHttp1Base(SerializedRequest $serialized, Http1ResponseHead $head): bool
    {
        if (
            !$this->options->keepAlive
            || $serialized->closeRequested
            || $head->version !== '1.1'
            || $head->connectionClose
        ) {
            return false;
        }

        return true;
    }

    private function connectDeadline(?int $requestDeadline): ?int
    {
        if ($this->options->connectTimeout <= 0.0) {
            return $requestDeadline;
        }

        $candidate = hrtime(true) + (int) ($this->options->connectTimeout * 1_000_000_000);

        if ($requestDeadline === null || $candidate < $requestDeadline) {
            return $candidate;
        }

        return $requestDeadline;
    }

    private function mapTransportException(TransportException $error, RequestInterface $request): HttpClientException
    {
        if ($error->isTimeout()) {
            return new TimeoutException($error->getMessage(), $request, $error);
        }

        return new NetworkException($error->getMessage(), $request, $error);
    }

    private function mapSourceTransportException(
        TransportException $error,
        RequestInterface $request,
    ): HttpClientException {
        if ($error->isTimeout()) {
            return new TimeoutException($error->getMessage(), $request, $error);
        }

        return new NetworkException($error->getMessage(), $request, $error);
    }

    private function throwMappedConnectionError(\Throwable $error, RequestInterface $request): never
    {
        if ($error instanceof TransportException) {
            throw $this->mapTransportException($error, $request);
        }

        if ($error instanceof ProtocolException) {
            throw new HttpClientException($error->getMessage(), 0, $error);
        }

        throw $error;
    }

    private static function isIdempotent(string $method): bool
    {
        return in_array(strtoupper($method), self::IDEMPOTENT_METHODS, true);
    }

    /**
     * @param list<string> $values
     */
    private static function hasConnectionToken(array $values, string $token): bool
    {
        foreach ($values as $value) {
            foreach (explode(',', $value) as $part) {
                if (strtolower(trim($part)) === $token) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array<string, list<string>> $headers
     */
    private static function hasHeaderToken(array $headers, string $name, string $token): bool
    {
        foreach ($headers as $headerName => $values) {
            if (strtolower($headerName) === $name) {
                return self::hasConnectionToken($values, $token);
            }
        }

        return false;
    }
}
