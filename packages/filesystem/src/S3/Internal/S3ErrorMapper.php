<?php

declare(strict_types=1);

namespace Renesans\Filesystem\S3\Internal;

use Psr\Http\Message\ResponseInterface;
use Renesans\Filesystem\Exception\S3Exception;

/**
 * Maps S3 HTTP/XML failures to S3 exceptions.
 *
 * @internal
 */
final class S3ErrorMapper
{
    public function __construct(private readonly S3XmlParser $xml)
    {
    }

    public function assertSuccessful(ResponseInterface $response): void
    {
        $status = $response->getStatusCode();
        if ($status >= 200 && $status < 300) {
            return;
        }

        $this->throwS3Error($response);
    }

    public function throwS3Error(ResponseInterface $response, ?string $body = null): never
    {
        $status = $response->getStatusCode();
        $xml = $body ?? (string) $response->getBody();
        $error = $this->xml->parseErrorXml($xml);
        $message = 'S3 request failed with status ' . $status;

        if ($error['code'] !== null || $error['message'] !== null) {
            $message = 'S3 error';
            if ($error['code'] !== null) {
                $message .= ' ' . $error['code'];
            }
            if ($error['message'] !== null) {
                $message .= ': ' . $error['message'];
            }
        }

        throw new S3Exception($message, $status, $error['code'], $error['requestId']);
    }

    public function assertBodyHasNoErrors(ResponseInterface $response, string $message): void
    {
        $xml = (string) $response->getBody();
        if (trim($xml) === '') {
            return;
        }

        $error = $this->xml->parseErrorXml($xml);
        if ($error['code'] === null && $error['message'] === null) {
            return;
        }

        if ($error['code'] !== null) {
            $message .= ' ' . $error['code'];
        }
        if ($error['message'] !== null) {
            $message .= ': ' . $error['message'];
        }

        throw new S3Exception($message, $response->getStatusCode(), $error['code'], $error['requestId']);
    }
}
