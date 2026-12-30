<?php

declare(strict_types=1);

namespace Renesans\Dns;

use Renesans\Dns\Exception\DnsException;
use Renesans\Dns\Exception\FormatException;

final class DnsCodec
{
    public static function encode(Message $message): string
    {
        if ($message->id < 0 || $message->id > 65535) {
            throw new DnsException('Message id must be between 0 and 65535');
        }

        if ($message->opcode < 0 || $message->opcode > 15) {
            throw new DnsException('Message opcode must be between 0 and 15');
        }

        if ($message->rcode < 0 || $message->rcode > 15) {
            throw new DnsException('Message rcode must be between 0 and 15');
        }

        $questionCount = \count($message->questions);
        $answerCount = \count($message->answers);
        $authorityCount = \count($message->authorities);
        $additionalCount = \count($message->additionals);

        if ($questionCount > 65535) {
            throw new DnsException('Message questions count exceeds 65535');
        }

        if ($answerCount > 65535) {
            throw new DnsException('Message answers count exceeds 65535');
        }

        if ($authorityCount > 65535) {
            throw new DnsException('Message authorities count exceeds 65535');
        }

        if ($additionalCount > 65535) {
            throw new DnsException('Message additionals count exceeds 65535');
        }

        $flags = ($message->qr ? 0x8000 : 0)
            | (($message->opcode & 0x0F) << 11)
            | ($message->aa ? 0x0400 : 0)
            | ($message->tc ? 0x0200 : 0)
            | ($message->rd ? 0x0100 : 0)
            | ($message->ra ? 0x0080 : 0)
            | ($message->rcode & 0x0F);

        $output = \pack(
            'nnnnnn',
            $message->id,
            $flags,
            $questionCount,
            $answerCount,
            $authorityCount,
            $additionalCount,
        );
        $compression = [];

        foreach ($message->questions as $question) {
            if (!self::isQuestion($question)) {
                throw new DnsException('All questions must be Question instances');
            }

            self::writeName($output, $compression, $question->name, true, true);
            $output .= \pack('nn', $question->type, $question->class);

            if (\strlen($output) > 65535) {
                throw new DnsException('DNS message exceeds 65535 bytes');
            }
        }

        foreach ([$message->answers, $message->authorities, $message->additionals] as $records) {
            foreach ($records as $record) {
                if (!self::isResourceRecord($record)) {
                    throw new DnsException('All records must be ResourceRecord instances');
                }

                self::encodeRecord($output, $compression, $record);

                if (\strlen($output) > 65535) {
                    throw new DnsException('DNS message exceeds 65535 bytes');
                }
            }
        }

        if (\strlen($output) > 65535) {
            throw new DnsException('DNS message exceeds 65535 bytes');
        }

        return $output;
    }

    public static function decode(string $data): Message
    {
        $length = \strlen($data);

        if ($length < 12) {
            throw new FormatException('DNS message is shorter than 12 bytes');
        }

        $header = \unpack('nid/nflags/nqd/nan/nns/nar', $data);

        if ($header === false) {
            throw new FormatException('Unable to parse DNS header');
        }

        $id = $header['id'];
        $flags = $header['flags'];
        $qdCount = $header['qd'];
        $anCount = $header['an'];
        $nsCount = $header['ns'];
        $arCount = $header['ar'];
        $remaining = $length - 12;

        if ($qdCount * 5 + ($anCount + $nsCount + $arCount) * 11 > $remaining) {
            throw new FormatException('Section counts exceed message length');
        }

        $offset = 12;
        $questions = [];
        $nameCache = [];

        for ($i = 0; $i < $qdCount; $i++) {
            $name = DnsName::fromWireCached($data, $offset, $nameCache);

            if ($offset + 4 > $length) {
                throw new FormatException('Question is truncated');
            }

            $parts = \unpack('ntype/nclass', $data, $offset);

            if ($parts === false) {
                throw new FormatException('Unable to parse question');
            }

            $offset += 4;
            $questions[] = new Question($name, $parts['type'], $parts['class']);
        }

        $answers = self::decodeSection($data, $offset, $anCount, $length, $nameCache);
        $authorities = self::decodeSection($data, $offset, $nsCount, $length, $nameCache);
        $additionals = self::decodeSection($data, $offset, $arCount, $length, $nameCache);

        return new Message(
            id: $id,
            qr: ($flags & 0x8000) !== 0,
            opcode: ($flags >> 11) & 0x0F,
            aa: ($flags & 0x0400) !== 0,
            tc: ($flags & 0x0200) !== 0,
            rd: ($flags & 0x0100) !== 0,
            ra: ($flags & 0x0080) !== 0,
            rcode: $flags & 0x0F,
            questions: $questions,
            answers: $answers,
            authorities: $authorities,
            additionals: $additionals,
        );
    }

    private static function isQuestion(mixed $value): bool
    {
        return $value instanceof Question;
    }

    private static function isResourceRecord(mixed $value): bool
    {
        return $value instanceof ResourceRecord;
    }

    public static function isResponse(string $data): bool
    {
        if (\strlen($data) < 3) {
            throw new FormatException('DNS message is too short');
        }

        return (\ord($data[2]) & 0x80) !== 0;
    }

    /**
     * @param array<string, int> $compression
     */
    private static function writeName(
        string &$output,
        array &$compression,
        DnsName $name,
        bool $compress,
        bool $register,
    ): void {
        $keys = $name->compressionKeys();
        $count = \count($keys);

        if ($count === 0) {
            $output .= "\x00";
            return;
        }

        if ($compress && isset($compression[$keys[0]])) {
            $pointer = $compression[$keys[0]];

            if ($pointer >= 0 && $pointer <= 0x3FFF) {
                $output .= \pack('n', 0xC000 | $pointer);
                return;
            }
        }

        $labels = $name->getLabels();

        for ($i = 0; $i < $count; $i++) {
            $key = $keys[$i];

            if ($compress && isset($compression[$key])) {
                $pointer = $compression[$key];

                if ($pointer >= 0 && $pointer <= 0x3FFF) {
                    $output .= \pack('n', 0xC000 | $pointer);
                    return;
                }
            }

            if ($register) {
                $offset = \strlen($output);

                if ($offset <= 0x3FFF && !isset($compression[$key])) {
                    $compression[$key] = $offset;
                }
            }

            $label = $labels[$i];
            $output .= \chr(\strlen($label) & 0xFF) . $label;
        }

        $output .= "\x00";
    }

    /**
     * @param array<string, int> $compression
     */
    private static function encodeRecord(string &$output, array &$compression, ResourceRecord $record): void
    {
        self::writeName($output, $compression, $record->name, true, true);
        $output .= \pack('nnN', $record->type, $record->class, $record->ttl);
        $lengthPosition = \strlen($output);
        $output .= "\x00\x00";
        $rdataStart = \strlen($output);
        self::encodeRdata($output, $compression, $record);
        $rdataLength = \strlen($output) - $rdataStart;

        if ($rdataLength > 65535) {
            throw new DnsException('Record RDATA exceeds 65535 bytes');
        }

        $output[$lengthPosition] = \chr(($rdataLength >> 8) & 0xFF);
        $output[$lengthPosition + 1] = \chr($rdataLength & 0xFF);
    }

    /**
     * @param array<string, int> $compression
     */
    private static function encodeRdata(string &$output, array &$compression, ResourceRecord $record): void
    {
        $data = $record->data;

        switch ($record->type) {
            case 1:
                $packed = \is_string($data) ? \inet_pton($data) : false;

                if ($packed === false || \strlen($packed) !== 4) {
                    throw new DnsException('Invalid A record data');
                }

                $output .= $packed;
                return;

            case 28:
                $packed = \is_string($data) ? \inet_pton($data) : false;

                if ($packed === false || \strlen($packed) !== 16) {
                    throw new DnsException('Invalid AAAA record data');
                }

                $output .= $packed;
                return;

            case 2:
            case 5:
            case 12:
                if (!$data instanceof DnsName) {
                    throw new DnsException('Name record data must be a DnsName');
                }

                self::writeName($output, $compression, $data, true, true);
                return;

            case 15:
                if (!$data instanceof MxRecord) {
                    throw new DnsException('MX record data must be an MxRecord');
                }

                $output .= \pack('n', $data->preference);
                self::writeName($output, $compression, $data->exchange, true, true);
                return;

            case 33:
                if (!$data instanceof SrvRecord) {
                    throw new DnsException('SRV record data must be an SrvRecord');
                }

                $output .= \pack('nnn', $data->priority, $data->weight, $data->port);
                self::writeName($output, $compression, $data->target, false, false);
                return;

            case 6:
                if (!$data instanceof SoaRecord) {
                    throw new DnsException('SOA record data must be a SoaRecord');
                }

                self::writeName($output, $compression, $data->mname, true, true);
                self::writeName($output, $compression, $data->rname, true, true);
                $output .= \pack(
                    'NNNNN',
                    $data->serial,
                    $data->refresh,
                    $data->retry,
                    $data->expire,
                    $data->minimum,
                );
                return;

            case 16:
                if (!$data instanceof TxtRecord) {
                    throw new DnsException('TXT record data must be a TxtRecord');
                }

                foreach ($data->texts as $text) {
                    $textLength = \strlen($text);

                    if ($textLength === 0) {
                        $output .= "\x00";
                        continue;
                    }

                    if ($textLength <= 255) {
                        $output .= \chr($textLength) . $text;
                        continue;
                    }

                    for ($position = 0; $position < $textLength; $position += 255) {
                        $chunk = \substr($text, $position, 255);
                        $output .= \chr(\strlen($chunk) & 0xFF) . $chunk;
                    }
                }

                return;

            case 257:
                if (!$data instanceof CaaRecord) {
                    throw new DnsException('CAA record data must be a CaaRecord');
                }

                $tagLength = \strlen($data->tag);

                if ($tagLength < 1 || $tagLength > 255) {
                    throw new DnsException('CAA tag length must be between 1 and 255 bytes');
                }

                $output .= \chr($data->flags & 0xFF) . \chr($tagLength & 0xFF) . $data->tag . $data->value;
                return;

            default:
                if (!\is_string($data)) {
                    throw new DnsException('Raw record data must be a string');
                }

                $output .= $data;
                return;
        }
    }

    /**
     * @param array<int, DnsName> $nameCache
     * @return list<ResourceRecord>
     */
    private static function decodeSection(
        string $data,
        int &$offset,
        int $count,
        int $length,
        array &$nameCache,
    ): array {
        $records = [];

        for ($i = 0; $i < $count; $i++) {
            $records[] = self::decodeRecord($data, $offset, $length, $nameCache);
        }

        return $records;
    }

    /**
     * @param array<int, DnsName> $nameCache
     */
    private static function decodeRecord(
        string $data,
        int &$offset,
        int $length,
        array &$nameCache,
    ): ResourceRecord {
        $name = DnsName::fromWireCached($data, $offset, $nameCache);

        if ($offset + 10 > $length) {
            throw new FormatException('Resource record header is truncated');
        }

        $header = \unpack('ntype/nclass/Nttl/nrdlength', $data, $offset);

        if ($header === false) {
            throw new FormatException('Unable to parse resource record header');
        }

        $offset += 10;
        $type = $header['type'];
        $class = $header['class'];
        $ttl = (int) $header['ttl'];
        $rdLength = (int) $header['rdlength'];
        $rdataEnd = $offset + $rdLength;

        if ($rdataEnd > $length) {
            throw new FormatException('Resource record RDATA is truncated');
        }

        $rdata = self::decodeRdata($data, $type, $offset, $rdataEnd, $nameCache);
        $offset = $rdataEnd;

        return ResourceRecord::fromTrusted($name, $type, $ttl, $rdata, $class);
    }

    /**
     * @param array<int, DnsName> $nameCache
     */
    private static function decodeRdata(
        string $data,
        int $type,
        int $start,
        int $end,
        array &$nameCache,
    ): mixed {
        $length = $end - $start;

        switch ($type) {
            case 1:
                if ($length !== 4) {
                    throw new FormatException('A record RDATA must be exactly 4 bytes');
                }

                $address = \inet_ntop(\substr($data, $start, 4));

                if ($address === false) {
                    throw new FormatException('Invalid IPv4 address');
                }

                return $address;

            case 28:
                if ($length !== 16) {
                    throw new FormatException('AAAA record RDATA must be exactly 16 bytes');
                }

                $address = \inet_ntop(\substr($data, $start, 16));

                if ($address === false) {
                    throw new FormatException('Invalid IPv6 address');
                }

                return $address;

            case 2:
            case 5:
            case 12:
                $position = $start;
                $name = DnsName::fromWireCached($data, $position, $nameCache);

                if ($position !== $end) {
                    throw new FormatException('Unexpected trailing bytes in name RDATA');
                }

                return $name;

            case 15:
                if ($length < 3) {
                    throw new FormatException('MX record RDATA is too short');
                }

                $preference = self::unpackU16($data, $start, $end);
                $position = $start + 2;
                $exchange = DnsName::fromWireCached($data, $position, $nameCache);

                if ($position !== $end) {
                    throw new FormatException('Unexpected trailing bytes in MX RDATA');
                }

                return new MxRecord($preference, $exchange);

            case 33:
                if ($length < 7) {
                    throw new FormatException('SRV record RDATA is too short');
                }

                if ($start + 6 > $end) {
                    throw new FormatException('SRV record RDATA is truncated');
                }

                $fields = \unpack('npriority/nweight/nport', $data, $start);

                if ($fields === false) {
                    throw new FormatException('Unable to parse SRV RDATA');
                }

                $position = $start + 6;
                $target = DnsName::fromWireCached($data, $position, $nameCache);

                if ($position !== $end) {
                    throw new FormatException('Unexpected trailing bytes in SRV RDATA');
                }

                return new SrvRecord($fields['priority'], $fields['weight'], $fields['port'], $target);

            case 6:
                $position = $start;
                $mname = DnsName::fromWireCached($data, $position, $nameCache);
                $rname = DnsName::fromWireCached($data, $position, $nameCache);

                if ($position + 20 > $end) {
                    throw new FormatException('SOA record RDATA is truncated');
                }

                $fields = \unpack(
                    'Nserial/Nrefresh/Nretry/Nexpire/Nminimum',
                    $data,
                    $position,
                );

                if ($fields === false) {
                    throw new FormatException('Unable to parse SOA RDATA');
                }

                $position += 20;

                if ($position !== $end) {
                    throw new FormatException('Unexpected trailing bytes in SOA RDATA');
                }

                return new SoaRecord(
                    $mname,
                    $rname,
                    $fields['serial'],
                    $fields['refresh'],
                    $fields['retry'],
                    $fields['expire'],
                    $fields['minimum'],
                );

            case 16:
                $position = $start;
                $texts = [];

                while ($position < $end) {
                    $chunkLength = \ord($data[$position]);
                    $position++;

                    if ($position + $chunkLength > $end) {
                        throw new FormatException('TXT chunk is truncated');
                    }

                    $texts[] = \substr($data, $position, $chunkLength);
                    $position += $chunkLength;
                }

                return new TxtRecord($texts);

            case 257:
                if ($length < 2) {
                    throw new FormatException('CAA record RDATA is too short');
                }

                $flags = \ord($data[$start]);
                $tagLength = \ord($data[$start + 1]);

                if ($tagLength < 1 || 2 + $tagLength > $length) {
                    throw new FormatException('Invalid CAA tag length');
                }

                $tag = \substr($data, $start + 2, $tagLength);
                $value = \substr($data, $start + 2 + $tagLength);

                return new CaaRecord($flags, $tag, $value);

            default:
                return \substr($data, $start, $length);
        }
    }

    private static function unpackU16(string $data, int $offset, int $end): int
    {
        if ($offset + 2 > $end) {
            throw new FormatException('RDATA is truncated');
        }

        return (\ord($data[$offset]) << 8) | \ord($data[$offset + 1]);
    }
}
