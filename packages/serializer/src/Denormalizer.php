<?php

declare(strict_types=1);

namespace Renesans\Serializer;

use Renesans\Serializer\Internal\DenormalizerHydrator;
use Renesans\Serializer\Internal\DenormalizerMetadataFactory;
use Renesans\Serializer\Internal\DenormalizerTypeResolver;

final class Denormalizer
{
    private readonly DenormalizerHydrator $hydrator;

    private ?JsonDecoder $jsonDecoder = null;

    private ?XmlDecoder $xmlDecoder = null;

    public function __construct(bool $strict = false)
    {
        $types = new DenormalizerTypeResolver();
        $metadata = new DenormalizerMetadataFactory($types);
        $this->hydrator = new DenormalizerHydrator($types, $metadata, $strict);
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public function denormalize(array $data, string $class, bool $xml = false): object
    {
        return $this->hydrator->hydrate($data, $class, $xml, '');
    }

    public function denormalizeJson(string $json, string $class): object
    {
        $data = ($this->jsonDecoder ??= new JsonDecoder())->decodeArray($json);

        return $this->denormalize($data, $class, false);
    }

    public function denormalizeXml(string $xml, string $class): object
    {
        $data = ($this->xmlDecoder ??= new XmlDecoder())->decode($xml);

        return $this->denormalize($data, $class, true);
    }
}
