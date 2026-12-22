<?php

declare(strict_types=1);

namespace Renesans\Filesystem\S3\Internal;

use Closure;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\ResponseInterface;
use Renesans\Filesystem\Exception\S3Exception;
use Renesans\Filesystem\S3\SigV4Signer;
use Renesans\Http\Message\Request;

/**
 * Signs and dispatches S3 HTTP requests.
 *
 * @internal
 */
final class S3RequestSender
{
    private const EMPTY_SHA256 = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

    /**
     * @var Closure(): int
     */
    private readonly Closure $clock;

    /**
     * @param (callable(): int)|null $clock
     */
    public function __construct(
        private readonly ClientInterface $client,
        private readonly SigV4Signer $signer,
        private readonly S3PathResolver $paths,
        ?callable $clock = null,
    ) {
        $this->clock = $clock !== null ? Closure::fromCallable($clock) : static fn (): int => time();
    }

    public function now(): int
    {
        return ($this->clock)();
    }

    /**
     * @param array<string, string> $query
     * @param array<string, string> $headers
     */
    public function send(
        string $method,
        string $rawPath,
        array $query,
        array $headers,
        ?string $body,
        ?string $payloadHash = null,
    ): ResponseInterface {
        $payload = $body ?? '';
        $hash = $payloadHash ?? ($payload === '' ? self::EMPTY_SHA256 : hash('sha256', $payload));
        $signingHeaders = $headers;
        $signingHeaders['host'] = $this->paths->hostHeader();
        $signingHeaders['x-amz-content-sha256'] = $hash;

        $signedHeaders = $this->signer->signRequest(
            $method,
            $rawPath,
            $query,
            $signingHeaders,
            $hash,
            $this->now(),
        );

        $canonicalQuery = SigV4Signer::canonicalQuery($query);
        $url = $this->paths->absoluteUrl($rawPath);
        if ($canonicalQuery !== '') {
            $url .= '?' . $canonicalQuery;
        }

        $request = new Request($method, $url, $signedHeaders, $body ?? '');

        try {
            return $this->client->sendRequest($request);
        } catch (ClientExceptionInterface $exception) {
            throw new S3Exception('S3 request failed: ' . $exception->getMessage(), 0, null, null, $exception);
        }
    }

    public function presignGet(string $rawPath, int $timestamp, int $ttl): string
    {
        return $this->signer->presign(
            'GET',
            $rawPath,
            [],
            ['host' => $this->paths->hostHeader()],
            $timestamp,
            $ttl,
        );
    }
}
