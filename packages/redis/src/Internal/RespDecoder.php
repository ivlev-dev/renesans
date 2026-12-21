<?php

declare(strict_types=1);

namespace Renesans\Redis\Internal;

final class RespDecoder
{
    public const int DEFAULT_MAX_RESPONSE_BYTES = 64 * 1024 * 1024;

    private const int MAX_DEPTH = 512;

    private const int COMPACT_THRESHOLD = 65536;

    private string $buffer = '';

    private int $offset = 0;

    private int $currentBytes = 0;

    private ?int $lineTokenStart = null;

    private int $lineSearchFrom = 0;

    /**
     * @var list<array{
     *     kind: 'array'|'set'|'push'|'map'|'attribute',
     *     remaining: int,
     *     items: array<int|string, mixed>,
     *     hasKey: bool,
     *     key: int|string|null,
     *     phase: int
     * }>
     */
    private array $stack = [];

    public function __construct(
        private readonly int $maxResponseBytes = self::DEFAULT_MAX_RESPONSE_BYTES,
    ) {
        if ($this->maxResponseBytes < 1) {
            throw new \InvalidArgumentException('Maximum RESP response size must be positive');
        }
    }

    /**
     * @param-out int $end
     */
    public static function decode(string $data, int $offset = 0, ?int &$end = null): mixed
    {
        $decoder = new self();
        $chunk = $offset === 0 ? $data : substr($data, $offset);
        $decoder->append($chunk);
        $value = $decoder->read();
        $end = $offset + strlen($chunk) - (strlen($decoder->buffer) - $decoder->offset);

        return $value;
    }

    public function append(string $chunk): void
    {
        if ($chunk === '') {
            return;
        }

        if ($this->offset === strlen($this->buffer)) {
            $this->buffer = $chunk;
            $this->offset = 0;
            $this->lineTokenStart = null;
            $this->lineSearchFrom = 0;

            return;
        }

        $this->buffer .= $chunk;
    }

    /**
     * @throws IncompleteFrameException if the buffer does not yet contain a complete frame
     * @throws ProtocolException if the frame is malformed or exceeds the configured size limit
     */
    public function read(): mixed
    {
        while (true) {
            $completed = false;

            try {
                $value = $this->parseToken($completed);
            } catch (IncompleteFrameException $error) {
                if ($this->currentBytes + strlen($this->buffer) - $this->offset > $this->maxResponseBytes) {
                    throw $this->tooLarge();
                }

                throw $error;
            }

            if (!$completed) {
                continue;
            }

            while (true) {
                if ($this->stack === []) {
                    $this->currentBytes = 0;
                    $this->compact();

                    return $value;
                }

                $index = count($this->stack) - 1;
                $kind = $this->stack[$index]['kind'];

                if ($kind === 'array' || $kind === 'set' || $kind === 'push') {
                    $this->stack[$index]['items'][] = $value;
                    $this->stack[$index]['remaining']--;

                    if ($this->stack[$index]['remaining'] > 0) {
                        break;
                    }

                    $items = $this->stack[$index]['items'];
                    array_pop($this->stack);
                    $value = $kind === 'push' ? new RespPush(array_values($items)) : array_values($items);

                    continue;
                }

                if ($kind === 'map' || $this->stack[$index]['phase'] === 0) {
                    if (!$this->stack[$index]['hasKey']) {
                        if (!is_int($value) && !is_string($value)) {
                            throw new ProtocolException('RESP map keys must be integers or strings');
                        }

                        $this->stack[$index]['key'] = $value;
                        $this->stack[$index]['hasKey'] = true;

                        break;
                    }

                    $key = $this->stack[$index]['key'];

                    if ($key === null) {
                        throw new ProtocolException('RESP map key is missing');
                    }

                    $this->stack[$index]['hasKey'] = false;
                    $this->stack[$index]['key'] = null;

                    if ($kind === 'map') {
                        $this->stack[$index]['items'][$key] = $value;
                    }

                    $this->stack[$index]['remaining']--;

                    if ($this->stack[$index]['remaining'] > 0) {
                        break;
                    }

                    if ($kind === 'map') {
                        $items = $this->stack[$index]['items'];
                        array_pop($this->stack);
                        $value = $items;

                        continue;
                    }

                    $this->stack[$index]['phase'] = 1;

                    break;
                }

                array_pop($this->stack);
            }
        }
    }

    public function reset(): void
    {
        $this->buffer = '';
        $this->offset = 0;
        $this->currentBytes = 0;
        $this->lineTokenStart = null;
        $this->lineSearchFrom = 0;
        $this->stack = [];
    }

    private function parseToken(bool &$completed): mixed
    {
        $buffer = $this->buffer;
        $length = strlen($buffer);
        $position = $this->offset;
        $start = $position;

        if ($position >= $length) {
            throw new IncompleteFrameException('Incomplete RESP frame');
        }

        $prefix = $buffer[$position];
        $position++;

        switch ($prefix) {
            case '+':
                $value = $this->readLine($position);
                $this->commitToken($start, $position);
                $completed = true;

                return $value;

            case '-':
                $value = self::parseError($this->readLine($position));
                $this->commitToken($start, $position);
                $completed = true;

                return $value;

            case ':':
                $value = self::parseInteger($this->readLine($position));
                $this->commitToken($start, $position);
                $completed = true;

                return $value;

            case '$':
                return $this->parseBulkString($start, $position, $length, $completed);

            case '*':
            case '~':
                $count = self::parseInteger($this->readLine($position));

                if ($count < 0) {
                    $this->commitToken($start, $position);
                    $completed = true;

                    return null;
                }

                if ($count === 0) {
                    $this->commitToken($start, $position);
                    $completed = true;

                    return [];
                }

                $this->commitToken($start, $position);
                $this->pushFrame($prefix === '*' ? 'array' : 'set', $count, 0);
                $completed = false;

                return null;

            case '_':
                $this->readLine($position);
                $this->commitToken($start, $position);
                $completed = true;

                return null;

            case '#':
                $value = self::parseBoolean($this->readLine($position));
                $this->commitToken($start, $position);
                $completed = true;

                return $value;

            case ',':
                $value = self::parseDouble($this->readLine($position));
                $this->commitToken($start, $position);
                $completed = true;

                return $value;

            case '%':
                $count = self::parseInteger($this->readLine($position));

                if ($count < 0) {
                    $this->commitToken($start, $position);
                    $completed = true;

                    return null;
                }

                if ($count === 0) {
                    $this->commitToken($start, $position);
                    $completed = true;

                    return [];
                }

                $this->commitToken($start, $position);
                $this->pushFrame('map', $count, 0);
                $completed = false;

                return null;

            case '(':
                $value = self::parseBigNumber($this->readLine($position));
                $this->commitToken($start, $position);
                $completed = true;

                return $value;

            case '=':
                return $this->parseVerbatim($start, $position, $length, $completed);

            case '>':
                $count = self::parseInteger($this->readLine($position));

                if ($count <= 0) {
                    $this->commitToken($start, $position);
                    $completed = true;

                    return new RespPush([]);
                }

                $this->commitToken($start, $position);
                $this->pushFrame('push', $count, 0);
                $completed = false;

                return null;

            case '|':
                $count = self::parseInteger($this->readLine($position));
                $this->commitToken($start, $position);
                $phase = $count > 0 ? 0 : 1;
                $this->pushFrame('attribute', max(0, $count), $phase);
                $completed = false;

                return null;

            default:
                throw new ProtocolException(sprintf('Unknown RESP type prefix: %s', $prefix));
        }
    }

    private function parseBulkString(int $start, int &$position, int $length, bool &$completed): ?string
    {
        $size = self::parseInteger($this->readLine($position));

        if ($size < 0) {
            $this->commitToken($start, $position);
            $completed = true;

            return null;
        }

        [$payload, $position] = $this->readBytes($start, $position, $length, $size);

        $this->commitToken($start, $position);
        $completed = true;

        return $payload;
    }

    private function parseVerbatim(int $start, int &$position, int $length, bool &$completed): string
    {
        $size = self::parseInteger($this->readLine($position));

        if ($size < 0) {
            throw new ProtocolException('Invalid RESP verbatim length');
        }

        [$payload, $position] = $this->readBytes($start, $position, $length, $size);

        $this->commitToken($start, $position);
        $completed = true;

        if (strlen($payload) >= 4 && $payload[3] === ':') {
            return substr($payload, 4);
        }

        return $payload;
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function readBytes(int $start, int $position, int $length, int $size): array
    {
        $headerBytes = $position - $start;

        if (
            $this->currentBytes + $headerBytes + 2 > $this->maxResponseBytes
            || $size > $this->maxResponseBytes - $this->currentBytes - $headerBytes - 2
        ) {
            throw $this->tooLarge();
        }

        if ($position + $size + 2 > $length) {
            throw new IncompleteFrameException('Incomplete RESP payload');
        }

        if ($this->buffer[$position + $size] !== "\r" || $this->buffer[$position + $size + 1] !== "\n") {
            throw new ProtocolException('RESP payload must be terminated by CRLF');
        }

        $payload = $size === 0 ? '' : substr($this->buffer, $position, $size);
        $position += $size + 2;

        return [$payload, $position];
    }

    private function readLine(int &$position): string
    {
        if ($this->lineTokenStart !== $position) {
            $this->lineTokenStart = $position;
            $this->lineSearchFrom = $position;
        }

        $end = strpos($this->buffer, "\r\n", $this->lineSearchFrom);

        if ($end === false) {
            $this->lineSearchFrom = max($position, strlen($this->buffer) - 1);

            throw new IncompleteFrameException('Incomplete RESP line');
        }

        $this->lineTokenStart = null;
        $line = substr($this->buffer, $position, $end - $position);
        $position = $end + 2;

        return $line;
    }

    private function commitToken(int $start, int $position): void
    {
        $this->offset = $position;
        $this->currentBytes += $position - $start;

        if ($this->currentBytes > $this->maxResponseBytes) {
            throw $this->tooLarge();
        }
    }

    /**
     * @param 'array'|'set'|'push'|'map'|'attribute' $kind
     */
    private function pushFrame(string $kind, int $remaining, int $phase): void
    {
        if (count($this->stack) >= self::MAX_DEPTH) {
            throw new ProtocolException('RESP nesting depth exceeds maximum allowed depth');
        }

        $this->stack[] = [
            'kind' => $kind,
            'remaining' => $remaining,
            'items' => [],
            'hasKey' => false,
            'key' => null,
            'phase' => $phase,
        ];
    }

    private function compact(): void
    {
        $length = strlen($this->buffer);

        if ($this->offset >= $length) {
            $this->buffer = '';
            $this->offset = 0;
        } elseif ($this->offset >= self::COMPACT_THRESHOLD) {
            $this->buffer = substr($this->buffer, $this->offset);
            $this->offset = 0;
        }

        $this->lineTokenStart = null;
        $this->lineSearchFrom = 0;
    }

    private function tooLarge(): ResponseTooLargeException
    {
        return new ResponseTooLargeException(sprintf(
            'RESP response exceeds maximum size of %d bytes',
            $this->maxResponseBytes,
        ));
    }

    private static function parseInteger(string $line): int
    {
        $length = strlen($line);

        if ($length === 0) {
            throw new ProtocolException('Invalid RESP integer: ' . $line);
        }

        $index = 0;
        $negative = false;

        if ($line[0] === '-') {
            $negative = true;
            $index = 1;

            if ($length === 1) {
                throw new ProtocolException('Invalid RESP integer: ' . $line);
            }
        }

        if ($length > 18) {
            for ($position = $index; $position < $length; $position++) {
                $code = ord($line[$position]) - 48;

                if ($code < 0 || $code > 9) {
                    throw new ProtocolException('Invalid RESP integer: ' . $line);
                }
            }

            return (int) $line;
        }

        $value = 0;

        for (; $index < $length; $index++) {
            $code = ord($line[$index]) - 48;

            if ($code < 0 || $code > 9) {
                throw new ProtocolException('Invalid RESP integer: ' . $line);
            }

            $value = $value * 10 + $code;
        }

        return $negative ? -$value : $value;
    }

    private static function parseError(string $line): RespError
    {
        $space = strpos($line, ' ');

        if ($space === false) {
            return new RespError($line, '');
        }

        return new RespError(substr($line, 0, $space), substr($line, $space + 1));
    }

    private static function parseBoolean(string $line): bool
    {
        return match ($line) {
            't' => true,
            'f' => false,
            default => throw new ProtocolException('Invalid RESP boolean: ' . $line),
        };
    }

    private static function parseDouble(string $line): float
    {
        if (is_numeric($line)) {
            return (float) $line;
        }

        return match (strtolower($line)) {
            'inf', '+inf' => INF,
            '-inf' => -INF,
            'nan' => NAN,
            default => throw new ProtocolException('Invalid RESP double: ' . $line),
        };
    }

    private static function parseBigNumber(string $line): string
    {
        if (preg_match('/^-?\d+$/', $line) !== 1) {
            throw new ProtocolException('Invalid RESP big number: ' . $line);
        }

        return $line;
    }
}
