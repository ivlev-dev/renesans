<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Tests;

require_once __DIR__ . '/HttpClientTestCase.php';

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;
use Renesans\Http\Client\Exception\RequestException;
use Renesans\Http\Client\HttpClientOptions;
use Renesans\Http\Client\Internal\RequestBody;
use Renesans\Http\Message\Request;

final class RequestBodyTest extends TestCase
{
    #[Test]
    public function rewindsIteratorBeforeFirstReadAndReadsAllChunks(): void
    {
        $iterator = new class () implements \Iterator {
            /** @var list<string> */
            private array $items = ['first', 'second'];
            private int $index = 0;
            public bool $rewound = false;

            public function rewind(): void
            {
                $this->rewound = true;
                $this->index = 0;
            }

            public function valid(): bool
            {
                return $this->rewound && $this->index < count($this->items);
            }

            public function current(): mixed
            {
                return $this->items[$this->index];
            }

            public function key(): mixed
            {
                return $this->index;
            }

            public function next(): void
            {
                $this->index++;
            }
        };

        $aggregate = new class ($iterator) implements \IteratorAggregate, StreamInterface {
            public int $getIteratorCalls = 0;

            public function __construct(private \Iterator $iterator)
            {
            }

            public function getIterator(): \Traversable
            {
                $this->getIteratorCalls++;

                return $this->iterator;
            }

            public function __toString(): string
            {
                return '';
            }

            public function close(): void
            {
            }

            public function detach()
            {
                return null;
            }

            public function getSize(): ?int
            {
                return null;
            }

            public function tell(): int
            {
                return 0;
            }

            public function eof(): bool
            {
                return true;
            }

            public function isSeekable(): bool
            {
                return false;
            }

            public function seek(int $offset, int $whence = SEEK_SET): void
            {
            }

            public function rewind(): void
            {
            }

            public function isWritable(): bool
            {
                return false;
            }

            public function write(string $string): int
            {
                return 0;
            }

            public function isReadable(): bool
            {
                return false;
            }

            public function read(int $length): string
            {
                return '';
            }

            public function getContents(): string
            {
                return '';
            }

            public function getMetadata(?string $key = null)
            {
                return null;
            }
        };

        $request = new Request('POST', 'http://example.com/', [], $aggregate);
        $body = RequestBody::fromRequest($request, new HttpClientOptions());

        self::assertFalse($iterator->rewound);
        self::assertSame('first', $body->read(100));
        self::assertTrue($iterator->rewound);
        self::assertSame('second', $body->read(100));
        self::assertSame('', $body->read(100));
        self::assertSame(1, $aggregate->getIteratorCalls);
    }

    #[Test]
    public function wrapsGeneratorFailureInRequestException(): void
    {
        $generator = static function (): \Generator {
            yield 'first';
            throw new \RuntimeException('generator failed');
        };
        $aggregate = new class ($generator) implements \IteratorAggregate, StreamInterface {
            public function __construct(private \Closure $generator)
            {
            }

            public function getIterator(): \Traversable
            {
                return ($this->generator)();
            }

            public function __toString(): string
            {
                return '';
            }

            public function close(): void
            {
            }

            public function detach()
            {
                return null;
            }

            public function getSize(): ?int
            {
                return null;
            }

            public function tell(): int
            {
                return 0;
            }

            public function eof(): bool
            {
                return true;
            }

            public function isSeekable(): bool
            {
                return false;
            }

            public function seek(int $offset, int $whence = SEEK_SET): void
            {
            }

            public function rewind(): void
            {
            }

            public function isWritable(): bool
            {
                return false;
            }

            public function write(string $string): int
            {
                return 0;
            }

            public function isReadable(): bool
            {
                return false;
            }

            public function read(int $length): string
            {
                return '';
            }

            public function getContents(): string
            {
                return '';
            }

            public function getMetadata(?string $key = null)
            {
                return null;
            }
        };

        $request = new Request('POST', 'http://example.com/', [], $aggregate);
        $body = RequestBody::fromRequest($request, new HttpClientOptions());

        try {
            $body->read(100);
            self::fail('Expected RequestException');
        } catch (RequestException $error) {
            self::assertSame($request, $error->getRequest());
            $previous = $error->getPrevious();
            self::assertInstanceOf(\RuntimeException::class, $previous);
            self::assertSame('generator failed', $previous->getMessage());
        }
    }

    #[Test]
    public function wrapsStringableFailureInRequestException(): void
    {
        $value = new class () implements \Stringable {
            public function __toString(): string
            {
                throw new \RuntimeException('stringable failed');
            }
        };
        $aggregate = new class ($value) implements \IteratorAggregate, StreamInterface {
            public function __construct(private object $value)
            {
            }

            public function getIterator(): \Traversable
            {
                return new \ArrayIterator([$this->value]);
            }

            public function __toString(): string
            {
                return '';
            }

            public function close(): void
            {
            }

            public function detach()
            {
                return null;
            }

            public function getSize(): ?int
            {
                return null;
            }

            public function tell(): int
            {
                return 0;
            }

            public function eof(): bool
            {
                return true;
            }

            public function isSeekable(): bool
            {
                return false;
            }

            public function seek(int $offset, int $whence = SEEK_SET): void
            {
            }

            public function rewind(): void
            {
            }

            public function isWritable(): bool
            {
                return false;
            }

            public function write(string $string): int
            {
                return 0;
            }

            public function isReadable(): bool
            {
                return false;
            }

            public function read(int $length): string
            {
                return '';
            }

            public function getContents(): string
            {
                return '';
            }

            public function getMetadata(?string $key = null)
            {
                return null;
            }
        };

        $request = new Request('POST', 'http://example.com/', [], $aggregate);
        $body = RequestBody::fromRequest($request, new HttpClientOptions());

        try {
            $body->read(100);
            self::fail('Expected RequestException');
        } catch (RequestException $error) {
            self::assertSame($request, $error->getRequest());
            self::assertInstanceOf(\RuntimeException::class, $error->getPrevious());
        }
    }

    #[Test]
    public function wrapsGetIteratorFailureInRequestException(): void
    {
        $aggregate = new class () implements \IteratorAggregate, StreamInterface {
            public function getIterator(): \Traversable
            {
                throw new \RuntimeException('getIterator failed');
            }

            public function __toString(): string
            {
                return '';
            }

            public function close(): void
            {
            }

            public function detach()
            {
                return null;
            }

            public function getSize(): ?int
            {
                return null;
            }

            public function tell(): int
            {
                return 0;
            }

            public function eof(): bool
            {
                return true;
            }

            public function isSeekable(): bool
            {
                return false;
            }

            public function seek(int $offset, int $whence = SEEK_SET): void
            {
            }

            public function rewind(): void
            {
            }

            public function isWritable(): bool
            {
                return false;
            }

            public function write(string $string): int
            {
                return 0;
            }

            public function isReadable(): bool
            {
                return false;
            }

            public function read(int $length): string
            {
                return '';
            }

            public function getContents(): string
            {
                return '';
            }

            public function getMetadata(?string $key = null)
            {
                return null;
            }
        };

        $request = new Request('POST', 'http://example.com/', [], $aggregate);
        $body = RequestBody::fromRequest($request, new HttpClientOptions());

        try {
            $body->read(100);
            self::fail('Expected RequestException');
        } catch (RequestException $error) {
            self::assertSame($request, $error->getRequest());
            $previous = $error->getPrevious();
            self::assertInstanceOf(\RuntimeException::class, $previous);
            self::assertSame('getIterator failed', $previous->getMessage());
        }
    }
}
