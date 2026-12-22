<?php

declare(strict_types=1);

namespace Renesans\Filesystem\S3\Internal;

use DOMDocument;
use DOMElement;
use Renesans\Filesystem\Exception\S3Exception;

/**
 * Parses S3 XML error and listing payloads with a fast path for simple responses.
 *
 * @internal
 */
final class S3XmlParser
{
    /**
     * @return array{code: ?string, message: ?string, requestId: ?string}
     */
    public function parseErrorXml(string $xml): array
    {
        if (trim($xml) === '') {
            return ['code' => null, 'message' => null, 'requestId' => null];
        }

        $simple = self::simpleXmlBody($xml);
        if ($simple !== null) {
            $fast = $this->parseErrorXmlFast($simple);
            if ($fast !== null) {
                return $fast;
            }
        }

        try {
            $document = $this->parseXml($xml);
        } catch (S3Exception) {
            return ['code' => null, 'message' => null, 'requestId' => null];
        }

        $root = $document->documentElement;
        if ($root === null) {
            return ['code' => null, 'message' => null, 'requestId' => null];
        }

        $errorElement = $root;
        if ($root->localName !== 'Error') {
            $errors = self::childElements($root, 'Error');
            if ($errors === []) {
                return ['code' => null, 'message' => null, 'requestId' => null];
            }
            $errorElement = $errors[0];
        }

        return [
            'code' => self::childText($errorElement, 'Code'),
            'message' => self::childText($errorElement, 'Message'),
            'requestId' => self::childText($errorElement, 'RequestId') ?? self::childText($root, 'RequestId'),
        ];
    }

    /**
     * @return array{
     *     entries: list<array{key: string, size: int, lastModified: int}>,
     *     commonPrefixes: list<string>,
     *     nextToken: ?string,
     *     truncated: bool
     * }
     */
    public function parseListPage(string $body): array
    {
        $simple = self::simpleXmlBody($body);
        if ($simple !== null) {
            $fast = $this->parseListXmlFast($simple);
            if ($fast !== null) {
                return $fast;
            }
        }

        $document = $this->parseXml($body);
        $root = $document->documentElement;
        if ($root === null) {
            throw new S3Exception('Empty S3 list response');
        }

        $entries = [];
        foreach (self::childElements($root, 'Contents') as $content) {
            $key = self::childText($content, 'Key');
            if ($key === null || $key === '') {
                continue;
            }

            $sizeText = self::childText($content, 'Size');
            $modifiedText = self::childText($content, 'LastModified');
            $modified = $modifiedText === null ? false : strtotime($modifiedText);

            $entries[] = [
                'key' => $key,
                'size' => max(0, (int) ($sizeText ?? '0')),
                'lastModified' => $modified === false ? 0 : $modified,
            ];
        }

        $commonPrefixes = [];
        foreach (self::childElements($root, 'CommonPrefixes') as $commonPrefix) {
            $prefixText = self::childText($commonPrefix, 'Prefix');
            if ($prefixText !== null && $prefixText !== '') {
                $commonPrefixes[] = $prefixText;
            }
        }

        $nextToken = self::childText($root, 'NextContinuationToken');
        $truncatedText = self::childText($root, 'IsTruncated');

        return [
            'entries' => $entries,
            'commonPrefixes' => $commonPrefixes,
            'nextToken' => $nextToken === '' ? null : $nextToken,
            'truncated' => $truncatedText !== null && strtolower($truncatedText) === 'true',
        ];
    }

    public function parseXml(string $xml): DOMDocument
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);

        try {
            $loaded = $document->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        if (!$loaded) {
            throw new S3Exception('Unable to parse S3 XML response');
        }

        return $document;
    }

    public static function simpleXmlBody(string $xml): ?string
    {
        if (str_starts_with($xml, "\xEF\xBB\xBF")) {
            $xml = substr($xml, 3);
        }
        $xml = ltrim($xml, " \t\r\n");
        if (str_starts_with($xml, '<?xml')) {
            $end = strpos($xml, '?>');
            if ($end === false) {
                return null;
            }
            $xml = ltrim(substr($xml, $end + 2), " \t\r\n");
        }

        if ($xml === '' || str_contains($xml, '<!') || str_contains($xml, '<?')) {
            return null;
        }

        return $xml;
    }

    /**
     * @return list<DOMElement>
     */
    private static function childElements(DOMElement $parent, string $name): array
    {
        $result = [];

        foreach ($parent->childNodes as $node) {
            if ($node instanceof DOMElement && $node->localName === $name) {
                $result[] = $node;
            }
        }

        return $result;
    }

    private static function childText(DOMElement $parent, string $name): ?string
    {
        $children = self::childElements($parent, $name);
        if ($children === []) {
            return null;
        }

        return trim($children[0]->textContent);
    }

    /**
     * @return array{
     *     entries: list<array{key: string, size: int, lastModified: int}>,
     *     commonPrefixes: list<string>,
     *     nextToken: ?string,
     *     truncated: bool
     * }|null
     */
    private function parseListXmlFast(string $body): ?array
    {
        $prefix = '(?:[A-Za-z_][A-Za-z0-9_.-]*:)?';
        if (preg_match('~\A<' . $prefix . 'ListBucketResult\b[^>]*/>\s*\z~s', $body) === 1) {
            return [
                'entries' => [],
                'commonPrefixes' => [],
                'nextToken' => null,
                'truncated' => false,
            ];
        }

        if (preg_match('~\A<' . $prefix . 'ListBucketResult\b[^>]*>(.*)</' . $prefix . 'ListBucketResult>\s*\z~s', $body, $rootMatch) !== 1) {
            return null;
        }
        $rootXml = $rootMatch[1];

        $entries = [];
        if (preg_match_all('~<' . $prefix . 'Contents\b[^>]*>(.*?)</' . $prefix . 'Contents>~s', $rootXml, $contentMatches) > 0) {
            foreach ($contentMatches[1] as $contentXml) {
                $key = self::fastTagText($contentXml, 'Key');
                if ($key === false) {
                    return null;
                }
                if ($key === null || $key === '') {
                    continue;
                }

                $sizeText = self::fastTagText($contentXml, 'Size');
                if ($sizeText === false) {
                    return null;
                }
                $modifiedText = self::fastTagText($contentXml, 'LastModified');
                if ($modifiedText === false) {
                    return null;
                }
                $modified = $modifiedText === null ? false : strtotime($modifiedText);

                $entries[] = [
                    'key' => $key,
                    'size' => max(0, (int) ($sizeText ?? '0')),
                    'lastModified' => $modified === false ? 0 : $modified,
                ];
            }
        }

        $commonPrefixes = [];
        if (preg_match_all('~<' . $prefix . 'CommonPrefixes\b[^>]*>(.*?)</' . $prefix . 'CommonPrefixes>~s', $rootXml, $commonPrefixMatches) > 0) {
            foreach ($commonPrefixMatches[1] as $commonPrefixXml) {
                $prefixText = self::fastTagText($commonPrefixXml, 'Prefix');
                if ($prefixText === false) {
                    return null;
                }
                if ($prefixText !== null && $prefixText !== '') {
                    $commonPrefixes[] = $prefixText;
                }
            }
        }

        $nextToken = self::fastTagText($rootXml, 'NextContinuationToken');
        $truncatedText = self::fastTagText($rootXml, 'IsTruncated');
        if ($nextToken === false || $truncatedText === false) {
            return null;
        }

        return [
            'entries' => $entries,
            'commonPrefixes' => $commonPrefixes,
            'nextToken' => $nextToken === '' ? null : $nextToken,
            'truncated' => $truncatedText !== null && strtolower($truncatedText) === 'true',
        ];
    }

    /**
     * @return array{code: ?string, message: ?string, requestId: ?string}|null
     */
    private function parseErrorXmlFast(string $body): ?array
    {
        $prefix = '(?:[A-Za-z_][A-Za-z0-9_.-]*:)?';
        if (preg_match('~\A<' . $prefix . 'Error\b[^>]*>(.*)</' . $prefix . 'Error>\s*\z~s', $body, $rootMatch) === 1) {
            $errorXml = $rootMatch[1];
            $rootXml = $errorXml;
        } elseif (preg_match('~\A<' . $prefix . 'DeleteResult\b[^>]*>(.*)</' . $prefix . 'DeleteResult>\s*\z~s', $body, $rootMatch) === 1) {
            $rootXml = $rootMatch[1];
            $errorXml = self::extractElementRaw($rootXml, 'Error');
            if ($errorXml === null) {
                return ['code' => null, 'message' => null, 'requestId' => null];
            }
            if ($errorXml === false) {
                return null;
            }
        } else {
            return null;
        }

        $code = self::fastTagText($errorXml, 'Code');
        $message = self::fastTagText($errorXml, 'Message');
        $requestId = self::fastTagText($errorXml, 'RequestId');
        if ($code === false || $message === false || $requestId === false) {
            return null;
        }
        if ($requestId === null) {
            $requestId = self::fastTagText($rootXml, 'RequestId');
            if ($requestId === false) {
                return null;
            }
        }

        return ['code' => $code, 'message' => $message, 'requestId' => $requestId];
    }

    private static function fastTagText(string $xml, string $tag): string|false|null
    {
        $raw = self::extractElementRaw($xml, $tag);
        if ($raw === false || $raw === null) {
            return $raw;
        }
        if (str_contains($raw, '<')) {
            return false;
        }

        return trim(html_entity_decode($raw, ENT_QUOTES | ENT_XML1, 'UTF-8'));
    }

    private static function extractElementRaw(string $xml, string $tag): string|false|null
    {
        $quoted = preg_quote($tag, '~');
        $prefix = '(?:[A-Za-z_][A-Za-z0-9_.-]*:)?';
        $pattern = '~<' . $prefix . $quoted . '\b([^>]*?)(/)?>~s';
        if (preg_match($pattern, $xml, $open, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }
        $attributes = $open[1][0] ?? '';
        if (str_contains($attributes, '"') || str_contains($attributes, "'") || str_contains($attributes, '<')) {
            return false;
        }
        if (($open[2][0] ?? '') === '/') {
            return '';
        }

        $start = $open[0][1] + strlen($open[0][0]);
        $closing = '~</' . $prefix . $quoted . '\s*>~';
        if (preg_match($closing, $xml, $close, PREG_OFFSET_CAPTURE, $start) !== 1) {
            return false;
        }

        return substr($xml, $start, $close[0][1] - $start);
    }
}
