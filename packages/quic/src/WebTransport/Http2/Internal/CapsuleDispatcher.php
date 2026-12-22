<?php

declare(strict_types=1);

namespace Renesans\Quic\WebTransport\Http2\Internal;

use Renesans\Quic\Http3\Capsule;
use Renesans\Quic\QuicException;
use Renesans\Quic\VarInt;
use Renesans\Quic\WebTransport\Http2\Http2WebTransportSession;
use Renesans\Quic\WebTransport\Http2\Http2WebTransportStream;
use Renesans\Quic\WebTransport\Http2\WebTransportHttp2ProtocolException;
use Renesans\Quic\WebTransport\Http2\WebTransportHttp2Settings;
use Renesans\Quic\WebTransport\WebTransportCapsule;

/**
 * Dispatches inbound WebTransport capsules and enforces draft-16 protocol
 * semantics for stream, flow-control and session capsules.
 *
 * @internal
 */
final class CapsuleDispatcher
{
    public function __construct(
        private readonly Http2WebTransportSession $session,
        private readonly SessionFlowControl $flow,
        private readonly StreamRegistry $streams,
        private readonly BlockedEventQueue $blockedEvents,
        private readonly SessionCloseCodec $closeCodec,
    ) {
    }

    public function processCapsule(Capsule $capsule, int $rawBytes): bool
    {
        $value = $capsule->value;
        $offset = 0;

        switch ($capsule->type) {
            case WebTransportCapsule::PADDING:
                // Receivers are not obligated to verify padding contents.
                return true;
            case WebTransportCapsule::DATAGRAM:
                $this->session->deliverDatagram($value);

                return true;
            case WebTransportCapsule::MAX_DATA:
                $max = $this->decodeVarInt($value, $offset);
                $this->assertCapsuleEnd($offset, $value);

                if ($max <= $this->flow->sendMaxData()) {
                    throw $this->flowError('WT_MAX_DATA must strictly increase');
                }

                $this->flow->updateSendMaxData($max);

                return true;
            case WebTransportCapsule::MAX_STREAM_DATA:
                $streamId = $this->decodeVarInt($value, $offset);
                $max = $this->decodeVarInt($value, $offset);
                $this->assertCapsuleEnd($offset, $value);
                $stream = $this->streams->require($streamId);

                if (!$stream->canWrite() || $stream->isLocalSendClosed()) {
                    throw $this->streamStateError('WT_MAX_STREAM_DATA for non-writable stream');
                }

                if ($stream->hasReceivedStopSending()) {
                    throw $this->streamStateError('WT_MAX_STREAM_DATA received after STOP_SENDING');
                }

                if ($max <= $stream->sendMaxStreamData()) {
                    throw $this->flowError('WT_MAX_STREAM_DATA must strictly increase');
                }

                $stream->increaseSendLimit($max);
                $this->flow->clearStreamDataBlocked($streamId);

                return true;
            case WebTransportCapsule::MAX_STREAMS_BIDI:
            case WebTransportCapsule::MAX_STREAMS_UNI:
                $max = $this->decodeVarInt($value, $offset);
                $this->assertCapsuleEnd($offset, $value);

                if ($max > WebTransportHttp2Settings::MAX_STREAM_COUNT) {
                    throw $this->flowError('WT_MAX_STREAMS exceeds 2^60');
                }

                if ($capsule->type === WebTransportCapsule::MAX_STREAMS_BIDI) {
                    if ($max <= $this->flow->sendMaxStreams(true)) {
                        throw $this->flowError('WT_MAX_STREAMS (bidi) must strictly increase');
                    }

                    $this->flow->updateSendMaxStreams(true, $max);
                } else {
                    if ($max <= $this->flow->sendMaxStreams(false)) {
                        throw $this->flowError('WT_MAX_STREAMS (uni) must strictly increase');
                    }

                    $this->flow->updateSendMaxStreams(false, $max);
                }

                return true;
            case WebTransportCapsule::DATA_BLOCKED:
                $limit = $this->decodeVarInt($value, $offset);
                $this->assertCapsuleEnd($offset, $value);
                $this->flow->recordBlockedDataLimit($limit);
                $this->blockedEvents->emit(Http2WebTransportSession::BLOCKED_DATA, $limit);

                return true;
            case WebTransportCapsule::STREAM_DATA_BLOCKED:
                $streamId = $this->decodeVarInt($value, $offset);
                $limit = $this->decodeVarInt($value, $offset);
                $this->assertCapsuleEnd($offset, $value);
                $stream = $this->streams->require($streamId);

                if ($stream->isRemoteSendClosed() || !$stream->canRead()) {
                    throw $this->streamStateError('WT_STREAM_DATA_BLOCKED for inactive stream');
                }

                $stream->recordBlockedSendLimit($limit);
                $this->blockedEvents->emit(Http2WebTransportSession::BLOCKED_STREAM_DATA, $limit);

                return true;
            case WebTransportCapsule::STREAMS_BLOCKED_BIDI:
            case WebTransportCapsule::STREAMS_BLOCKED_UNI:
                $limit = $this->decodeVarInt($value, $offset);
                $this->assertCapsuleEnd($offset, $value);

                if ($limit > WebTransportHttp2Settings::MAX_STREAM_COUNT) {
                    throw $this->flowError('WT_STREAMS_BLOCKED exceeds 2^60');
                }

                if ($capsule->type === WebTransportCapsule::STREAMS_BLOCKED_BIDI) {
                    $this->flow->recordBlockedStreamsLimit(true, $limit);
                    $this->blockedEvents->emit(Http2WebTransportSession::BLOCKED_STREAMS_BIDI, $limit);
                } else {
                    $this->flow->recordBlockedStreamsLimit(false, $limit);
                    $this->blockedEvents->emit(Http2WebTransportSession::BLOCKED_STREAMS_UNI, $limit);
                }

                return true;
            case WebTransportCapsule::RESET_STREAM:
                $streamId = $this->decodeVarInt($value, $offset);
                $errorCode = $this->decodeVarInt($value, $offset);
                $reliableSize = $this->decodeVarInt($value, $offset);
                $this->assertCapsuleEnd($offset, $value);

                if ($errorCode > WebTransportHttp2Settings::MAX_ERROR_CODE) {
                    throw $this->protocolError(WebTransportHttp2Settings::WT_ERROR, 'WT_RESET_STREAM error code exceeds 32 bits');
                }

                $stream = $this->streams->require($streamId);

                if (!$stream->canRead() || $stream->isRemoteSendClosed()) {
                    throw $this->streamStateError('WT_RESET_STREAM for stream in invalid state');
                }

                if ($reliableSize !== $stream->receivedDataBytes()) {
                    throw $this->streamStateError('WT_RESET_STREAM reliable size mismatch');
                }

                $stream->markRemoteReset($errorCode, $reliableSize);

                return true;
            case WebTransportCapsule::STOP_SENDING:
                $streamId = $this->decodeVarInt($value, $offset);
                $errorCode = $this->decodeVarInt($value, $offset);
                $this->assertCapsuleEnd($offset, $value);

                if ($errorCode > WebTransportHttp2Settings::MAX_ERROR_CODE) {
                    throw $this->protocolError(WebTransportHttp2Settings::WT_ERROR, 'WT_STOP_SENDING error code exceeds 32 bits');
                }

                $stream = $this->streams->require($streamId);

                if (!$stream->canWrite() || $stream->hasReceivedStopSending()) {
                    throw $this->streamStateError('WT_STOP_SENDING for stream in invalid state or duplicate');
                }

                $stream->markStopSendingReceived($errorCode);

                return true;
            case WebTransportCapsule::STREAM:
            case WebTransportCapsule::STREAM_FIN:
                $streamId = $this->decodeVarInt($value, $offset);
                $streamData = $offset >= \strlen($value) ? '' : \substr($value, $offset);
                $fin = $capsule->type === WebTransportCapsule::STREAM_FIN;

                return $this->handleIncomingStreamCapsule($streamId, $streamData, $fin, $rawBytes);
            case WebTransportCapsule::CLOSE_SESSION:
                [$errorCode, $reason] = $this->closeCodec->parse($value);
                $this->session->markRemoteClosed($errorCode, $reason, true);

                return true;
            case WebTransportCapsule::DRAIN_SESSION:
                if ($value !== '') {
                    throw $this->protocolError(WebTransportHttp2Settings::WT_ERROR, 'WT_DRAIN_SESSION payload must be empty');
                }

                $this->session->markRemoteDraining(null, '');

                return true;
            default:
                // Unknown capsule types are ignored.
                return true;
        }
    }

    private function handleIncomingStreamCapsule(int $streamId, string $data, bool $fin, int $rawBytes): bool
    {
        if ($streamId < 0 || $streamId > WebTransportHttp2Settings::MAX_VARINT) {
            throw $this->streamStateError('Invalid WebTransport stream ID');
        }

        $length = \strlen($data);
        $isNewStream = false;
        $initiatorBit = $streamId & 0x01;
        $localInitiatorBit = $this->session->isServer ? 1 : 0;
        $remoteInitiated = $initiatorBit !== $localInitiatorBit;
        $unidirectional = ($streamId & 0x02) !== 0;

        if (!$remoteInitiated && $unidirectional) {
            throw $this->streamStateError('Peer sent data on a locally-initiated unidirectional stream');
        }

        if (!$remoteInitiated) {
            $stream = $this->streams->get($streamId);

            if ($stream === null) {
                throw $this->streamStateError('WT_STREAM for unknown or closed stream: ' . $streamId);
            }

            if ($stream->isRemoteSendClosed()) {
                throw $this->streamStateError('WT_STREAM after FIN or reset');
            }
        } else {
            $stream = $this->streams->get($streamId);
            $streamIndex = ($streamId >> 2) + 1;
            $highWater = $this->flow->remoteHighWater($unidirectional);
            $streamLimit = $this->flow->receiveMaxStreams(!$unidirectional);

            if ($stream === null) {
                if ($streamIndex <= $highWater) {
                    throw $this->streamStateError('WT_STREAM for closed stream: ' . $streamId);
                }

                if ($streamIndex > $streamLimit) {
                    throw $this->flowError('Peer opened a WebTransport stream over the limit');
                }

                $implicitNew = $streamIndex - $highWater;

                if ($this->streams->count() + $implicitNew > StreamRegistry::MAX_TRACKED_STREAMS) {
                    throw $this->protocolError(WebTransportHttp2Settings::WT_ERROR, 'WebTransport session stream limit reached');
                }

                if ($this->flow->wouldExceedReceiveData($length)) {
                    throw $this->flowError('WebTransport session data limit exceeded');
                }

                $initialStreamLimit = $unidirectional
                    ? $this->flow->receiveMaxStreamDataUni()
                    : $this->flow->receiveMaxStreamDataRemoteBidi();

                if ($length > $initialStreamLimit) {
                    throw $this->flowError('WebTransport stream data limit exceeded');
                }

                for ($index = $highWater + 1; $index <= $streamIndex; $index++) {
                    $newId = (($index - 1) << 2) | ($initiatorBit) | ($unidirectional ? 0x02 : 0x00);
                    $newStream = $this->createStream($newId, true, $unidirectional);
                    $this->streams->registerIncoming($newStream);
                }

                $stream = $this->streams->get($streamId);

                if ($stream === null) {
                    throw $this->protocolError(WebTransportHttp2Settings::WT_ERROR, 'Failed to create WebTransport stream');
                }

                $isNewStream = true;
                $this->flow->advanceRemoteHighWater($unidirectional, $streamIndex);
            } else {
                if ($stream->isRemoteSendClosed()) {
                    throw $this->streamStateError('WT_STREAM after FIN or reset');
                }
            }
        }

        if ($data === '' && !$fin) {
            // Empty WT_STREAM is only valid when it opens a stream.
            if ($isNewStream) {
                return true;
            }

            throw $this->streamStateError('Empty WT_STREAM does not open or close a stream');
        }

        if ($this->flow->wouldExceedReceiveData($length)) {
            throw $this->flowError('WebTransport session data limit exceeded');
        }

        if ($stream->receivedDataBytes() + $length > $stream->receiveMaxStreamData()) {
            throw $this->flowError('WebTransport stream data limit exceeded');
        }

        $this->flow->recordReceivedData($length);

        return $stream->receive($data, $fin, $rawBytes);
    }

    private function createStream(int $streamId, bool $remoteInitiated, bool $unidirectional): Http2WebTransportStream
    {
        if ($remoteInitiated) {
            if ($unidirectional) {
                $sendLimit = 0;
                $recvLimit = $this->flow->receiveMaxStreamDataUni();
            } else {
                $sendLimit = $this->flow->sendMaxStreamDataRemoteBidi();
                $recvLimit = $this->flow->receiveMaxStreamDataRemoteBidi();
            }
        } else {
            if ($unidirectional) {
                $sendLimit = $this->flow->sendMaxStreamDataUni();
                $recvLimit = 0;
            } else {
                $sendLimit = $this->flow->sendMaxStreamDataLocalBidi();
                $recvLimit = $this->flow->receiveMaxStreamDataLocalBidi();
            }
        }

        return $this->streams->create(
            $this->session,
            $streamId,
            $this->session->sessionId,
            $remoteInitiated,
            $unidirectional,
            $sendLimit,
            $recvLimit,
        );
    }

    private function decodeVarInt(string $value, int &$offset): int
    {
        try {
            $decoded = VarInt::decode($value, $offset);
        } catch (QuicException) {
            throw $this->protocolError(WebTransportHttp2Settings::WT_ERROR, 'Malformed WebTransport capsule varint');
        }

        if ($decoded < 0) {
            throw $this->protocolError(WebTransportHttp2Settings::WT_ERROR, 'Malformed WebTransport capsule varint');
        }

        return $decoded;
    }

    private function assertCapsuleEnd(int $offset, string $value): void
    {
        if ($offset !== \strlen($value)) {
            throw $this->protocolError(WebTransportHttp2Settings::WT_ERROR, 'Trailing bytes in WebTransport capsule');
        }
    }

    private function protocolError(int $http2ErrorCode, string $message): WebTransportHttp2ProtocolException
    {
        return new WebTransportHttp2ProtocolException($http2ErrorCode, $message);
    }

    private function streamStateError(string $message): WebTransportHttp2ProtocolException
    {
        return new WebTransportHttp2ProtocolException(WebTransportHttp2Settings::WT_STREAM_STATE_ERROR, $message);
    }

    private function flowError(string $message): WebTransportHttp2ProtocolException
    {
        return new WebTransportHttp2ProtocolException(WebTransportHttp2Settings::WT_FLOW_CONTROL_ERROR, $message);
    }
}
