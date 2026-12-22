<?php

declare(strict_types=1);

namespace Renesans\Dns\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Dns\CaaRecord;
use Renesans\Dns\DnsCodec;
use Renesans\Dns\DnsName;
use Renesans\Dns\Exception\DnsException;
use Renesans\Dns\Exception\FormatException;
use Renesans\Dns\Message;
use Renesans\Dns\MxRecord;
use Renesans\Dns\Question;
use Renesans\Dns\RecordClass;
use Renesans\Dns\RecordType;
use Renesans\Dns\ResourceRecord;
use Renesans\Dns\SoaRecord;
use Renesans\Dns\SrvRecord;
use Renesans\Dns\TxtRecord;

require_once __DIR__ . '/DnsTestCase.php';

final class DnsCodecTest extends DnsTestCase
{
    #[Test]
    public function roundTripQueryWithAllFlagCombinations(): void
    {
        foreach ([false, true] as $qr) {
            foreach ([false, true] as $aa) {
                foreach ([false, true] as $tc) {
                    foreach ([false, true] as $rd) {
                        foreach ([false, true] as $ra) {
                            $message = new Message(
                                id: 0xABCD,
                                qr: $qr,
                                opcode: 5,
                                aa: $aa,
                                tc: $tc,
                                rd: $rd,
                                ra: $ra,
                                rcode: 9,
                                questions: [new Question('Example.COM', RecordType::MX, RecordClass::IN)],
                            );

                            $decoded = DnsCodec::decode(DnsCodec::encode($message));

                            $this->assertSame(0xABCD, $decoded->id);
                            $this->assertSame($qr, $decoded->qr);
                            $this->assertSame(5, $decoded->opcode);
                            $this->assertSame($aa, $decoded->aa);
                            $this->assertSame($tc, $decoded->tc);
                            $this->assertSame($rd, $decoded->rd);
                            $this->assertSame($ra, $decoded->ra);
                            $this->assertSame(9, $decoded->rcode);
                            $this->assertTrue($decoded->questions[0]->name->equals('example.com'));
                        }
                    }
                }
            }
        }
    }

    #[Test]
    public function roundTripAddressAndNameRecords(): void
    {
        $message = new Message(
            id: 1,
            qr: true,
            aa: true,
            rd: true,
            ra: true,
            questions: [new Question('example.com', RecordType::A)],
            answers: [
                new ResourceRecord('example.com', RecordType::A, 300, '192.0.2.10'),
                new ResourceRecord('example.com', RecordType::AAAA, 300, '2001:db8::10'),
                new ResourceRecord('www.example.com', RecordType::CNAME, 60, 'example.com'),
                new ResourceRecord('example.com', RecordType::NS, 3600, 'ns1.example.com.'),
                new ResourceRecord('10.2.0.192.in-addr.arpa', RecordType::PTR, 120, 'host.example.com'),
            ],
        );

        $decoded = DnsCodec::decode(DnsCodec::encode($message));
        $this->assertCount(5, $decoded->answers);
        $this->assertSame('192.0.2.10', $decoded->answers[0]->data);
        $this->assertSame('2001:db8::10', $decoded->answers[1]->data);
        $this->assertInstanceOf(DnsName::class, $decoded->answers[2]->data);
        $this->assertTrue($decoded->answers[2]->data->equals('example.com'));
        $this->assertTrue($decoded->answers[3]->data->equals('ns1.example.com'));
        $this->assertTrue($decoded->answers[4]->data->equals('host.example.com'));
        $this->assertSame(RecordType::CNAME->value, $decoded->answers[2]->type);
        $this->assertSame(120, $decoded->answers[4]->ttl);
    }

    #[Test]
    public function roundTripStructuredRecords(): void
    {
        $soa = new SoaRecord(
            'ns1.example.com',
            'hostmaster.example.com',
            2026010101,
            7200,
            900,
            1209600,
            300,
        );
        $message = new Message(
            id: 2,
            questions: [new Question('example.com', 255, RecordClass::ANY)],
            answers: [
                new ResourceRecord('example.com', RecordType::MX, 600, new MxRecord(10, 'mail.example.com')),
                new ResourceRecord('_sip._tcp.example.com', RecordType::SRV, 600, new SrvRecord(10, 20, 5060, 'sip.example.com')),
                new ResourceRecord('example.com', RecordType::SOA, 3600, $soa),
                new ResourceRecord('example.com', RecordType::TXT, 60, new TxtRecord(['v=spf1 -all', 'second'])),
                new ResourceRecord('example.com', RecordType::CAA, 60, new CaaRecord(0, 'issue', 'letsencrypt.org')),
            ],
        );

        $decoded = DnsCodec::decode(DnsCodec::encode($message));
        $this->assertSame(255, $decoded->questions[0]->type);
        $this->assertSame(RecordClass::ANY->value, $decoded->questions[0]->class);
        $this->assertCount(5, $decoded->answers);

        $mx = $decoded->answers[0]->data;
        $this->assertInstanceOf(MxRecord::class, $mx);
        $this->assertSame(10, $mx->preference);
        $this->assertTrue($mx->exchange->equals('mail.example.com'));

        $srv = $decoded->answers[1]->data;
        $this->assertInstanceOf(SrvRecord::class, $srv);
        $this->assertSame(10, $srv->priority);
        $this->assertSame(20, $srv->weight);
        $this->assertSame(5060, $srv->port);
        $this->assertTrue($srv->target->equals('sip.example.com'));

        $decodedSoa = $decoded->answers[2]->data;
        $this->assertInstanceOf(SoaRecord::class, $decodedSoa);
        $this->assertTrue($decodedSoa->mname->equals('ns1.example.com'));
        $this->assertTrue($decodedSoa->rname->equals('hostmaster.example.com'));
        $this->assertSame(2026010101, $decodedSoa->serial);
        $this->assertSame(7200, $decodedSoa->refresh);
        $this->assertSame(900, $decodedSoa->retry);
        $this->assertSame(1209600, $decodedSoa->expire);
        $this->assertSame(300, $decodedSoa->minimum);

        $txt = $decoded->answers[3]->data;
        $this->assertInstanceOf(TxtRecord::class, $txt);
        $this->assertSame(['v=spf1 -all', 'second'], $txt->texts);

        $caa = $decoded->answers[4]->data;
        $this->assertInstanceOf(CaaRecord::class, $caa);
        $this->assertSame(0, $caa->flags);
        $this->assertSame('issue', $caa->tag);
        $this->assertSame('letsencrypt.org', $caa->value);
    }

    #[Test]
    public function roundTripUnknownAndOptRecords(): void
    {
        $message = new Message(
            id: 3,
            questions: [new Question('example.com', RecordType::A)],
            answers: [new ResourceRecord('example.com', 65280, 30, "\x01\x02\x03raw")],
            additionals: [new ResourceRecord('', RecordType::OPT, 0, "\x00\x0A\x00\x02ab", 1232)],
        );

        $decoded = DnsCodec::decode(DnsCodec::encode($message));
        $this->assertSame(65280, $decoded->answers[0]->type);
        $this->assertSame("\x01\x02\x03raw", $decoded->answers[0]->data);
        $this->assertCount(1, $decoded->additionals);

        $opt = $decoded->additionals[0];
        $this->assertSame(RecordType::OPT->value, $opt->type);
        $this->assertTrue($opt->name->isRoot());
        $this->assertSame(1232, $opt->class);
        $this->assertSame(0, $opt->ttl);
        $this->assertSame("\x00\x0A\x00\x02ab", $opt->data);
    }

    #[Test]
    public function roundTripEdnsOptWithZeroLengthRdata(): void
    {
        $message = Message::query('example.net', RecordType::A, true, 77);
        $message->additionals[] = new ResourceRecord('', RecordType::OPT, 0, '', 1232);

        $decoded = DnsCodec::decode(DnsCodec::encode($message));
        $this->assertCount(1, $decoded->additionals);
        $this->assertSame(1232, $decoded->additionals[0]->class);
        $this->assertSame('', $decoded->additionals[0]->data);
        $this->assertSame(0, $decoded->additionals[0]->ttl);
    }

    #[Test]
    public function roundTripMultipleSections(): void
    {
        $message = new Message(
            id: 4,
            qr: true,
            questions: [
                new Question('a.example.com', RecordType::A),
                new Question('b.example.com', RecordType::AAAA),
                new Question('c.example.com', RecordType::TXT),
            ],
            answers: [
                new ResourceRecord('a.example.com', RecordType::A, 1, '192.0.2.1'),
                new ResourceRecord('b.example.com', RecordType::AAAA, 2, '2001:db8::2'),
            ],
            authorities: [
                new ResourceRecord('example.com', RecordType::NS, 3, 'ns.example.com'),
            ],
            additionals: [
                new ResourceRecord('ns.example.com', RecordType::A, 4, '192.0.2.53'),
                new ResourceRecord('', RecordType::OPT, 0, '', 4096),
            ],
        );

        $decoded = DnsCodec::decode(DnsCodec::encode($message));
        $this->assertCount(3, $decoded->questions);
        $this->assertCount(2, $decoded->answers);
        $this->assertCount(1, $decoded->authorities);
        $this->assertCount(2, $decoded->additionals);
        $this->assertTrue($decoded->questions[1]->name->equals('b.example.com'));
        $this->assertSame(RecordType::AAAA->value, $decoded->questions[1]->type);
        $this->assertSame(4, $decoded->additionals[0]->ttl);
    }

    #[Test]
    public function encodesCompressionPointersAndDecodesManualCompressedMessage(): void
    {
        $message = new Message(
            id: 0x1234,
            qr: true,
            questions: [new Question('example.com', RecordType::CNAME)],
            answers: [
                new ResourceRecord('www.example.com', RecordType::CNAME, 300, 'mail.example.com'),
                new ResourceRecord('mail.example.com', RecordType::A, 300, '192.0.2.5'),
            ],
        );
        $encoded = DnsCodec::encode($message);
        $this->assertLessThan(12 + 15 + 4 + 15 + 10 + 21 + 10 + 4, \strlen($encoded));

        $manual = "\x12\x34\x81\x80\x00\x01\x00\x01\x00\x00\x00\x00";
        $manual .= "\x07example\x03com\x00";
        $manual .= "\x00\x01\x00\x01";
        $manual .= "\xC0\x0C\x00\x05\x00\x01\x00\x00\x01\x2C\x00\x06\x03www\xC0\x0C";

        $decoded = DnsCodec::decode($manual);
        $this->assertSame(0x1234, $decoded->id);
        $this->assertTrue($decoded->qr);
        $this->assertTrue($decoded->rd);
        $this->assertTrue($decoded->ra);
        $this->assertSame('example.com', $decoded->questions[0]->name->getName());
        $this->assertCount(1, $decoded->answers);
        $this->assertSame('CNAME', RecordType::from($decoded->answers[0]->type)->name);
        $this->assertTrue($decoded->answers[0]->name->equals('example.com'));
        $this->assertTrue($decoded->answers[0]->data->equals('www.example.com'));
        $this->assertSame(300, $decoded->answers[0]->ttl);
    }

    #[Test]
    public function roundTripsCompressedResponseWithSharedCachedNames(): void
    {
        $message = new Message(
            id: 0x1234,
            qr: true,
            questions: [new Question('example.com', RecordType::A)],
            answers: [
                new ResourceRecord('example.com', RecordType::A, 300, '192.0.2.10'),
                new ResourceRecord('example.com', RecordType::CNAME, 60, 'www.example.com'),
                new ResourceRecord('www.example.com', RecordType::A, 60, '192.0.2.11'),
                new ResourceRecord('example.com', RecordType::MX, 60, new MxRecord(10, 'mail.example.com')),
            ],
        );

        $decoded = DnsCodec::decode(DnsCodec::encode($message));
        $this->assertSame('example.com', $decoded->questions[0]->name->getName());
        $this->assertSame('example.com', $decoded->answers[0]->name->getName());
        $this->assertSame('example.com', $decoded->answers[1]->name->getName());
        $this->assertSame('www.example.com', $decoded->answers[2]->name->getName());
        $this->assertSame('www.example.com', $decoded->answers[1]->data->getName());
        $this->assertSame('mail.example.com', $decoded->answers[3]->data->exchange->getName());

        $reencoded = DnsCodec::encode($decoded);
        $again = DnsCodec::decode($reencoded);
        $this->assertSame('www.example.com', $again->answers[1]->data->getName());
        $this->assertSame('mail.example.com', $again->answers[3]->data->exchange->getName());
    }

    #[Test]
    public function reEncodesDecodedNamesWithCompressionKeysCached(): void
    {
        $message = new Message(
            id: 9,
            answers: [
                new ResourceRecord('Example.COM', RecordType::A, 1, '192.0.2.1'),
                new ResourceRecord('www.example.com', RecordType::A, 1, '192.0.2.2'),
            ],
        );
        $decoded = DnsCodec::decode(DnsCodec::encode($message));
        $reencoded = DnsCodec::encode($decoded);
        $again = DnsCodec::decode($reencoded);
        $this->assertTrue($again->answers[0]->name->equals('example.com'));
        $this->assertTrue($again->answers[1]->name->equals('www.example.com'));
    }

    #[Test]
    public function decodesCompressionPointersInsideRdataForMxAndSoa(): void
    {
        $query = new Message(id: 5, questions: [new Question('example.com', RecordType::MX)]);
        $qnameOffset = 12;
        $wire = DnsCodec::encode($query);

        $response = new Message(
            id: 5,
            qr: true,
            questions: $query->questions,
            answers: [
                new ResourceRecord('example.com', RecordType::MX, 60, new MxRecord(5, 'example.com')),
                new ResourceRecord(
                    'example.com',
                    RecordType::SOA,
                    60,
                    new SoaRecord('example.com', 'example.com', 1, 2, 3, 4, 5),
                ),
            ],
        );

        $encoded = DnsCodec::encode($response);
        $this->assertStringContainsString("\xC0", $encoded);
        $decoded = DnsCodec::decode($encoded);
        $this->assertTrue($decoded->answers[0]->data->exchange->equals('example.com'));
        $this->assertTrue($decoded->answers[1]->data->mname->equals('example.com'));
        $this->assertTrue($decoded->answers[1]->data->rname->equals('example.com'));
        $this->assertSame($qnameOffset, 12);
        $this->assertGreaterThan(12, \strlen($wire));
    }

    #[Test]
    public function txtSplitsLongStringsAndPreservesEmptyStrings(): void
    {
        $long = \str_repeat('x', 300);
        $message = new Message(
            id: 6,
            answers: [
                new ResourceRecord('example.com', RecordType::TXT, 60, new TxtRecord(['short', $long, ''])),
            ],
        );
        $decoded = DnsCodec::decode(DnsCodec::encode($message));
        $texts = $decoded->answers[0]->data->texts;
        $this->assertCount(4, $texts);
        $this->assertSame('short', $texts[0]);
        $this->assertSame(\str_repeat('x', 255), $texts[1]);
        $this->assertSame(\str_repeat('x', 45), $texts[2]);
        $this->assertSame('', $texts[3]);
    }

    #[Test]
    public function recordDataNormalizationAcceptsConvenienceInputs(): void
    {
        $this->assertSame('192.0.2.1', (new ResourceRecord('a.test', RecordType::A, 1, '192.0.2.1'))->data);
        $this->assertSame(
            '2001:db8::1',
            (new ResourceRecord('a.test', RecordType::AAAA, 1, '2001:db8::1'))->data,
        );
        $this->assertSame(
            'hello',
            (new ResourceRecord('a.test', RecordType::TXT, 1, 'hello'))->data->texts[0],
        );
        $this->assertSame(
            ['a', 'b'],
            (new ResourceRecord('a.test', RecordType::TXT, 1, ['a', 'b']))->data->texts,
        );
        $this->assertSame(
            10,
            (new ResourceRecord('a.test', RecordType::MX, 1, ['preference' => 10, 'exchange' => 'mx.test']))->data->preference,
        );
        $this->assertSame(
            443,
            (new ResourceRecord('a.test', RecordType::SRV, 1, [1, 2, 443, 't.test']))->data->port,
        );
        $this->assertSame(
            9,
            (new ResourceRecord('a.test', RecordType::SOA, 1, ['ns.test', 'host.test', 9, 1, 2, 3, 4]))->data->serial,
        );
        $this->assertSame(
            'issue',
            (new ResourceRecord('a.test', RecordType::CAA, 1, [0, 'issue', 'ca.test']))->data->tag,
        );
        $this->assertSame(
            'target.test',
            (new ResourceRecord('a.test', RecordType::CNAME, 1, 'target.test'))->data->getName(),
        );
    }

    #[Test]
    public function recordConstructorRejectsInvalidData(): void
    {
        $cases = [
            static fn () => new ResourceRecord('a.test', RecordType::A, 1, '999.1.1.1'),
            static fn () => new ResourceRecord('a.test', RecordType::A, 1, '2001:db8::1'),
            static fn () => new ResourceRecord('a.test', RecordType::AAAA, 1, '192.0.2.1'),
            static fn () => new ResourceRecord('a.test', RecordType::A, 1, 123),
            static fn () => new ResourceRecord('a.test', RecordType::CNAME, 1, 123),
            static fn () => new ResourceRecord('a.test', RecordType::MX, 1, 'mx.test'),
            static fn () => new ResourceRecord('a.test', RecordType::MX, 1, new MxRecord(70000, 'mx.test')),
            static fn () => new ResourceRecord('a.test', RecordType::TXT, 1, new TxtRecord([123])),
            static fn () => new ResourceRecord('a.test', RecordType::CAA, 1, new CaaRecord(0, '', 'v')),
            static fn () => new ResourceRecord('a.test', RecordType::OPT, 1, 5),
            static fn () => new ResourceRecord('a.test', RecordType::A, -1, '192.0.2.1'),
            static fn () => new ResourceRecord('a.test', RecordType::A, 4294967296, '192.0.2.1'),
        ];

        foreach ($cases as $index => $case) {
            try {
                $case();
                $this->fail('Case ' . $index . ' did not throw');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    private function messageWithAnswers(mixed $answers): Message
    {
        return new Message(answers: $answers);
    }

    #[Test]
    public function encodeRejectsInvalidMessageFields(): void
    {
        $invalid = [
            new Message(id: -1),
            new Message(id: 65536),
            new Message(opcode: 16),
            new Message(rcode: 16),
            $this->messageWithAnswers([new \stdClass()]),
        ];

        foreach ($invalid as $index => $message) {
            try {
                DnsCodec::encode($message);
                $this->fail('Case ' . $index . ' did not throw');
            } catch (DnsException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function encodeRejectsRdataLargerThan65535(): void
    {
        $record = new ResourceRecord('a.test', RecordType::TXT, 1, new TxtRecord([\str_repeat('x', 70000)]));
        $message = new Message(answers: [$record]);

        $this->expectException(DnsException::class);
        DnsCodec::encode($message);
    }

    #[Test]
    public function decodeRejectsShortMessage(): void
    {
        $this->expectException(FormatException::class);
        DnsCodec::decode('short');
    }

    #[Test]
    public function decodeRejectsHugeCounts(): void
    {
        $header = \pack('nnnnnn', 1, 0, 65535, 65535, 65535, 65535);

        $this->expectException(FormatException::class);
        DnsCodec::decode($header);
    }

    #[Test]
    public function decodeRejectsTruncatedQuestion(): void
    {
        $data = \pack('nnnnnn', 1, 0, 1, 0, 0, 0) . "\x07example";

        $this->expectException(FormatException::class);
        DnsCodec::decode($data);
    }

    #[Test]
    public function decodeRejectsQuestionWithoutTypeAndClass(): void
    {
        $data = \pack('nnnnnn', 1, 0, 1, 0, 0, 0) . "\x07example\x03com\x00\x00";

        $this->expectException(FormatException::class);
        DnsCodec::decode($data);
    }

    #[Test]
    public function decodeRejectsInvalidLabelPrefix(): void
    {
        $data = \pack('nnnnnn', 1, 0, 1, 0, 0, 0) . "\x41abc\x00\x00\x01\x00\x01";

        $this->expectException(FormatException::class);
        DnsCodec::decode($data);
    }

    #[Test]
    public function decodeRejectsPointerLoopInQname(): void
    {
        $data = \pack('nnnnnn', 1, 0, 1, 0, 0, 0) . "\xC0\x0C";

        $this->expectException(FormatException::class);
        DnsCodec::decode($data);
    }

    #[Test]
    public function decodeRejectsPointerOutOfBounds(): void
    {
        $data = \pack('nnnnnn', 1, 0, 1, 0, 0, 0) . "\xC0\xFF";

        $this->expectException(FormatException::class);
        DnsCodec::decode($data);
    }

    #[Test]
    public function decodeRejectsRdataLengthExceedingMessage(): void
    {
        $data = \pack('nnnnnn', 1, 0, 0, 1, 0, 0);
        $data .= "\x00\x00\x01\x00\x01\x00\x00\x00\x3C\x00\x10\xC0\x00\x02\x01";

        $this->expectException(FormatException::class);
        DnsCodec::decode($data);
    }

    #[Test]
    public function decodeRejectsWrongAddressLength(): void
    {
        foreach ([RecordType::A->value => "\x01\x02\x03", RecordType::AAAA->value => \str_repeat("\x00", 15)] as $type => $rdata) {
            $data = \pack('nnnnnn', 1, 0, 0, 1, 0, 0);
            $data .= "\x00" . \pack('nnNn', $type, 1, 60, \strlen($rdata)) . $rdata;

            try {
                DnsCodec::decode($data);
                $this->fail('Expected FormatException');
            } catch (FormatException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function decodeRejectsMalformedStructuredRdata(): void
    {
        $cases = [
            "\x00" . \pack('nnNn', RecordType::MX->value, 1, 60, 2) . "\x00\x0A",
            "\x00" . \pack('nnNn', RecordType::SRV->value, 1, 60, 6) . \pack('nnn', 1, 2, 3),
            "\x00" . \pack('nnNn', RecordType::SOA->value, 1, 60, 4) . "\x00\x00\x00\x00",
            "\x00" . \pack('nnNn', RecordType::TXT->value, 1, 60, 2) . "\x03ab",
            "\x00" . \pack('nnNn', RecordType::CAA->value, 1, 60, 1) . "\x00",
            "\x00" . \pack('nnNn', RecordType::CAA->value, 1, 60, 2) . "\x00\x00",
            "\x00" . \pack('nnNn', RecordType::CNAME->value, 1, 60, 4) . "\x01a\x00\x00",
            "\x00" . \pack('nnNn', RecordType::MX->value, 1, 60, 4) . "\x00\x05\x00\x00",
        ];

        foreach ($cases as $index => $record) {
            $data = \pack('nnnnnn', 1, 0, 0, 1, 0, 0) . $record;

            try {
                DnsCodec::decode($data);
                $this->fail('Case ' . $index . ' did not throw');
            } catch (FormatException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function decodeIgnoresTrailingBytes(): void
    {
        $message = Message::query('example.com', id: 9);
        $decoded = DnsCodec::decode(DnsCodec::encode($message) . "\x00\x00\x00");

        $this->assertSame(9, $decoded->id);
        $this->assertCount(1, $decoded->questions);
    }

    #[Test]
    public function isResponseReadsQrBit(): void
    {
        $query = DnsCodec::encode(new Message(id: 1, qr: false));
        $response = DnsCodec::encode(new Message(id: 1, qr: true));

        $this->assertFalse(DnsCodec::isResponse($query));
        $this->assertTrue(DnsCodec::isResponse($response));

        $this->expectException(FormatException::class);
        DnsCodec::isResponse("\x00\x01");
    }

    #[Test]
    public function fuzzRandomBytesNeverRaiseWarningsOrOtherErrors(): void
    {
        $warnings = [];
        \set_error_handler(static function (int $severity, string $message, string $file, int $line) use (&$warnings): bool {
            $warnings[] = $message;
            throw new \ErrorException($message, 0, $severity, $file, $line);
        });

        try {
            $valid = DnsCodec::encode(new Message(
                id: 1,
                qr: true,
                questions: [new Question('example.com', RecordType::A)],
                answers: [
                    new ResourceRecord('example.com', RecordType::A, 60, '192.0.2.1'),
                    new ResourceRecord('example.com', RecordType::TXT, 60, new TxtRecord(['hello'])),
                ],
                additionals: [new ResourceRecord('', RecordType::OPT, 0, '', 1232)],
            ));

            for ($i = 0; $i < 400; $i++) {
                $length = \random_int(0, 80);
                $bytes = $length === 0 ? '' : \random_bytes($length);
                $this->tryDecode($bytes);

                $mutated = $valid;

                for ($j = 0; $j < 4; $j++) {
                    $position = \random_int(0, \strlen($mutated) - 1);
                    $mutated[$position] = \chr(\random_int(0, 255));
                }

                $this->tryDecode($mutated);
            }
        } finally {
            \restore_error_handler();
        }

        $this->assertSame([], $warnings);
        $this->addToAssertionCount(1);
    }

    private function tryDecode(string $bytes): void
    {
        try {
            DnsCodec::decode($bytes);
        } catch (FormatException) {
            $this->addToAssertionCount(1);
        }
    }
}
