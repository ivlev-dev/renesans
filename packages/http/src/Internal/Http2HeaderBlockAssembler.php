<?php

declare(strict_types=1);

namespace Renesans\Http\Internal;

use Renesans\Http2\ErrorCode;
use Renesans\Http2\Flags;
use Renesans\Http2\Frame;

final class Http2HeaderBlockAssembler
{
    private ?int $pendingStreamId = null;

    private string $pendingBlock = '';

    private bool $pendingEndStream = false;

    public function pendingStreamId(): ?int
    {
        return $this->pendingStreamId;
    }

    /**
     * @return array{streamId: int, block: string, endStream: bool}|null
     */
    public function start(Frame $frame, int $maxHeaderBytes): ?array
    {
        $block = '';
        $endStream = false;

        if (!$this->startFlat($frame->streamId, $frame->flags, $frame->payload, $maxHeaderBytes, $block, $endStream)) {
            return null;
        }

        return [
            'streamId' => $frame->streamId,
            'block' => $block ?? '',
            'endStream' => $endStream,
        ];
    }

    public function startFlat(
        int $streamId,
        int $flags,
        string $payload,
        int $maxHeaderBytes,
        ?string &$block,
        bool &$endStream,
    ): bool {
        $length = \strlen($payload);
        $offset = 0;
        $padding = 0;

        if (($flags & Flags::PADDED) !== 0) {
            if ($length < 1) {
                throw new Http2ConnectionError(ErrorCode::PROTOCOL_ERROR, 'Missing padding length');
            }

            $padding = \ord($payload[0]);
            $offset = 1;
        }

        if (($flags & Flags::PRIORITY) !== 0) {
            if ($length - $offset < 5) {
                throw new Http2ConnectionError(ErrorCode::PROTOCOL_ERROR, 'Truncated priority fields');
            }

            $offset += 5;
        }

        if ($padding > $length - $offset) {
            throw new Http2ConnectionError(ErrorCode::PROTOCOL_ERROR, 'Invalid HEADERS padding');
        }

        if ($offset === 0) {
            $fragment = $payload;
        } elseif ($padding === 0) {
            $fragment = \substr($payload, $offset);
        } else {
            $fragment = \substr($payload, $offset, $length - $offset - $padding);
        }

        if (\strlen($fragment) > $maxHeaderBytes) {
            throw new Http2ConnectionError(ErrorCode::ENHANCE_YOUR_CALM, 'Header block is too large');
        }

        $endStream = ($flags & Flags::END_STREAM) !== 0;

        if (($flags & Flags::END_HEADERS) !== 0) {
            $block = $fragment;

            return true;
        }

        $this->pendingStreamId = $streamId;
        $this->pendingBlock = $fragment;
        $this->pendingEndStream = $endStream;
        $block = null;

        return false;
    }

    /**
     * @return array{streamId: int, block: string, endStream: bool}|null
     */
    public function append(Frame $frame, int $maxHeaderBytes): ?array
    {
        $block = '';
        $endStream = false;
        $streamId = $this->appendFlat($frame->flags, $frame->payload, $maxHeaderBytes, $block, $endStream);

        if ($streamId === null) {
            return null;
        }

        return [
            'streamId' => $streamId,
            'block' => $block ?? '',
            'endStream' => $endStream,
        ];
    }

    public function appendFlat(
        int $flags,
        string $payload,
        int $maxHeaderBytes,
        ?string &$block,
        bool &$endStream,
    ): ?int {
        $length = \strlen($this->pendingBlock) + \strlen($payload);

        if ($length > $maxHeaderBytes) {
            throw new Http2ConnectionError(ErrorCode::ENHANCE_YOUR_CALM, 'Header block is too large');
        }

        $block = $this->pendingBlock . $payload;

        if (($flags & Flags::END_HEADERS) === 0) {
            $this->pendingBlock = $block;
            $block = null;

            return null;
        }

        $streamId = $this->pendingStreamId;
        $endStream = $this->pendingEndStream;
        $this->pendingStreamId = null;
        $this->pendingBlock = '';
        $this->pendingEndStream = false;

        return $streamId;
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     */
    public function fitsHeaderListLimits(array $headers, int $maxCount, int $maxBytes): bool
    {
        if (\count($headers) > $maxCount) {
            return false;
        }

        $size = 0;

        foreach ($headers as $header) {
            $size += \strlen($header[0]) + \strlen($header[1]) + 32;

            if ($size > $maxBytes) {
                return false;
            }
        }

        return true;
    }
}
