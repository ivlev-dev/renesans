<?php

declare(strict_types=1);

namespace Renesans\Http\Serialization;

use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Http\Exception\NotAcceptableException;
use Renesans\Http\Message\Response;

/**
 * Negotiates the response representation from Accept and serializes handler
 * results (arrays, DTOs, JsonSerializable, scalars, null). JSON always works
 * out of the box; XML (or any other media type) is enabled by passing a
 * PayloadFormatterInterface, e.g. an adapter around Renesans\Serializer.
 */
final class ContentNegotiator
{
    private const string JSON_MEDIA_TYPE = 'application/json';

    private const int NEGOTIATE_CACHE_LIMIT = 1024;

    /** @var array<string, string|null> */
    private static array $negotiateCache = [];

    private readonly ?PayloadFormatterInterface $xmlFormatter;

    /** @var mixed PayloadNormalizerInterface|callable|object with normalize()|null */
    private readonly mixed $normalizer;

    private readonly DefaultPayloadNormalizer $defaultNormalizer;

    private readonly JsonFormatter $jsonFormatter;

    public function __construct(
        mixed $normalizer = null,
        ?PayloadFormatterInterface $xmlFormatter = null,
    ) {
        $this->normalizer = $normalizer;
        $this->xmlFormatter = $xmlFormatter;

        if ($xmlFormatter !== null && \strtolower($xmlFormatter->mediaType()) === self::JSON_MEDIA_TYPE) {
            throw new InvalidArgumentException('XML formatter must not use the application/json media type');
        }

        if (
            $normalizer !== null
            && !$normalizer instanceof PayloadNormalizerInterface
            && !\is_callable($normalizer)
            && !(\is_object($normalizer) && \method_exists($normalizer, 'normalize'))
        ) {
            throw new InvalidArgumentException(
                'Normalizer must implement ' . PayloadNormalizerInterface::class . ', be callable or expose normalize()',
            );
        }

        $this->defaultNormalizer = new DefaultPayloadNormalizer();
        $this->jsonFormatter = new JsonFormatter();
    }

    public function toResponse(mixed $result, ?ServerRequestInterface $request = null, int $status = 200): ResponseInterface
    {
        if ($result instanceof ResponseInterface) {
            return $result;
        }

        $mediaType = $this->negotiate($request?->getHeaderLine('Accept') ?? '');
        $normalize = $this->normalize(...);
        $formatter = $mediaType === self::JSON_MEDIA_TYPE ? $this->jsonFormatter : $this->xmlFormatter;

        if ($formatter === null) {
            throw new NotAcceptableException(\sprintf('Media type %s is not available', $mediaType));
        }

        $body = $formatter->format($result, $normalize);

        return new Response($status, ['Content-Type' => $formatter->mediaType()], $body);
    }

    public function normalize(mixed $value, bool $xml = false): mixed
    {
        $normalizer = $this->normalizer;

        if ($normalizer === null) {
            return $this->defaultNormalizer->normalize($value, $xml);
        }

        if ($normalizer instanceof PayloadNormalizerInterface) {
            return $normalizer->normalize($value, $xml);
        }

        if (\is_object($normalizer) && \method_exists($normalizer, 'normalize')) {
            return \call_user_func([$normalizer, 'normalize'], $value, $xml);
        }

        if (\is_callable($normalizer)) {
            return $normalizer($value, $xml);
        }

        throw new SerializationException('Configured payload normalizer is not usable');
    }

    /**
     * Returns the canonical media type that should be produced for the given
     * Accept header, or throws NotAcceptableException (406).
     */
    public function negotiate(string $acceptHeader): string
    {
        $acceptHeader = \trim($acceptHeader);

        if (
            $acceptHeader === ''
            || $acceptHeader === 'application/json'
            || $acceptHeader === '*/*'
            || $acceptHeader === '*'
        ) {
            return self::JSON_MEDIA_TYPE;
        }

        $xmlMediaType = $this->xmlFormatter === null ? null : \strtolower($this->xmlFormatter->mediaType());
        $cacheKey = ($xmlMediaType === null ? '0:' : '1:' . \strlen($xmlMediaType) . ':' . $xmlMediaType) . $acceptHeader;

        if (\array_key_exists($cacheKey, self::$negotiateCache)) {
            $cached = self::$negotiateCache[$cacheKey];

            if ($cached === null) {
                throw new NotAcceptableException('No acceptable representation is available');
            }

            return $cached;
        }

        $ranges = $this->parseAccept($acceptHeader);

        if ($ranges === []) {
            return self::JSON_MEDIA_TYPE;
        }

        $candidates = [self::JSON_MEDIA_TYPE];

        if ($xmlMediaType !== null) {
            $candidates[] = $xmlMediaType;
        }

        $bestMediaType = null;
        $bestQuality = -1.0;
        $bestSpecificity = -1;

        foreach ($candidates as $candidate) {
            [$matched, $quality, $specificity] = $this->qualityFor($candidate, $ranges);

            if (!$matched || $quality <= 0.0) {
                continue;
            }

            if ($quality > $bestQuality || ($quality === $bestQuality && $specificity > $bestSpecificity)) {
                $bestMediaType = $candidate;
                $bestQuality = $quality;
                $bestSpecificity = $specificity;
            }
        }

        if (\count(self::$negotiateCache) >= self::NEGOTIATE_CACHE_LIMIT) {
            self::$negotiateCache = [];
        }

        if ($bestMediaType === null) {
            self::$negotiateCache[$cacheKey] = null;
            throw new NotAcceptableException('No acceptable representation is available');
        }

        self::$negotiateCache[$cacheKey] = $bestMediaType;

        return $bestMediaType;
    }

    /**
     * @return list<array{range: string, type: string, subtype: string, quality: float}>
     */
    private function parseAccept(string $header): array
    {
        $ranges = [];

        foreach (\explode(',', $header) as $part) {
            $part = \trim($part);

            if ($part === '') {
                continue;
            }

            $segments = \explode(';', $part);
            $range = \strtolower(\trim($segments[0]));

            if ($range === '') {
                continue;
            }

            $slash = \strpos($range, '/');

            if ($slash === false) {
                continue;
            }

            $type = \substr($range, 0, $slash);
            $subtype = \substr($range, $slash + 1);

            if ($type === '' || $subtype === '') {
                continue;
            }

            $quality = 1.0;
            $segmentCount = \count($segments);

            for ($index = 1; $index < $segmentCount; $index++) {
                $parameter = $segments[$index];
                $pair = \explode('=', $parameter, 2);

                if (\count($pair) !== 2) {
                    continue;
                }

                if (\strtolower(\trim($pair[0])) !== 'q') {
                    continue;
                }

                $raw = \trim($pair[1], " \t\"");

                if (\is_numeric($raw)) {
                    $value = (float) $raw;

                    if (\is_finite($value) && $value >= 0.0 && $value <= 1.0) {
                        $quality = $value;
                    }
                }
            }

            $ranges[] = [
                'range' => $range,
                'type' => $type,
                'subtype' => $subtype,
                'quality' => $quality,
            ];
        }

        return $ranges;
    }

    /**
     * @param list<array{range: string, type: string, subtype: string, quality: float}> $ranges
     * @return array{bool, float, int}
     */
    private function qualityFor(string $candidate, array $ranges): array
    {
        $matched = false;
        $quality = 0.0;
        $specificity = -1;

        foreach ($ranges as $range) {
            $candidateSpecificity = $this->matchSpecificity($candidate, $range);

            if ($candidateSpecificity === 0) {
                continue;
            }

            if ($candidateSpecificity > $specificity) {
                $matched = true;
                $quality = $range['quality'];
                $specificity = $candidateSpecificity;
            }
        }

        return [$matched, $quality, $specificity];
    }

    /**
     * @param array{range: string, type: string, subtype: string, quality: float} $range
     */
    private function matchSpecificity(string $candidate, array $range): int
    {
        $slash = \strpos($candidate, '/');

        if ($slash === false) {
            return 0;
        }

        $candidateType = \substr($candidate, 0, $slash);
        $candidateSubtype = \substr($candidate, $slash + 1);

        if ($range['type'] === '*' && $range['subtype'] === '*') {
            return 1;
        }

        if (
            $candidateType === 'application'
            && $candidateSubtype === 'xml'
            && $range['type'] === 'text'
            && $range['subtype'] === 'xml'
        ) {
            return 3;
        }

        if ($range['type'] !== $candidateType) {
            return 0;
        }

        if ($range['subtype'] === '*') {
            return 2;
        }

        if ($range['subtype'] === $candidateSubtype) {
            return 4;
        }

        if (\str_starts_with($range['subtype'], '*+')) {
            $suffix = \substr($range['subtype'], 1);

            if (\str_ends_with($candidateSubtype, $suffix)) {
                return 3;
            }
        }

        // Vendors asking for application/vnd.api+json accept plain JSON.
        if ($candidateSubtype === 'json' && \str_ends_with($range['subtype'], '+json')) {
            return 3;
        }

        if ($candidateSubtype === 'xml' && \str_ends_with($range['subtype'], '+xml')) {
            return 3;
        }

        return 0;
    }
}
