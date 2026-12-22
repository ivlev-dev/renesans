<?php

declare(strict_types=1);

namespace Renesans\Coroutine\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Coroutine\CancellationSource;
use Renesans\Coroutine\Channel;
use Renesans\Coroutine\Exception\ChannelClosedException;
use Renesans\Coroutine\Future;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\await;
use function Renesans\Coroutine\delay;

require_once __DIR__ . '/CoroutineTestCase.php';

final class ChannelTest extends CoroutineTestCase
{
    #[Test]
    public function negativeCapacityThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Channel(-1);
    }

    #[Test]
    public function capacityAndLengthReflectBuffer(): void
    {
        $channel = new Channel(3);
        $this->assertSame(3, $channel->capacity());
        $this->assertSame(0, $channel->length());
        $this->assertTrue($channel->trySend('a'));
        $this->assertTrue($channel->trySend('b'));
        $this->assertSame(2, $channel->length());
        $this->assertTrue($channel->trySend('c'));
        $this->assertSame(3, $channel->length());
        $this->assertFalse($channel->trySend('d'));
    }

    #[Test]
    public function bufferedChannelFifoAndTryOperations(): void
    {
        $channel = new Channel(2);
        $this->assertTrue($channel->trySend(1));
        $this->assertTrue($channel->trySend(2));
        $this->assertFalse($channel->trySend(3));
        $this->assertSame(2, $channel->length());

        $value = null;
        $this->assertTrue($channel->tryReceive($value));
        $this->assertSame(1, $value);
        $this->assertTrue($channel->tryReceive($value));
        $this->assertSame(2, $value);
        $this->assertFalse($channel->tryReceive($value));
        $this->assertSame(0, $channel->length());
    }

    #[Test]
    public function blockingOperationsOutsideCoroutineThrowLogicException(): void
    {
        $channel = new Channel(1);
        $this->assertTrue($channel->trySend(1));

        try {
            $channel->send(2);
            $this->fail('Expected LogicException');
        } catch (\LogicException) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame(1, $channel->receive());

        try {
            $channel->receive();
            $this->fail('Expected LogicException');
        } catch (\LogicException) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function rendezvousHandsValueDirectlyToWaiter(): void
    {
        $channel = new Channel();
        $events = [];

        $sender = async(static function () use ($channel, &$events): void {
            $events[] = 'send-start';
            $channel->send('payload');
            $events[] = 'send-done';
        });

        $receiver = async(static function () use ($channel, &$events): string {
            delay(0.005);
            $events[] = 'receive-start';
            $value = $channel->receive();
            $events[] = 'receive-done';

            return $value;
        });

        $this->runLoop();

        $this->assertSame(
            ['send-start', 'receive-start', 'receive-done', 'send-done'],
            $events,
        );
        $this->assertSame('payload', await($receiver));
        $this->assertTrue($sender->isFulfilled());
        $this->assertLoopIdle();
    }

    #[Test]
    public function rendezvousTrySendAndTryReceive(): void
    {
        $channel = new Channel();
        $this->assertFalse($channel->trySend('x'));

        $receiver = async(static function () use ($channel): string {
            return $channel->receive();
        });

        $this->runLoop();
        $this->assertTrue($channel->trySend('x'));
        $this->runLoop();
        $this->assertSame('x', await($receiver));

        $sender = async(static function () use ($channel): void {
            $channel->send('y');
        });

        $this->runLoop();
        $value = null;
        $this->assertTrue($channel->tryReceive($value));
        $this->assertSame('y', $value);
        $this->runLoop();
        $this->assertTrue($sender->isFulfilled());
    }

    #[Test]
    public function multipleWaitingSendersDeliverFifo(): void
    {
        $channel = new Channel();
        $order = [];

        $sender1 = async(static function () use ($channel, &$order): void {
            $channel->send(1);
            $order[] = 's1-sent';
        });
        $sender2 = async(static function () use ($channel, &$order): void {
            $channel->send(2);
            $order[] = 's2-sent';
        });

        $this->runLoop();

        $receiver = async(static function () use ($channel): array {
            $values = [];

            for ($i = 0; $i < 2; $i++) {
                $values[] = $channel->receive();
            }

            return $values;
        });

        $this->runLoop();

        $this->assertSame([1, 2], await($receiver));
        $this->assertTrue($sender1->isFulfilled());
        $this->assertTrue($sender2->isFulfilled());
        $this->assertLoopIdle();
    }

    #[Test]
    public function closeRejectsWaitingReceivers(): void
    {
        $channel = new Channel();
        $receiver = async(static function () use ($channel): void {
            $channel->receive();
        });

        $this->runLoop();
        $channel->close();
        $this->assertTrue($channel->isClosed());
        $this->runLoop();

        $this->assertTrue($receiver->isRejected());

        try {
            await($receiver);
            $this->fail('Expected closed channel');
        } catch (ChannelClosedException) {
            $this->addToAssertionCount(1);
        }

        $this->assertLoopIdle();
    }

    #[Test]
    public function closeRejectsWaitingSenders(): void
    {
        $channel = new Channel();
        $sender = async(static function () use ($channel): void {
            $channel->send('value');
        });

        $this->runLoop();
        $channel->close();
        $this->runLoop();

        $this->assertTrue($sender->isRejected());

        try {
            await($sender);
            $this->fail('Expected closed channel');
        } catch (ChannelClosedException) {
            $this->addToAssertionCount(1);
        }

        $this->assertLoopIdle();
    }

    #[Test]
    public function closeDrainsBufferedValuesThenThrows(): void
    {
        $channel = new Channel(3);
        $this->assertTrue($channel->trySend('a'));
        $this->assertTrue($channel->trySend('b'));
        $this->assertTrue($channel->trySend('c'));
        $channel->close();
        $channel->close();

        $this->assertSame('a', $channel->receive());
        $this->assertSame('b', $channel->receive());
        $this->assertSame('c', $channel->receive());
        $this->assertSame(0, $channel->length());

        try {
            $channel->receive();
            $this->fail('Expected closed channel');
        } catch (ChannelClosedException) {
            $this->addToAssertionCount(1);
        }

        try {
            $channel->send('d');
            $this->fail('Expected closed channel');
        } catch (ChannelClosedException) {
            $this->addToAssertionCount(1);
        }

        try {
            $channel->trySend('e');
            $this->fail('Expected closed channel');
        } catch (ChannelClosedException) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function cancelledReceiverDoesNotConsumeValue(): void
    {
        $channel = new Channel();
        $source = new CancellationSource();
        $received = null;

        $cancelled = async(static function () use ($channel, $source): void {
            $channel->receive($source->getToken());
        });
        async(static function () use ($channel, &$received): void {
            $received = $channel->receive();
        });

        $this->runLoop();
        $source->cancel();
        $this->runLoop();

        async(static function () use ($channel): void {
            $channel->send('next');
        });
        $this->runLoop();

        $this->assertTrue($cancelled->isRejected());
        $this->assertSame('next', $received);
        $this->assertLoopIdle();
    }

    #[Test]
    public function cancelledSenderDoesNotEnterQueue(): void
    {
        $channel = new Channel(1);
        $channel->send('buffered');
        $source = new CancellationSource();
        $received = [];

        $cancelled = async(static function () use ($channel, $source): void {
            $channel->send('cancelled', $source->getToken());
        });
        $remaining = async(static function () use ($channel): void {
            $channel->send('kept');
        });

        $this->runLoop();
        $source->cancel();
        $this->runLoop();

        $reader = async(static function () use ($channel, &$received): void {
            $received[] = $channel->receive();
            $received[] = $channel->receive();
        });
        $this->runLoop();

        $this->assertTrue($cancelled->isRejected());
        $this->assertTrue($remaining->isFulfilled());
        $this->assertSame(['buffered', 'kept'], $received);
        $this->assertTrue($reader->isFulfilled());
    }

    #[Test]
    public function multipleProducersAndConsumers(): void
    {
        $channel = new Channel(4);
        $consumed = [];

        $producers = [];
        for ($p = 0; $p < 3; $p++) {
            $producers[] = async(static function () use ($channel, $p): void {
                for ($i = 0; $i < 40; $i++) {
                    $channel->send($p * 1000 + $i);
                    if ($i % 7 === 0) {
                        delay(0);
                    }
                }
            });
        }

        $consumers = [];
        for ($c = 0; $c < 3; $c++) {
            $consumers[] = async(static function () use ($channel, &$consumed): void {
                while (true) {
                    try {
                        $consumed[] = $channel->receive();
                    } catch (ChannelClosedException) {
                        return;
                    }
                }
            });
        }

        $coordinator = async(static function () use ($channel, $producers, $consumers): void {
            foreach ($producers as $producer) {
                await($producer);
            }

            $channel->close();

            foreach ($consumers as $consumer) {
                await($consumer);
            }
        });

        $this->runLoop(1.0);

        $this->assertSame(120, \count($consumed));
        $this->assertSame(120, \count(\array_unique($consumed)));

        $sorted = $consumed;
        \sort($sorted);
        $expected = [];

        for ($p = 0; $p < 3; $p++) {
            for ($i = 0; $i < 40; $i++) {
                $expected[] = $p * 1000 + $i;
            }
        }

        \sort($expected);
        $this->assertSame($expected, $sorted);
        $this->assertTrue($coordinator->isFulfilled());
        $this->assertLoopIdle();
    }
}
