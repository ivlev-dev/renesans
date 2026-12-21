<?php

declare(strict_types=1);

namespace Renesans\Webhooks;

use Renesans\Webhooks\Exception\InvalidWebhookEndpointException;

final class WebhookEventMatcher
{
    private const string PATTERN_CHARS = '/^[A-Za-z0-9_.\-:\\\\@*]+$/D';
    private const string EVENT_CHARS = '/^[A-Za-z0-9_.\-:\\\\@]+$/D';
    private const int MAX_LENGTH = 191;

    public static function assertValidEventName(string $event): void
    {
        if ($event === '' || strlen($event) > self::MAX_LENGTH) {
            throw new InvalidWebhookEndpointException('Webhook event name must be a non-empty string of at most 191 characters');
        }

        if (preg_match(self::EVENT_CHARS, $event) !== 1) {
            throw new InvalidWebhookEndpointException(sprintf("Invalid webhook event name '%s'", $event));
        }
    }

    public static function assertValidPattern(string $pattern): void
    {
        if ($pattern === '' || strlen($pattern) > self::MAX_LENGTH) {
            throw new InvalidWebhookEndpointException('Webhook event pattern must be a non-empty string of at most 191 characters');
        }

        if (preg_match(self::PATTERN_CHARS, $pattern) !== 1) {
            throw new InvalidWebhookEndpointException(sprintf("Invalid webhook event pattern '%s'", $pattern));
        }

        if (str_contains($pattern, '**')) {
            throw new InvalidWebhookEndpointException(sprintf("Invalid webhook event pattern '%s': consecutive wildcards are not allowed", $pattern));
        }

        foreach (explode('.', $pattern) as $segment) {
            if ($segment === '') {
                throw new InvalidWebhookEndpointException(sprintf("Invalid webhook event pattern '%s': empty segment", $pattern));
            }
        }
    }

    public static function matches(string $pattern, string $event): bool
    {
        self::assertValidPattern($pattern);

        if ($event === '' || strlen($event) > self::MAX_LENGTH || preg_match(self::EVENT_CHARS, $event) !== 1) {
            return false;
        }

        $regex = '/^' . str_replace('\\*', '.*', preg_quote($pattern, '/')) . '$/D';

        return preg_match($regex, $event) === 1;
    }

    /**
     * @param list<string> $patterns
     */
    public static function matchesAny(array $patterns, string $event): bool
    {
        foreach ($patterns as $pattern) {
            if (self::matches($pattern, $event)) {
                return true;
            }
        }

        return false;
    }
}
