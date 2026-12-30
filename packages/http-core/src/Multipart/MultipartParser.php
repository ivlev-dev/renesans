<?php

declare(strict_types=1);

namespace Renesans\Http\Multipart;

use InvalidArgumentException;
use Psr\Http\Message\StreamInterface;
use Renesans\Http\Message\Stream;
use Renesans\Http\Message\UploadedFile;

/**
 * Streaming-independent (in-memory) parser for multipart/form-data payloads.
 * Supports nested field names (field[], field[key]), multiple files, binary
 * content, filename sanitization and configurable resource limits.
 */
final class MultipartParser
{
    private const int MAX_BOUNDARY_LENGTH = 70;

    private const int MAX_NAME_LENGTH = 1024;

    private const int MAX_FILENAME_LENGTH = 1024;

    private const int MAX_NAME_SEGMENTS = 32;

    private const int MAX_PART_HEADER_LINES = 64;

    private const string TOKEN_CHARS = "!#$%&'*+-.^_`|~0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz";

    public function __construct(
        private readonly int $maxParts = 1000,
        private readonly int $maxPartHeaderBytes = 16384,
        private readonly ?int $maxFileBytes = null,
        private readonly ?int $maxFieldBytes = null,
    ) {
        if ($this->maxParts < 1) {
            throw new InvalidArgumentException('Max multipart parts must be at least 1');
        }

        if ($this->maxPartHeaderBytes < 1) {
            throw new InvalidArgumentException('Max multipart part header bytes must be at least 1');
        }

        if ($this->maxFileBytes !== null && $this->maxFileBytes < 0) {
            throw new InvalidArgumentException('Max multipart file bytes must not be negative');
        }

        if ($this->maxFieldBytes !== null && $this->maxFieldBytes < 0) {
            throw new InvalidArgumentException('Max multipart field bytes must not be negative');
        }
    }

    public static function isMultipartFormData(string $contentType): bool
    {
        $mediaType = self::mediaType($contentType);

        return $mediaType === 'multipart/form-data';
    }

    public static function extractBoundary(string $contentType): ?string
    {
        if (!self::isMultipartFormData($contentType)) {
            return null;
        }

        $parameters = self::parseHeaderParameters($contentType);
        $boundary = $parameters['boundary'] ?? null;

        return \is_string($boundary) ? $boundary : null;
    }

    public function parse(string $contentType, string $body): MultipartResult
    {
        return $this->parseFromStream($contentType, new Stream($body));
    }

    public function parseFromStream(string $contentType, StreamInterface $body): MultipartResult
    {
        $boundary = self::extractBoundary($contentType);

        if ($boundary === null || $boundary === '') {
            throw new MalformedMultipartException('Missing multipart boundary');
        }

        $this->validateBoundary($boundary);

        $delimiter = '--' . $boundary;
        $body = $this->ensureSeekable($body);
        $length = $body->getSize();

        if ($length === null || $length === 0) {
            throw new MalformedMultipartException('Multipart body must not be empty');
        }

        $position = $this->findFirstBoundaryStream($body, $delimiter, $length);

        if ($position === null) {
            throw new MalformedMultipartException('Multipart boundary not found');
        }

        $fields = [];
        $files = [];
        $partCount = 0;

        while (true) {
            $cursor = $position + \strlen($delimiter);

            if ($this->readRange($body, $cursor, 2) === '--') {
                return new MultipartResult($fields, $files);
            }

            while ($cursor < $length) {
                $char = $this->readRange($body, $cursor, 1);

                if ($char !== ' ' && $char !== "\t") {
                    break;
                }

                $cursor++;
            }

            if ($this->readRange($body, $cursor, 2) !== "\r\n") {
                throw new MalformedMultipartException('Invalid multipart boundary delimiter');
            }

            $cursor += 2;
            $partCount++;

            if ($partCount > $this->maxParts) {
                throw new MultipartLimitExceededException('Too many multipart parts');
            }

            $availableHeaderBytes = \min($length - $cursor, $this->maxPartHeaderBytes + 4);
            $headerBlock = $this->readRange($body, $cursor, \max(0, $availableHeaderBytes));
            $headerEnd = \strpos($headerBlock, "\r\n\r\n");

            if ($headerEnd === false) {
                if ($length - $cursor > $this->maxPartHeaderBytes) {
                    throw new MultipartLimitExceededException('Multipart part headers exceed limit');
                }

                throw new MalformedMultipartException('Truncated multipart part headers');
            }

            if ($headerEnd > $this->maxPartHeaderBytes) {
                throw new MultipartLimitExceededException('Multipart part headers exceed limit');
            }

            if ($headerEnd === 0) {
                throw new MalformedMultipartException('Multipart part headers are missing');
            }

            $headers = $this->parsePartHeaders(\substr($headerBlock, 0, $headerEnd));
            $contentStart = $cursor + $headerEnd + 4;
            $delimiterPosition = $this->findNextBoundaryStream($body, $delimiter, $contentStart, $length);

            $this->processPartStream(
                $headers,
                $body,
                $contentStart,
                $delimiterPosition - $contentStart,
                $fields,
                $files,
            );
            $position = $delimiterPosition + 2;
        }
    }

    private function ensureSeekable(StreamInterface $body): StreamInterface
    {
        if ($body->isSeekable() && $body->getSize() !== null) {
            $body->rewind();

            return $body;
        }

        $resource = \fopen('php://temp/maxmemory:1048576', 'w+b');

        if ($resource === false) {
            throw new MalformedMultipartException('Unable to buffer multipart body');
        }

        while (!$body->eof()) {
            $chunk = $body->read(65536);

            if ($chunk === '') {
                break;
            }

            \fwrite($resource, $chunk);
        }

        \rewind($resource);

        return new Stream($resource);
    }

    private function readRange(StreamInterface $stream, int $offset, int $length): string
    {
        if ($length <= 0) {
            return '';
        }

        $stream->seek($offset);
        $result = '';

        while (\strlen($result) < $length) {
            $chunk = $stream->read($length - \strlen($result));

            if ($chunk === '') {
                break;
            }

            $result .= $chunk;
        }

        return $result;
    }

    private function findNeedleStream(
        StreamInterface $stream,
        string $needle,
        int $offset,
        int $length,
    ): ?int {
        $needleLength = \strlen($needle);

        if ($needleLength === 0 || $offset >= $length) {
            return null;
        }

        $readPosition = $offset;
        $bufferStart = $offset;
        $buffer = '';

        while ($readPosition < $length) {
            $stream->seek($readPosition);
            $chunk = $stream->read(\min(65536, $length - $readPosition));

            if ($chunk === '') {
                break;
            }

            $readPosition += \strlen($chunk);
            $searchStart = \max(0, \strlen($buffer) - $needleLength + 1);
            $buffer .= $chunk;
            $found = \strpos($buffer, $needle, $searchStart);

            if ($found !== false) {
                return $bufferStart + $found;
            }

            $drop = \strlen($buffer) - ($needleLength - 1);

            if ($drop > 0) {
                $buffer = \substr($buffer, $drop);
                $bufferStart += $drop;
            }
        }

        return null;
    }

    private function validateBoundary(string $boundary): void
    {
        $length = \strlen($boundary);

        if ($length > self::MAX_BOUNDARY_LENGTH) {
            throw new MalformedMultipartException('Multipart boundary is too long');
        }

        if (\str_ends_with($boundary, ' ')) {
            throw new MalformedMultipartException('Multipart boundary must not end with a space');
        }

        for ($index = 0; $index < $length; $index++) {
            $code = \ord($boundary[$index]);

            if ($code < 0x20 || $code === 0x7F) {
                throw new MalformedMultipartException('Multipart boundary contains control characters');
            }
        }
    }

    private function findFirstBoundaryStream(StreamInterface $body, string $delimiter, int $length): ?int
    {
        if (\str_starts_with($this->readRange($body, 0, \strlen($delimiter)), $delimiter)) {
            return 0;
        }

        $found = $this->findNeedleStream($body, "\r\n" . $delimiter, 0, $length);

        return $found === null ? null : $found + 2;
    }

    private function findNextBoundaryStream(
        StreamInterface $body,
        string $delimiter,
        int $offset,
        int $length,
    ): int {
        $needle = "\r\n" . $delimiter;
        $needleLength = \strlen($needle);
        $search = $offset;

        while (true) {
            $found = $this->findNeedleStream($body, $needle, $search, $length);

            if ($found === null) {
                throw new MalformedMultipartException('Missing closing multipart boundary');
            }

            $after = $found + $needleLength;

            if ($after >= $length) {
                throw new MalformedMultipartException('Truncated multipart boundary');
            }

            $next = $this->readRange($body, $after, 2);

            if ($next === '--' || $next === "\r\n") {
                return $found;
            }

            if ($next !== '' && ($next[0] === ' ' || $next[0] === "\t")) {
                $cursor = $after;

                while ($cursor < $length) {
                    $char = $this->readRange($body, $cursor, 1);

                    if ($char !== ' ' && $char !== "\t") {
                        break;
                    }

                    $cursor++;
                }

                if ($this->readRange($body, $cursor, 2) === "\r\n") {
                    return $found;
                }
            }

            $search = $found + 2;
        }
    }

    /**
     * @return array<string, string>
     */
    private function parsePartHeaders(string $block): array
    {
        $lines = \explode("\r\n", $block);

        if (\count($lines) > self::MAX_PART_HEADER_LINES) {
            throw new MultipartLimitExceededException('Too many multipart part headers');
        }

        $headers = [];

        foreach ($lines as $line) {
            $colon = \strpos($line, ':');

            if ($colon === false || $colon === 0) {
                throw new MalformedMultipartException('Malformed multipart part header');
            }

            $name = \substr($line, 0, $colon);

            if (\strspn($name, self::TOKEN_CHARS) !== \strlen($name)) {
                throw new MalformedMultipartException('Invalid multipart part header name');
            }

            $value = \trim(\substr($line, $colon + 1), " \t");

            if (\preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $value) === 1) {
                throw new MalformedMultipartException('Invalid multipart part header value');
            }

            $key = \strtolower($name);

            if (!isset($headers[$key])) {
                $headers[$key] = $value;
            }
        }

        return $headers;
    }

    /**
     * @param array<string, string> $headers
     * @param array<array-key, mixed> $fields
     * @param array<array-key, mixed> $files
     */
    private function processPartStream(
        array $headers,
        StreamInterface $body,
        int $contentStart,
        int $size,
        array &$fields,
        array &$files,
    ): void {
        $disposition = $headers['content-disposition'] ?? null;

        if ($disposition === null || $disposition === '') {
            throw new MalformedMultipartException('Multipart part is missing Content-Disposition');
        }

        $parameters = self::parseHeaderParameters($disposition);
        $unquotedDisposition = self::splitDispositionType($disposition);

        if (\strtolower($unquotedDisposition) !== 'form-data') {
            throw new MalformedMultipartException('Multipart part Content-Disposition must be form-data');
        }

        $name = $parameters['name'] ?? null;

        if (!\is_string($name) || $name === '') {
            throw new MalformedMultipartException('Multipart part is missing a field name');
        }

        if (\strlen($name) > self::MAX_NAME_LENGTH) {
            throw new MalformedMultipartException('Multipart field name is too long');
        }

        if ($this->validateName($name) === null) {
            throw new MalformedMultipartException('Invalid multipart field name');
        }

        $hasFile = \array_key_exists('filename', $parameters) || \array_key_exists('filename*', $parameters);

        if (!$hasFile) {
            if ($this->maxFieldBytes !== null && $size > $this->maxFieldBytes) {
                throw new MultipartLimitExceededException('Multipart field exceeds size limit');
            }

            $content = $this->readRange($body, $contentStart, $size);
            $this->assignNestedValue($fields, $name, $content);

            return;
        }

        $filename = $this->resolveFilename($parameters);

        if ($this->maxFileBytes !== null && $size > $this->maxFileBytes) {
            throw new MultipartLimitExceededException('Uploaded file exceeds size limit');
        }

        $mediaType = isset($headers['content-type']) ? \trim($headers['content-type']) : null;

        if ($mediaType === '') {
            $mediaType = null;
        }

        $error = $filename === '' ? \UPLOAD_ERR_NO_FILE : \UPLOAD_ERR_OK;
        $resource = \fopen('php://temp/maxmemory:1048576', 'w+b');

        if ($resource === false) {
            throw new MalformedMultipartException('Unable to buffer uploaded file');
        }

        $remaining = $size;
        $offset = $contentStart;

        while ($remaining > 0) {
            $chunk = $this->readRange($body, $offset, \min(65536, $remaining));
            $chunkLength = \strlen($chunk);

            if ($chunkLength === 0) {
                break;
            }

            $written = 0;

            while ($written < $chunkLength) {
                $result = \fwrite($resource, $written === 0 ? $chunk : \substr($chunk, $written));

                if ($result === false || $result === 0) {
                    \fclose($resource);
                    throw new MalformedMultipartException('Unable to buffer uploaded file');
                }

                $written += $result;
            }

            $offset += $chunkLength;
            $remaining -= $chunkLength;
        }

        \rewind($resource);
        $file = new UploadedFile(
            new Stream($resource),
            $size,
            $error,
            $filename,
            $mediaType,
        );

        $this->assignNestedValue($files, $name, $file);
    }

    /**
     * @param array<string, string> $parameters
     */
    private function resolveFilename(array $parameters): string
    {
        $filename = $parameters['filename'] ?? '';
        $extended = $parameters['filename*'] ?? null;

        if (\is_string($extended) && $extended !== '') {
            $decoded = self::decodeExtendedParameter($extended);

            if ($decoded !== null) {
                $filename = $decoded;
            }
        }

        if ($filename === '') {
            return '';
        }

        if (\strlen($filename) > self::MAX_FILENAME_LENGTH) {
            throw new MalformedMultipartException('Uploaded filename is too long');
        }

        if (\preg_match('/[\x00-\x1F\x7F]/', $filename) === 1) {
            throw new MalformedMultipartException('Uploaded filename contains control characters');
        }

        // Strip any directory components (POSIX and Windows) without touching the file system.
        $normalized = \str_replace('\\', '/', $filename);
        $normalized = \preg_replace('#/+#', '/', $normalized) ?? $normalized;
        $base = \basename(\rtrim($normalized, '/'));

        if ($base === '' || $base === '.' || $base === '..') {
            throw new MalformedMultipartException('Invalid uploaded filename');
        }

        return $base;
    }

    private static function decodeExtendedParameter(string $value): ?string
    {
        if (\preg_match("/^([^']*)'([^']*)'(.*)$/sD", $value, $matches) !== 1) {
            return null;
        }

        $charset = \strtolower(\trim($matches[1]));

        if ($charset !== 'utf-8' && $charset !== 'iso-8859-1' && $charset !== '') {
            return null;
        }

        $decoded = \rawurldecode($matches[3]);

        if (\preg_match('/[\x00-\x1F\x7F]/', $decoded) === 1) {
            throw new MalformedMultipartException('Uploaded filename contains control characters');
        }

        return $decoded;
    }

    private static function mediaType(string $contentType): string
    {
        $semicolon = \strpos($contentType, ';');
        $mediaType = $semicolon === false ? $contentType : \substr($contentType, 0, $semicolon);

        return \strtolower(\trim($mediaType));
    }

    private static function splitDispositionType(string $disposition): string
    {
        $segments = self::splitHeaderSegments($disposition);

        return \trim((string) ($segments[0] ?? ''));
    }

    /**
     * Parses `value; key=value; key="quoted value"` headers into parameters.
     *
     * @return array<string, string>
     */
    private static function parseHeaderParameters(string $header): array
    {
        $segments = self::splitHeaderSegments($header);
        \array_shift($segments);
        $parameters = [];

        foreach ($segments as $segment) {
            $segment = \trim($segment);

            if ($segment === '') {
                continue;
            }

            $equals = \strpos($segment, '=');

            if ($equals === false || $equals === 0) {
                throw new MalformedMultipartException('Malformed multipart header parameter');
            }

            $key = \strtolower(\trim(\substr($segment, 0, $equals)));
            $rawValue = \trim(\substr($segment, $equals + 1));

            if ($key === '') {
                throw new MalformedMultipartException('Malformed multipart header parameter name');
            }

            if ($rawValue !== '' && $rawValue[0] === '"') {
                $rawValue = self::unquote($rawValue);
            }

            if (\preg_match('/[\x00-\x1F\x7F]/', $rawValue) === 1) {
                throw new MalformedMultipartException('Multipart header parameter contains control characters');
            }

            $parameters[$key] = $rawValue;
        }

        return $parameters;
    }

    /**
     * @return list<string>
     */
    private static function splitHeaderSegments(string $value): array
    {
        $segments = [];
        $current = '';
        $inQuotes = false;
        $escaped = false;
        $length = \strlen($value);

        for ($index = 0; $index < $length; $index++) {
            $char = $value[$index];

            if ($escaped) {
                $current .= $char;
                $escaped = false;
                continue;
            }

            if ($inQuotes && $char === '\\') {
                $current .= $char;
                $escaped = true;
                continue;
            }

            if ($char === '"') {
                $inQuotes = !$inQuotes;
                $current .= $char;
                continue;
            }

            if ($char === ';' && !$inQuotes) {
                $segments[] = $current;
                $current = '';
                continue;
            }

            $current .= $char;
        }

        if ($inQuotes) {
            throw new MalformedMultipartException('Unclosed quote in multipart header');
        }

        $segments[] = $current;

        return $segments;
    }

    private static function unquote(string $value): string
    {
        $length = \strlen($value);

        if ($length < 2 || $value[0] !== '"' || $value[$length - 1] !== '"') {
            throw new MalformedMultipartException('Malformed quoted multipart header value');
        }

        $inner = \substr($value, 1, $length - 2);
        $result = '';
        $escaped = false;
        $innerLength = \strlen($inner);

        for ($index = 0; $index < $innerLength; $index++) {
            $char = $inner[$index];

            if ($escaped) {
                $result .= $char;
                $escaped = false;
                continue;
            }

            if ($char === '\\') {
                $escaped = true;
                continue;
            }

            if ($char === '"') {
                throw new MalformedMultipartException('Unexpected quote in multipart header value');
            }

            $result .= $char;
        }

        if ($escaped) {
            $result .= '\\';
        }

        return $result;
    }

    /**
     * @return list<string>|null
     */
    private function validateName(string $name): ?array
    {
        if (\preg_match('/^([^\[\]]+)((?:\[[^\[\]]*\])*)$/D', $name, $matches) !== 1) {
            return null;
        }

        $segments = [$matches[1]];

        if ($matches[2] !== '') {
            \preg_match_all('/\[([^\[\]]*)\]/', $matches[2], $bracketMatches);

            foreach ($bracketMatches[1] as $segment) {
                $segments[] = $segment;
            }
        }

        if (\count($segments) > self::MAX_NAME_SEGMENTS) {
            throw new MalformedMultipartException('Multipart field name is too deeply nested');
        }

        return $segments;
    }

    /**
     * @param array<array-key, mixed> $target
     */
    private function assignNestedValue(array &$target, string $name, mixed $value): void
    {
        $segments = $this->validateName($name);

        if ($segments === null) {
            throw new MalformedMultipartException('Invalid multipart field name');
        }

        $base = $segments[0];
        \array_shift($segments);

        if ($segments === []) {
            $target[$base] = $value;

            return;
        }

        if (!isset($target[$base]) || !\is_array($target[$base])) {
            $target[$base] = [];
        }

        self::assignSegments($target[$base], $segments, $value);
    }

    /**
     * @param array<array-key, mixed> $container
     * @param list<string> $segments
     */
    private static function assignSegments(array &$container, array $segments, mixed $value): void
    {
        $segment = $segments[0];
        \array_shift($segments);

        if ($segments === []) {
            if ($segment === '') {
                $container[] = $value;
            } else {
                $container[$segment] = $value;
            }

            return;
        }

        if ($segment === '') {
            $container[] = [];
            $lastKey = \array_key_last($container);
            self::assignSegments($container[$lastKey], $segments, $value);

            return;
        }

        if (!isset($container[$segment]) || !\is_array($container[$segment])) {
            $container[$segment] = [];
        }

        self::assignSegments($container[$segment], $segments, $value);
    }
}
