<?php

declare(strict_types=1);

namespace Renesans\Http\Internal;

use Renesans\Http2\Connection\ConnectionError;
use Renesans\Http2\Connection\HeaderBlockAssembler;
use Renesans\Http2\Frame;

final class Http2HeaderBlockAssembler
{
    private readonly HeaderBlockAssembler $assembler;

    public function __construct(?HeaderBlockAssembler $assembler = null)
    {
        $this->assembler = $assembler ?? new HeaderBlockAssembler();
    }

    public function pendingStreamId(): ?int
    {
        return $this->assembler->pendingStreamId();
    }

    /**
     * @return array{streamId: int, block: string, endStream: bool}|null
     */
    public function start(Frame $frame, int $maxHeaderBytes): ?array
    {
        try {
            return $this->assembler->start($frame, $maxHeaderBytes);
        } catch (ConnectionError $error) {
            throw self::mapError($error);
        }
    }

    public function startFlat(
        int $streamId,
        int $flags,
        string $payload,
        int $maxHeaderBytes,
        ?string &$block,
        bool &$endStream,
    ): bool {
        try {
            return $this->assembler->startFlat($streamId, $flags, $payload, $maxHeaderBytes, $block, $endStream);
        } catch (ConnectionError $error) {
            throw self::mapError($error);
        }
    }

    /**
     * @return array{streamId: int, block: string, endStream: bool}|null
     */
    public function append(Frame $frame, int $maxHeaderBytes): ?array
    {
        try {
            return $this->assembler->append($frame, $maxHeaderBytes);
        } catch (ConnectionError $error) {
            throw self::mapError($error);
        }
    }

    public function appendFlat(
        int $flags,
        string $payload,
        int $maxHeaderBytes,
        ?string &$block,
        bool &$endStream,
    ): ?int {
        try {
            return $this->assembler->appendFlat($flags, $payload, $maxHeaderBytes, $block, $endStream);
        } catch (ConnectionError $error) {
            throw self::mapError($error);
        }
    }

    public function reset(): void
    {
        $this->assembler->reset();
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     */
    public function fitsHeaderListLimits(array $headers, int $maxCount, int $maxBytes): bool
    {
        return $this->assembler->fitsHeaderListLimits($headers, $maxCount, $maxBytes);
    }

    private static function mapError(ConnectionError $error): Http2ConnectionError
    {
        return new Http2ConnectionError($error->errorCode, $error->getMessage());
    }
}
