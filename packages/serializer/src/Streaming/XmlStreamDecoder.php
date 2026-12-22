<?php

declare(strict_types=1);

namespace Renesans\Serializer\Streaming;

use Generator;
use InvalidArgumentException;
use Renesans\Serializer\Denormalizer;
use Renesans\Serializer\Exception\MalformedPayloadException;
use Renesans\Serializer\Exception\MappingException;
use Renesans\Serializer\Streaming\Internal\XmlCaptureState;
use XMLParser;

final class XmlStreamDecoder extends AbstractStreamDecoder
{
    private readonly Denormalizer $denormalizer;

    public function __construct(
        private readonly ?string $recordElement = null,
        private readonly int $maxElementBytes = 1048576,
        ?Denormalizer $denormalizer = null,
        int $chunkSize = 8192,
    ) {
        parent::__construct($chunkSize);

        if ($recordElement === '') {
            throw new InvalidArgumentException('XML record element name must not be empty');
        }

        if ($maxElementBytes < 1) {
            throw new InvalidArgumentException('Maximum XML element size must be greater than zero');
        }

        $this->denormalizer = $denormalizer ?? new Denormalizer();
    }

    /**
     * @return Generator<int, mixed>
     */
    public function decode(mixed $source, ?string $element = null, ?callable $mapper = null): Generator
    {
        $target = $element ?? $this->recordElement;

        if ($target === '') {
            throw new InvalidArgumentException('XML record element name must not be empty');
        }

        $parser = xml_parser_create('UTF-8');
        xml_parser_set_option($parser, XML_OPTION_CASE_FOLDING, 0);

        $state = new XmlCaptureState($target, $this->maxElementBytes);
        xml_set_element_handler($parser, [$state, 'startElement'], [$state, 'endElement']);
        xml_set_character_data_handler($parser, [$state, 'characterData']);
        xml_set_external_entity_ref_handler($parser, static fn (): int => 0);

        $tail = '';
        $hasContent = false;
        $index = 0;

        $emit = function () use ($state, $mapper, &$index): Generator {
            foreach ($state->drain() as $value) {
                $current = $index;
                $index++;
                yield $mapper !== null ? $mapper($value, $current) : $value;
            }
        };

        foreach ($this->chunks($source) as $chunk) {
            if ($chunk === '') {
                continue;
            }

            if (strspn($chunk, " \t\n\r\0\x0B") !== strlen($chunk)) {
                $hasContent = true;
            }

            $window = strtolower($tail . $chunk);

            if (str_contains($window, '<!doctype') || str_contains($window, '<!entity')) {
                throw new MalformedPayloadException(
                    'Malformed XML stream: DOCTYPE and ENTITY declarations are not allowed',
                );
            }

            $tail = substr($window, -16);

            // Malformed XML is reported via libxml; the parser return value is checked.
            if (@xml_parse($parser, $chunk, false) !== 1) {
                throw $this->parseError($parser);
            }

            foreach ($emit() as $value) {
                yield $value;
            }
        }

        if (!$hasContent) {
            throw new MalformedPayloadException('XML stream must not be empty');
        }

        // Malformed XML is reported via libxml; the parser return value is checked.
        if (@xml_parse($parser, '', true) !== 1) {
            throw $this->parseError($parser);
        }

        foreach ($emit() as $value) {
            yield $value;
        }
    }

    /**
     * @param class-string $class
     * @return Generator<int, object>
     */
    public function decodeInto(mixed $source, string $class, ?string $element = null): Generator
    {
        return $this->decode($source, $element, function (mixed $value, int $index) use ($class): object {
            if (is_array($value)) {
                $data = $value;
            } elseif (is_scalar($value)) {
                $data = ['#text' => (string) $value];
            } else {
                $data = ['#text' => ''];
            }

            try {
                return $this->denormalizer->denormalize($data, $class, true);
            } catch (MappingException $exception) {
                throw new MappingException(
                    sprintf('XML element #%d: %s', $index, $exception->getMessage()),
                    0,
                    $exception,
                );
            }
        });
    }

    private function parseError(XMLParser $parser): MalformedPayloadException
    {
        $code = xml_get_error_code($parser);
        $message = 'Malformed XML stream';

        if ($code !== 0) {
            $message .= ': ' . xml_error_string($code);
        }

        $message .= sprintf(
            ' at line %d, column %d',
            xml_get_current_line_number($parser),
            xml_get_current_column_number($parser),
        );

        return new MalformedPayloadException($message);
    }
}
