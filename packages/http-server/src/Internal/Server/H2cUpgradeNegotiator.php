<?php

declare(strict_types=1);

namespace Renesans\Http\Internal\Server;

use Psr\Http\Message\ServerRequestInterface;
use Renesans\Http\Internal\Http1BodyStream;
use Renesans\Http\Internal\HttpException;
use Renesans\Http\Message\ServerRequest;
use Renesans\Http\Message\Stream;
use Renesans\Http2\Exception\ProtocolException;
use Renesans\Http2\Frame;
use Renesans\Http2\FrameType;
use Renesans\Http2\Settings;

/**
 * Validates an HTTP/1.1 h2c upgrade request, decodes HTTP2-Settings and
 * rebuilds the request for the HTTP/2 layer.
 *
 * @internal
 */
final class H2cUpgradeNegotiator
{
    /**
     * @param list<string> $connectionTokens
     */
    public function isUpgradeRequest(ServerRequestInterface $request, array $connectionTokens): bool
    {
        if (!\in_array('upgrade', $connectionTokens, true)) {
            return false;
        }

        foreach ($request->getHeader('Upgrade') as $line) {
            foreach (\explode(',', $line) as $part) {
                if (\strtolower(\trim($part)) === 'h2c') {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @throws HttpException when the upgrade request is malformed
     */
    public function negotiate(ServerRequestInterface $request): H2cUpgrade
    {
        if ($request->getProtocolVersion() !== '1.1') {
            throw new HttpException(400, 'HTTP/2 upgrade requires HTTP/1.1');
        }

        $settingsValues = $request->getHeader('HTTP2-Settings');

        if (\count($settingsValues) !== 1) {
            throw new HttpException(400, 'HTTP2-Settings header is required');
        }

        $settingsPayload = self::decodeSettings($settingsValues[0]);

        try {
            Settings::fromFrame(new Frame(FrameType::SETTINGS->value, 0, 0, $settingsPayload));
        } catch (ProtocolException) {
            throw new HttpException(400, 'Invalid HTTP2-Settings payload');
        }

        $requestBody = $request->getBody();

        if ($requestBody instanceof Http1BodyStream) {
            $rawBody = $requestBody->getContents();
            $request = $request->withBody(new Stream($rawBody));
        }

        return new H2cUpgrade($this->rebuildRequest($request), $settingsPayload);
    }

    public static function decodeSettings(string $encoded): string
    {
        $encoded = \trim($encoded);

        if ($encoded === '') {
            return '';
        }

        if (\preg_match('/^[A-Za-z0-9_-]*={0,2}$/D', $encoded) !== 1) {
            throw new HttpException(400, 'Invalid HTTP2-Settings header encoding');
        }

        $encoded = \rtrim($encoded, '=');
        $normalized = \strtr($encoded, '-_', '+/');
        $padding = (4 - (\strlen($normalized) % 4)) % 4;
        $decoded = \base64_decode($normalized . \str_repeat('=', $padding), true);

        if ($decoded === false) {
            throw new HttpException(400, 'Invalid HTTP2-Settings header encoding');
        }

        if (\strlen($decoded) % 6 !== 0) {
            throw new HttpException(400, 'Invalid HTTP2-Settings payload length');
        }

        return $decoded;
    }

    private function rebuildRequest(ServerRequestInterface $request): ServerRequestInterface
    {
        $serverParams = $request->getServerParams();
        $serverParams['SERVER_PROTOCOL'] = 'HTTP/2.0';

        if (\method_exists($request, 'getHeaderMap')) {
            $rawHeaders = $request->getHeaderMap();
        } else {
            $rawHeaders = [];

            foreach ($request->getHeaders() as $name => $values) {
                $rawHeaders[\strtolower($name)] = ['name' => $name, 'values' => $values];
            }
        }

        $forbidden = [
            'connection' => true,
            'keep-alive' => true,
            'proxy-connection' => true,
            'transfer-encoding' => true,
            'upgrade' => true,
            'http2-settings' => true,
            'te' => true,
        ];

        foreach ($rawHeaders['connection']['values'] ?? [] as $connectionValue) {
            foreach (\explode(',', $connectionValue) as $token) {
                $normalized = \strtolower(\trim($token));

                if ($normalized !== '') {
                    $forbidden[$normalized] = true;
                }
            }
        }

        $headers = [];

        foreach ($rawHeaders as $key => $header) {
            $lower = \strtolower((string) $key);

            if (isset($forbidden[$lower])) {
                continue;
            }

            $values = [];

            foreach ($header['values'] as $value) {
                $values[] = (string) $value;
            }

            if ($values === []) {
                continue;
            }

            $headers[$lower] = ['name' => $lower, 'values' => $values];
        }

        if (isset($headers['te'])) {
            unset($headers['te']);
        }

        $http2Request = ServerRequest::fromTrustedParts(
            $request->getMethod(),
            $request->getUri(),
            $headers,
            $request->getBody(),
            '2.0',
            $serverParams,
        );

        if ($request->getCookieParams() !== []) {
            $http2Request = $http2Request->withCookieParams($request->getCookieParams());
        }

        if ($request->getParsedBody() !== null) {
            $http2Request = $http2Request->withParsedBody($request->getParsedBody());
        }

        if ($request->getUploadedFiles() !== []) {
            $http2Request = $http2Request->withUploadedFiles($request->getUploadedFiles());
        }

        return $http2Request;
    }
}
