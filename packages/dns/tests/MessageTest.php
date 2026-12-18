<?php

declare(strict_types=1);

namespace Renesans\Dns\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Dns\DnsName;
use Renesans\Dns\Message;
use Renesans\Dns\Question;
use Renesans\Dns\Rcode;
use Renesans\Dns\RecordClass;
use Renesans\Dns\RecordType;

require_once __DIR__ . '/DnsTestCase.php';

final class MessageTest extends DnsTestCase
{
    #[Test]
    public function queryHelperBuildsRecursiveQueryWithGeneratedId(): void
    {
        $message = Message::query('example.com', RecordType::AAAA);

        $this->assertGreaterThanOrEqual(0, $message->id);
        $this->assertLessThanOrEqual(65535, $message->id);
        $this->assertFalse($message->qr);
        $this->assertFalse($message->isResponse());
        $this->assertSame(0, $message->opcode);
        $this->assertTrue($message->rd);
        $this->assertFalse($message->aa);
        $this->assertFalse($message->tc);
        $this->assertFalse($message->ra);
        $this->assertSame(0, $message->rcode);
        $this->assertSame(0, $message->getRcode());
        $this->assertCount(1, $message->questions);

        $question = $message->questions[0];
        $this->assertInstanceOf(Question::class, $question);
        $this->assertTrue($question->name->equals('example.com'));
        $this->assertSame(RecordType::AAAA->value, $question->type);
        $this->assertSame(RecordClass::IN->value, $question->class);
        $this->assertSame(RecordType::AAAA->value, RecordType::AAAA->value);
    }

    #[Test]
    public function queryHelperHonorsExplicitIdAndRd(): void
    {
        $message = Message::query(new DnsName('example.org'), 15, false, 4242);

        $this->assertSame(4242, $message->id);
        $this->assertFalse($message->rd);
        $this->assertSame(15, $message->questions[0]->type);
    }

    #[Test]
    public function responseToCopiesIdOpcodeRdAndQuestions(): void
    {
        $query = new Message(
            id: 1234,
            qr: false,
            opcode: 2,
            rd: true,
            questions: [new Question('example.com', RecordType::MX, RecordClass::IN)],
        );
        $response = Message::responseTo($query, Rcode::NXDOMAIN, aa: true, tc: false, ra: true);

        $this->assertSame(1234, $response->id);
        $this->assertTrue($response->qr);
        $this->assertTrue($response->isResponse());
        $this->assertSame(2, $response->opcode);
        $this->assertTrue($response->aa);
        $this->assertFalse($response->tc);
        $this->assertTrue($response->rd);
        $this->assertTrue($response->ra);
        $this->assertSame(Rcode::NXDOMAIN->value, $response->rcode);
        $this->assertSame($query->questions, $response->questions);
        $this->assertSame([], $response->answers);
        $this->assertSame([], $response->authorities);
        $this->assertSame([], $response->additionals);
    }

    #[Test]
    public function defaultsAreEmptyQuery(): void
    {
        $message = new Message();

        $this->assertSame(0, $message->id);
        $this->assertFalse($message->qr);
        $this->assertFalse($message->rd);
        $this->assertSame([], $message->questions);
    }
}
