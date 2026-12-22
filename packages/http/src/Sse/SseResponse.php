<?php

declare(strict_types=1);

namespace Renesans\Http\Sse;

use Generator;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Http\Message\Response;
use Renesans\Http\StreamingBody;

/**
 * Factory and helpers for Server-Sent Events responses.
 */
final class SseResponse
{
    public const string CONTENT_TYPE = 'text/event-stream';

    /**
     * @param iterable<mixed>|callable(): iterable<mixed> $events
     * @param array<string, string|list<string>> $headers
     */
    public static function create(iterable|callable $events, array $headers = []): ResponseInterface
    {
        $headers = self::mergeHeaders($headers);
        $stream = new StreamingBody(static function () use ($events): Generator {
            yield from self::encode($events);
        });

        return new Response(200, $headers, $stream);
    }

    /**
     * @param iterable<mixed>|callable(): iterable<mixed> $events
     * @param array<string, string|list<string>> $headers
     */
    public static function fromRequest(
        ServerRequestInterface $request,
        iterable|callable $events,
        array $headers = [],
    ): ResponseInterface {
        return self::create($events, $headers);
    }

    public static function lastEventId(ServerRequestInterface $request): ?string
    {
        $value = \trim($request->getHeaderLine('Last-Event-ID'));

        return $value === '' ? null : $value;
    }

    /**
     * @param iterable<mixed>|callable(): iterable<mixed> $events
     * @return Generator<int, string>
     */
    public static function encode(iterable|callable $events): Generator
    {
        if (\is_callable($events) && !\is_iterable($events)) {
            $events = $events();
        }

        foreach ($events as $event) {
            if ($event instanceof SseEvent) {
                yield $event->format();
                continue;
            }

            if (\is_string($event)) {
                yield $event;
                continue;
            }

            throw new InvalidArgumentException('SSE events must be SseEvent instances or formatted strings');
        }
    }

    /**
     * @param array<string, string|list<string>> $headers
     * @return array<string, string|list<string>>
     */
    private static function mergeHeaders(array $headers): array
    {
        $defaults = [
            'Content-Type' => self::CONTENT_TYPE,
            'Cache-Control' => 'no-cache',
            'X-Accel-Buffering' => 'no',
        ];
        $byLower = [];

        foreach ($defaults as $name => $value) {
            $byLower[\strtolower($name)] = $name;
        }

        foreach ($headers as $name => $value) {
            $name = (string) $name;
            $lower = \strtolower($name);

            if (isset($byLower[$lower])) {
                unset($defaults[$byLower[$lower]]);
            }

            $byLower[$lower] = $name;
            $defaults[$name] = $value;
        }

        return $defaults;
    }
}
