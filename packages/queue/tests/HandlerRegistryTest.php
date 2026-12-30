<?php

declare(strict_types=1);

namespace Renesans\Queue\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Queue\DefaultJobSerializer;
use Renesans\Queue\Exception\InvalidJobException;
use Renesans\Queue\Exception\InvalidQueueMessageException;
use Renesans\Queue\Exception\JobHandlerNotFoundException;
use Renesans\Queue\HandlerRegistry;
use Renesans\Queue\JobHandlerInterface;
use Renesans\Queue\QueueMessage;
use Renesans\Queue\Tests\Support\NoopHandler;
use Renesans\Queue\Tests\Support\RequiredArgHandler;

final class HandlerRegistryTest extends QueueTestCase
{
    #[Test]
    public function registersClosuresAndHandlersWithLabelsAndResolvesThem(): void
    {
        $registry = new HandlerRegistry();
        $calls = [];
        $closure = static function (array $payload, QueueMessage $message) use (&$calls): void {
            $calls[] = [$payload, $message->id];
        };
        $handler = new NoopHandler();

        $registry->register('order.created', $closure, 'Order created');
        $registry->register('order.noop', $handler, 'Noop');

        self::assertTrue($registry->has('order.created'));
        self::assertFalse($registry->has('missing'));
        self::assertSame('Order created', $registry->label('order.created'));
        self::assertSame('Noop', $registry->label('order.noop'));
        self::assertSame(['order.created' => 'Order created', 'order.noop' => 'Noop'], $registry->labels());
        self::assertSame(['order.created', 'order.noop'], $registry->names());
        self::assertSame('order.created', $registry->nameFor($closure));
        self::assertSame('order.noop', $registry->nameFor($handler));
        self::assertNull($registry->nameFor(static function (): void {
        }));

        $resolved = $registry->resolve('order.created');

        self::assertSame($closure, $resolved);
        self::assertSame($handler, $registry->resolve('order.noop'));
    }

    #[Test]
    public function throwsWhenHandlerIsMissing(): void
    {
        $registry = new HandlerRegistry();

        $this->expectException(JobHandlerNotFoundException::class);
        $registry->resolve('missing.job');
    }

    #[Test]
    public function optionallyInstantiatesHandlerClassesWithoutRequiredConstructorArgs(): void
    {
        $registry = new HandlerRegistry(true);

        $resolved = $registry->resolve(NoopHandler::class);
        self::assertInstanceOf(NoopHandler::class, $resolved);

        $this->expectException(JobHandlerNotFoundException::class);
        $registry->resolve(RequiredArgHandler::class);
    }

    #[Test]
    public function serializesMessagesAndPayloadsSafelyAsJson(): void
    {
        $serializer = new DefaultJobSerializer();
        $message = new QueueMessage(
            id: 'id-1',
            queue: 'emails',
            jobClass: 'mail.send',
            payload: ['to' => 'user@example.com', 'nested' => ['a' => 1]],
            attempts: 2,
            maxAttempts: 5,
            availableAt: 100,
            createdAt: 90,
            timeout: 12.5,
            uniqueId: 'unique-1',
            reservationToken: 'token-1',
            metadata: ['traceparent' => '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01'],
        );

        $encoded = $serializer->encode($message);
        $decoded = $serializer->decode($encoded);

        self::assertStringContainsString('"jobClass":"mail.send"', $encoded);
        self::assertSame($message->toArray(), $decoded->toArray());

        $payload = $serializer->encodePayload(['a' => [1, 2, 3]]);
        self::assertSame(['a' => [1, 2, 3]], $serializer->decodePayload($payload));
    }

    #[Test]
    public function rejectsInvalidSerializationData(): void
    {
        $serializer = new DefaultJobSerializer();

        try {
            $serializer->decode('{not-json');
            self::fail('Expected InvalidQueueMessageException');
        } catch (InvalidQueueMessageException) {
            self::addToAssertionCount(1);
        }

        try {
            $serializer->decode('"scalar"');
            self::fail('Expected InvalidQueueMessageException');
        } catch (InvalidQueueMessageException) {
            self::addToAssertionCount(1);
        }

        try {
            $serializer->decodePayload('123');
            self::fail('Expected InvalidQueueMessageException');
        } catch (InvalidQueueMessageException) {
            self::addToAssertionCount(1);
        }

        $this->expectException(InvalidJobException::class);
        $serializer->encodePayload(['invalid' => NAN]);
    }

    #[Test]
    public function generatedIdsLookLikeUuidV4AndOptionsValidate(): void
    {
        $id = QueueMessage::generateId();

        self::assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            $id,
        );

        $message = new QueueMessage(id: $id, queue: 'q', jobClass: 'job');
        self::assertNull($message->reservationToken);
        self::assertSame(3, $message->maxAttempts);
        self::assertSame(1, $message->withAttempts(1)->attempts);
        self::assertSame('token', $message->withReservationToken('token')->reservationToken);
        self::assertSame(2000, $message->withAvailableAt(2000)->availableAt);
        self::assertSame('other', $message->withQueue('other')->queue);
    }
}
