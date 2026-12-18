<?php

declare(strict_types=1);

namespace Renesans\Serializer\Tests;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Serializer\Denormalizer;
use Renesans\Serializer\Exception\MappingException;
use Renesans\Serializer\Normalizer;
use Renesans\Serializer\Tests\Fixtures\CircularDto;
use Renesans\Serializer\Tests\Fixtures\StatusEnum;
use Renesans\Serializer\Tests\Fixtures\UserDto;
use Renesans\Serializer\Tests\Fixtures\XmlNoteDto;
use Renesans\Serializer\Tests\Fixtures\XmlOrderDto;
use Renesans\Serializer\Tests\Fixtures\XmlUserDto;

final class NormalizerTest extends TestCase
{
    #[Test]
    public function normalizesJsonHonoringIgnoreSerializedNameEnumAndDateTime(): void
    {
        $normalizer = new Normalizer();
        $dto = new UserDto();
        $dto->id = 1;
        $dto->name = 'Alice';
        $dto->email = 'alice@example.com';
        $dto->status = StatusEnum::Active;
        $dto->internal = 'hidden';
        $dto->tags = [];
        $dto->address = null;
        $dto->priority = null;
        $dto->active = true;

        $normalized = $normalizer->normalize($dto);
        self::assertIsArray($normalized);
        self::assertSame(1, $normalized['id']);
        self::assertSame('Alice', $normalized['user_name']);
        self::assertSame('alice@example.com', $normalized['email_address']);
        self::assertSame('active', $normalized['status']);
        self::assertArrayNotHasKey('internal', $normalized);
        self::assertArrayNotHasKey('name', $normalized);

        $json = $normalizer->normalizeJson($dto);
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('Alice', $decoded['user_name']);
        self::assertSame('active', $decoded['status']);
        self::assertArrayNotHasKey('internal', $decoded);
    }

    #[Test]
    public function normalizesDateTimeWithAttributeFormat(): void
    {
        $normalizer = new Normalizer();
        $dto = (new Denormalizer())->denormalize([
            'date' => '2024-05-06',
            'mutableDate' => '06/05/2024 14:30',
            'timestamp' => '2024-05-06T14:30:00+00:00',
        ], \Renesans\Serializer\Tests\Fixtures\DateTimeDto::class);

        $normalized = $normalizer->normalize($dto);
        self::assertIsArray($normalized);
        self::assertSame('2024-05-06', $normalized['date']);
        self::assertSame('06/05/2024 14:30', $normalized['mutableDate']);
        self::assertSame('2024-05-06T14:30:00+00:00', $normalized['timestamp']);
        self::assertNull($normalized['optional']);
    }

    #[Test]
    public function normalizesScalarsArraysAndDateTimeDirectly(): void
    {
        $normalizer = new Normalizer();
        $date = new DateTimeImmutable('2024-01-02T03:04:05+00:00');

        self::assertSame('x', $normalizer->normalize('x'));
        self::assertSame(5, $normalizer->normalize(5));
        self::assertNull($normalizer->normalize(null));
        self::assertSame('2024-01-02T03:04:05+00:00', $normalizer->normalize($date));
        self::assertSame(['a' => [1, 2]], $normalizer->normalize(['a' => [1, 2]]));
    }

    #[Test]
    public function jsonRoundtripPreservesValues(): void
    {
        $denormalizer = new Denormalizer();
        $normalizer = new Normalizer();
        $original = $denormalizer->denormalizeJson(json_encode([
            'id' => 7,
            'user_name' => 'Alice',
            'email_address' => 'alice@example.com',
            'active' => false,
            'tags' => [
                ['name' => 'vip', 'weight' => 3],
                ['name' => 'new'],
            ],
            'address' => ['street' => 'Main', 'city' => 'Paris', 'postalCode' => '75001'],
            'status' => 'archived',
            'priority' => 1,
        ], JSON_THROW_ON_ERROR), UserDto::class);

        self::assertInstanceOf(UserDto::class, $original);
        $json = $normalizer->normalizeJson($original);
        $restored = $denormalizer->denormalizeJson($json, UserDto::class);

        self::assertInstanceOf(UserDto::class, $restored);
        self::assertSame($original->id, $restored->id);
        self::assertSame($original->name, $restored->name);
        self::assertSame($original->email, $restored->email);
        self::assertSame($original->active, $restored->active);
        self::assertSame($original->status, $restored->status);
        self::assertSame($original->priority, $restored->priority);
        self::assertSame($original->tags[0]->name, $restored->tags[0]->name);
        self::assertSame($original->tags[0]->weight, $restored->tags[0]->weight);
        self::assertNull($restored->tags[1]->weight);
        self::assertSame($original->address?->street, $restored->address?->street);
        self::assertSame($original->address?->postalCode, $restored->address?->postalCode);
    }

    #[Test]
    public function xmlNormalizationUsesXmlRootAttributesAndLists(): void
    {
        $denormalizer = new Denormalizer();
        $normalizer = new Normalizer();
        $original = $denormalizer->denormalizeXml(
            '<user id="7" lang="de"><name>Alice</name><tags><tag><name>vip</name><weight>3</weight></tag></tags><status>active</status><createdAt>2024-05-06</createdAt></user>',
            XmlUserDto::class,
        );

        self::assertInstanceOf(XmlUserDto::class, $original);
        $xml = $normalizer->normalizeXml($original);
        self::assertStringStartsWith('<?xml version="1.0" encoding="UTF-8"?>', $xml);
        self::assertStringContainsString('<user', $xml);
        self::assertStringContainsString('id="7"', $xml);
        self::assertStringContainsString('lang="de"', $xml);
        self::assertStringContainsString('<tags><tag><name>vip</name><weight>3</weight></tag></tags>', $xml);
        self::assertStringContainsString('<createdAt>2024-05-06</createdAt>', $xml);

        $restored = $denormalizer->denormalizeXml($xml, XmlUserDto::class);
        self::assertInstanceOf(XmlUserDto::class, $restored);
        self::assertSame($original->id, $restored->id);
        self::assertSame($original->language, $restored->language);
        self::assertSame($original->name, $restored->name);
        self::assertSame($original->status, $restored->status);
        self::assertSame($original->createdAt?->format('Y-m-d'), $restored->createdAt?->format('Y-m-d'));
        self::assertSame($original->tags[0]->name, $restored->tags[0]->name);
        self::assertSame($original->tags[0]->weight, $restored->tags[0]->weight);
    }

    #[Test]
    public function xmlRoundtripForOrderListsAndXmlValue(): void
    {
        $denormalizer = new Denormalizer();
        $normalizer = new Normalizer();

        $order = $denormalizer->denormalizeXml(
            '<order id="9"><item>a</item><item>b</item><links><link>https://a</link><link>https://b</link></links><priority>10</priority></order>',
            XmlOrderDto::class,
        );

        self::assertInstanceOf(XmlOrderDto::class, $order);
        $orderXml = $normalizer->normalizeXml($order);
        $restoredOrder = $denormalizer->denormalizeXml($orderXml, XmlOrderDto::class);
        self::assertInstanceOf(XmlOrderDto::class, $restoredOrder);
        self::assertSame($order->id, $restoredOrder->id);
        self::assertSame($order->items, $restoredOrder->items);
        self::assertSame($order->links, $restoredOrder->links);
        self::assertSame($order->priority, $restoredOrder->priority);

        $note = $denormalizer->denormalizeXml('<note language="en">Hello &amp; &lt;world&gt;</note>', XmlNoteDto::class);
        self::assertInstanceOf(XmlNoteDto::class, $note);
        $noteXml = $normalizer->normalizeXml($note);
        self::assertStringContainsString('<note language="en">Hello &amp; &lt;world&gt;</note>', $noteXml);
        $restoredNote = $denormalizer->denormalizeXml($noteXml, XmlNoteDto::class);
        self::assertInstanceOf(XmlNoteDto::class, $restoredNote);
        self::assertSame('en', $restoredNote->language);
        self::assertSame('Hello & <world>', $restoredNote->text);
    }

    #[Test]
    public function detectsCircularReference(): void
    {
        $dto = new CircularDto();
        $dto->next = $dto;
        $normalizer = new Normalizer();

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('Circular reference');

        $normalizer->normalize($dto);
    }

    #[Test]
    public function detectsCircularReferenceInJson(): void
    {
        $dto = new CircularDto();
        $dto->next = $dto;
        $normalizer = new Normalizer();

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('Circular reference');

        $normalizer->normalizeJson($dto);
    }

    #[Test]
    public function skipsUninitializedProperties(): void
    {
        $dto = new \Renesans\Serializer\Tests\Fixtures\OrderDto();
        $dto->number = 'N-1';
        $normalizer = new Normalizer();
        $normalized = $normalizer->normalize($dto);

        self::assertSame(['number' => 'N-1', 'items' => []], $normalized);
    }
}
