<?php

declare(strict_types=1);

namespace Renesans\Serializer;

use Closure;
use Renesans\Serializer\Exception\MalformedPayloadException;
use XMLParser;

final class XmlDecoder
{
    /** @var array<int, array<string, string>> */
    private array $attributeStack = [];

    /** @var array<int, array<string, list<mixed>>> */
    private array $childrenStack = [];

    /** @var array<int, string> */
    private array $textStack = [];

    /** @var array<int, bool> */
    private array $hasChildrenStack = [];

    private int $depth = 0;

    private mixed $root = null;

    private ?Closure $elementHandler = null;

    private ?Closure $characterHandler = null;

    private ?Closure $endHandler = null;

    /**
     * @return array<string, mixed>
     */
    public function decode(string $xml): array
    {
        if ($xml === '' || strspn($xml, " \t\n\r\0\x0B") === strlen($xml)) {
            throw new MalformedPayloadException('XML payload must not be empty');
        }

        if (
            str_contains($xml, '<!')
            && (stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false)
        ) {
            throw new MalformedPayloadException('XML payload must not contain DOCTYPE or ENTITY declarations');
        }

        $parser = xml_parser_create('UTF-8');
        xml_parser_set_option($parser, XML_OPTION_CASE_FOLDING, 0);
        xml_parser_set_option($parser, 4, 1);

        $this->elementHandler ??= Closure::fromCallable([$this, 'startElement']);
        $this->characterHandler ??= $this->characterData(...);
        $this->endHandler ??= $this->endElement(...);

        xml_set_element_handler($parser, $this->elementHandler, $this->endHandler);
        xml_set_character_data_handler($parser, $this->characterHandler);

        $this->attributeStack = [];
        $this->childrenStack = [];
        $this->textStack = [];
        $this->hasChildrenStack = [];
        $this->depth = 0;
        $this->root = null;

        // Malformed XML is reported via libxml; the parser return value is checked.
        if (@xml_parse($parser, $xml, true) !== 1) {
            $errorCode = xml_get_error_code($parser);
            $message = 'Malformed XML payload';

            if ($errorCode !== 0) {
                $message .= ': ' . xml_error_string($errorCode);
            }

            throw new MalformedPayloadException($message);
        }

        $decoded = $this->rootValue();

        if (is_array($decoded)) {
            return $decoded;
        }

        if ($decoded === null || $decoded === '') {
            return [];
        }

        return ['#text' => $decoded];
    }

    private function rootValue(): mixed
    {
        return $this->root;
    }

    /**
     * @param array<string, string> $attributes
     */
    private function startElement(XMLParser $parser, string $name, array $attributes): void
    {
        $depth = $this->depth++;

        if ($attributes === []) {
            $prefixed = [];
        } else {
            $prefixed = [];

            foreach ($attributes as $key => $value) {
                $prefixed['@' . $key] = $value;
            }
        }

        $this->attributeStack[$depth] = $prefixed;
        $this->childrenStack[$depth] = [];
        $this->textStack[$depth] = '';
        $this->hasChildrenStack[$depth] = false;
    }

    private function endElement(XMLParser $parser, string $name): void
    {
        if ($this->depth <= 0) {
            return;
        }

        $depth = $this->depth - 1;
        $this->depth = $depth;
        $text = $this->textStack[$depth] ?? '';
        $text = $text === '' ? '' : trim($text);
        $attributes = $this->attributeStack[$depth] ?? [];

        if (!($this->hasChildrenStack[$depth] ?? false)) {
            if ($attributes !== []) {
                $value = $attributes;

                if ($text !== '') {
                    $value['#text'] = $text;
                }
            } else {
                $value = $text;
            }
        } else {
            $value = $attributes;

            foreach ($this->childrenStack[$depth] ?? [] as $childName => $values) {
                $value[$childName] = count($values) === 1 ? $values[0] : $values;
            }

            if ($text !== '') {
                $value['#text'] = $text;
            }
        }

        if ($depth > 0) {
            $parent = $depth - 1;
            $this->hasChildrenStack[$parent] = true;
            $this->childrenStack[$parent][$name][] = $value;

            return;
        }

        $this->root = $value;
    }

    private function characterData(XMLParser $parser, string $data): void
    {
        if ($this->depth > 0) {
            $this->textStack[$this->depth - 1] .= $data;
        }
    }
}
