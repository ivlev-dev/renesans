<?php

declare(strict_types=1);

namespace Renesans\Quic\Http3;

/**
 * State of an HTTP/3 server push: the PUSH_PROMISE request metadata together
 * with the response delivered on the push stream.
 */
final class Http3Push
{
    public bool $promiseReceived = false;

    public bool $headersReceived = false;

    public ?int $streamId = null;

    public ?int $status = null;

    /** @var list<array{0: string, 1: string}> */
    public array $responseHeaders = [];

    /** @var list<array{0: string, 1: string}> */
    public array $trailers = [];

    public string $body = '';

    public bool $finished = false;

    public bool $cancelled = false;

    public ?int $cancelErrorCode = null;

    /**
     * @param list<array{0: string, 1: string}> $requestHeaders
     */
    public function __construct(
        public readonly int $pushId,
        public readonly int $requestStreamId,
        public readonly string $method,
        public readonly string $path,
        public readonly string $authority,
        public readonly string $scheme,
        public readonly array $requestHeaders = [],
        public ?Http3Priority $priority = null,
    ) {
    }

    public function requestHeader(string $name): ?string
    {
        return self::findHeader($this->requestHeaders, $name);
    }

    public function header(string $name): ?string
    {
        return self::findHeader($this->responseHeaders, $name);
    }

    public function responseHeader(string $name): ?string
    {
        return self::findHeader($this->responseHeaders, $name);
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     */
    private static function findHeader(array $headers, string $name): ?string
    {
        $name = \strtolower($name);

        foreach ($headers as [$headerName, $value]) {
            if (\strtolower($headerName) === $name) {
                return $value;
            }
        }

        return null;
    }
}
