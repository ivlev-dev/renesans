<?php

declare(strict_types=1);

namespace Renesans\Serializer;

use Renesans\Serializer\Exception\MappingException;
use Stringable;

final class XmlEncoder
{
    /** @var array<string, true> */
    private static array $validNames = [];

    /**
     * @param array<string, mixed> $data
     */
    public function encode(array $data, string $root = 'root'): string
    {
        if ($root === '') {
            throw new MappingException('XML root element name must not be empty');
        }

        $this->validateElementName($root);

        $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n";
        $this->writeElement($root, $data, $xml);
        $xml .= "\n";

        return $xml;
    }

    private function writeElement(string $name, mixed $value, string &$output): void
    {
        if ($value === null) {
            $output .= '<' . $name . '/>';

            return;
        }

        if (!is_array($value)) {
            $output .= '<' . $name . '>' . $this->escapeText($this->scalarToString($value)) . '</' . $name . '>';

            return;
        }

        $attributes = '';
        $content = '';
        $hasContent = false;

        foreach ($value as $key => $item) {
            if (!is_string($key)) {
                throw new MappingException(sprintf('XML element key must be a string, got %s', (string) $key));
            }

            if ($key === '#text') {
                if (is_array($item)) {
                    throw new MappingException('XML #text value must be a scalar');
                }
                $content .= $this->escapeText($this->scalarToString($item));
                $hasContent = true;
                continue;
            }

            if (str_starts_with($key, '@')) {
                if (is_array($item)) {
                    throw new MappingException(sprintf('XML attribute %s must be a scalar', $key));
                }
                $attributeName = substr($key, 1);
                $this->validateElementName($attributeName);
                $attributes .= ' ' . $attributeName . '="' . $this->escapeAttribute($this->scalarToString($item)) . '"';
                continue;
            }

            $this->validateElementName($key);

            if (is_array($item) && array_is_list($item)) {
                if ($item === []) {
                    continue;
                }

                $hasContent = true;

                foreach ($item as $child) {
                    $this->writeElement($key, $child, $content);
                }
                continue;
            }

            $hasContent = true;
            $this->writeElement($key, $item, $content);
        }

        if (!$hasContent) {
            $output .= '<' . $name . $attributes . '/>';

            return;
        }

        $output .= '<' . $name . $attributes . '>' . $content . '</' . $name . '>';
    }

    private function validateElementName(string $name): void
    {
        if (isset(self::$validNames[$name])) {
            return;
        }

        if ($name === '' || preg_match('/^[A-Za-z_][A-Za-z0-9_.:-]*$/', $name) !== 1) {
            throw new MappingException(sprintf('Unable to encode XML: invalid name "%s"', $name));
        }

        if (count(self::$validNames) < 512) {
            self::$validNames[$name] = true;
        }
    }

    private function escapeText(string $value): string
    {
        $this->assertValidXmlString($value);

        if (strpbrk($value, '&<>') === false) {
            return $value;
        }

        return strtr($value, ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;']);
    }

    private function escapeAttribute(string $value): string
    {
        $this->assertValidXmlString($value);

        if (strpbrk($value, '&<>"') === false) {
            return $value;
        }

        return strtr($value, ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;', '"' => '&quot;']);
    }

    private function assertValidXmlString(string $value): void
    {
        if ($value === '') {
            return;
        }

        if (preg_match('/^[\x09\x0A\x0D\x20-\x7E]*$/D', $value) === 1) {
            return;
        }

        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $value) === 1) {
            throw new MappingException('Unable to encode XML: value contains forbidden control characters');
        }

        if (preg_match('//u', $value) !== 1 || preg_match('/\x{FFFE}|\x{FFFF}/u', $value) === 1) {
            throw new MappingException('Unable to encode XML: value is not valid UTF-8 XML text');
        }
    }

    private function scalarToString(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_scalar($value)) {
            return is_bool($value) ? ($value ? '1' : '0') : (string) $value;
        }

        if ($value instanceof Stringable) {
            return (string) $value;
        }

        throw new MappingException(sprintf('XML value of type %s must be a scalar', get_debug_type($value)));
    }
}
