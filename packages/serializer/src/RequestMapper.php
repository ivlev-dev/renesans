<?php

declare(strict_types=1);

namespace Renesans\Serializer;

use LogicException;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Serializer\Exception\MalformedPayloadException;
use Renesans\Serializer\Exception\UnsupportedMediaTypeException;
use Renesans\Validation\Validator;

final class RequestMapper
{
    private readonly Denormalizer $denormalizer;

    private JsonDecoder $jsonDecoder;

    private XmlDecoder $xmlDecoder;

    public function __construct(
        private readonly ?Validator $validator = null,
        ?Denormalizer $denormalizer = null,
    ) {
        $this->denormalizer = $denormalizer ?? new Denormalizer();
        $this->jsonDecoder = new JsonDecoder();
        $this->xmlDecoder = new XmlDecoder();
    }

    public function getValidator(): ?Validator
    {
        return $this->validator;
    }

    public function getDenormalizer(): Denormalizer
    {
        return $this->denormalizer;
    }

    /**
     * @return array<array-key, mixed>
     */
    public function parse(ServerRequestInterface $request): array
    {
        $isXml = $this->isXmlRequest($request);

        return $this->parseBody($request, $isXml);
    }

    public function map(ServerRequestInterface $request, string $class): object
    {
        $isXml = $this->isXmlRequest($request);
        $data = $this->parseBody($request, $isXml);

        return $this->denormalizer->denormalize($data, $class, $isXml);
    }

    /**
     * @param list<string>|null $groups
     */
    public function mapAndValidate(ServerRequestInterface $request, string $class, ?array $groups = null): object
    {
        if ($this->validator === null) {
            throw new LogicException('Validator is not configured for RequestMapper');
        }

        $object = $this->map($request, $class);
        $this->validator->validateOrThrow($object, $groups);

        return $object;
    }

    public function mapJson(string $json, string $class): object
    {
        $data = $this->jsonDecoder->decodeArray($json);

        return $this->denormalizer->denormalize($data, $class, false);
    }

    public function mapXml(string $xml, string $class): object
    {
        $data = $this->xmlDecoder->decode($xml);

        return $this->denormalizer->denormalize($data, $class, true);
    }

    private function isXmlRequest(ServerRequestInterface $request): bool
    {
        $mediaType = $this->mediaType($request);

        if ($mediaType === 'application/json' || str_ends_with($mediaType, '+json')) {
            return false;
        }

        if (
            $mediaType === 'application/xml'
            || $mediaType === 'text/xml'
            || str_ends_with($mediaType, '+xml')
        ) {
            return true;
        }

        throw new UnsupportedMediaTypeException($mediaType);
    }

    /**
     * @return array<array-key, mixed>
     */
    private function parseBody(ServerRequestInterface $request, bool $xml): array
    {
        $body = (string) $request->getBody();

        if ($body === '' || strspn($body, " \t\n\r\0\x0B") === strlen($body)) {
            throw new MalformedPayloadException('Request body must not be empty');
        }

        if ($xml) {
            return $this->xmlDecoder->decode($body);
        }

        return $this->jsonDecoder->decodeArray($body);
    }

    private function mediaType(ServerRequestInterface $request): string
    {
        $header = $request->getHeaderLine('Content-Type');

        if ($header === '') {
            return '';
        }

        $separator = strpos($header, ';');
        if ($separator !== false) {
            $header = substr($header, 0, $separator);
        }

        return strtolower(trim($header));
    }
}
