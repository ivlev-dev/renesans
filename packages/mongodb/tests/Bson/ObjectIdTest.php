<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Tests\Bson;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\MongoDb\Bson\ObjectId;
use Renesans\MongoDb\Exception\MongoException;

final class ObjectIdTest extends TestCase
{
    #[Test]
    public function generateProducesTwelveByteUniqueIds(): void
    {
        $first = ObjectId::generate();
        $second = ObjectId::generate();

        $this->assertSame(24, \strlen($first->toHex()));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{24}$/', $first->toHex());
        $this->assertSame(12, \strlen($first->toBytes()));
        $this->assertFalse($first->equals($second));
        $this->assertNotSame((string) $first, (string) $second);
    }

    #[Test]
    public function generateTimestampMatchesCurrentTime(): void
    {
        $before = \time();
        $id = ObjectId::generate();
        $after = \time();

        $this->assertGreaterThanOrEqual($before, $id->getTimestamp());
        $this->assertLessThanOrEqual($after, $id->getTimestamp());
    }

    #[Test]
    public function fromHexParsesAndFormats(): void
    {
        $hex = '507f1f77bcf86cd799439011';
        $id = ObjectId::fromHex($hex);

        $this->assertSame($hex, $id->toHex());
        $this->assertSame($hex, (string) $id);
        $this->assertSame('507f1f77', \dechex($id->getTimestamp()));
        $this->assertTrue($id->equals(ObjectId::fromHex(\strtoupper($hex))));
        $this->assertFalse($id->equals(ObjectId::fromHex('507f1f77bcf86cd799439012')));
    }

    #[Test]
    public function constructorValidatesLength(): void
    {
        $id = new ObjectId("\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0a\x0b");

        $this->assertSame('000102030405060708090a0b', $id->toHex());
    }

    #[Test]
    public function constructorRejectsInvalidLength(): void
    {
        $this->expectException(MongoException::class);

        new ObjectId('short');
    }

    #[Test]
    public function fromHexRejectsInvalidInput(): void
    {
        foreach (['', '1234', \str_repeat('z', 24), \str_repeat('a', 25), \str_repeat('a', 23)] as $invalid) {
            try {
                ObjectId::fromHex($invalid);
                $this->fail('Expected MongoException for ' . $invalid);
            } catch (MongoException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
