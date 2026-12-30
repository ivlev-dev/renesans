<?php

declare(strict_types=1);

namespace Renesans\RateLimit;

use Closure;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Http\Message\Response;

final class RateLimitMiddleware implements MiddlewareInterface
{
    /**
     * @var Closure(ServerRequestInterface): mixed
     */
    private readonly Closure $ruleResolver;

    private readonly RateLimitKeyResolverInterface $keyResolver;

    /**
     * @var (Closure(ServerRequestInterface, RateLimitResult): mixed)|null
     */
    private readonly ?Closure $onExceeded;

    /**
     * @var list<RateLimitRule>|null
     */
    private readonly ?array $staticRules;

    private readonly RateLimitMiddlewareOptions $options;

    /**
     * @param RateLimitRule|array<array-key, RateLimitRule>|callable $rule
     * @param callable|RateLimitKeyResolverInterface|null $keyResolver
     * @param callable|null $onExceeded
     */
    public function __construct(
        private readonly RateLimiter $limiter,
        RateLimitRule|array|callable $rule,
        callable|RateLimitKeyResolverInterface|null $keyResolver = null,
        ?callable $onExceeded = null,
        ?RateLimitMiddlewareOptions $options = null,
    ) {
        $this->options = $options ?? new RateLimitMiddlewareOptions();

        if ($rule instanceof RateLimitRule) {
            $rules = [$rule];
            $this->staticRules = $rules;
            $this->ruleResolver = static fn (ServerRequestInterface $request): array => $rules;
        } elseif (\is_array($rule)) {
            $rules = $this->normalizeRules($rule);
            $this->staticRules = $rules;
            $this->ruleResolver = static fn (ServerRequestInterface $request): array => $rules;
        } else {
            $this->staticRules = null;
            $this->ruleResolver = Closure::fromCallable($rule);
        }

        if ($keyResolver instanceof RateLimitKeyResolverInterface) {
            $this->keyResolver = $keyResolver;
        } elseif ($keyResolver !== null) {
            $this->keyResolver = new CallableKeyResolver($keyResolver);
        } else {
            $this->keyResolver = new ClientIpKeyResolver();
        }

        if ($onExceeded !== null) {
            $this->onExceeded = Closure::fromCallable($onExceeded);
        } else {
            $this->onExceeded = $this->options->onExceeded();
        }
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if ($this->options->skipOptions && \strcasecmp($request->getMethod(), 'OPTIONS') === 0) {
            return $handler->handle($request);
        }

        $rules = $this->staticRules ?? $this->resolveRules($request);

        if ($rules === []) {
            return $handler->handle($request);
        }

        $subject = \trim($this->keyResolver->resolve($request));

        if ($subject === '') {
            throw new InvalidRateLimitException('Rate limit key resolver returned an empty key');
        }

        $prefix = $this->options->keyPrefix;
        $includeLegacy = $this->options->includeLegacyHeaders;

        if (\count($rules) === 1) {
            $rule = $rules[0];
            $bucketKey = $prefix . $rule->key . ':' . $subject;
            $result = $this->limiter->attempt(
                $bucketKey,
                $rule->maxAttempts,
                $rule->decaySeconds,
                $rule->algorithm,
                $rule->cost,
            );

            if (!$result->allowed) {
                return $this->exceededResponse($request, $result);
            }

            $response = $handler->handle($request);

            return RateLimitHeaders::apply($response, RateLimitHeaders::build($result, $includeLegacy));
        }

        $limiting = null;
        $selected = null;

        foreach ($rules as $rule) {
            $bucketKey = $prefix . $rule->key . ':' . $subject;
            $result = $this->limiter->attempt(
                $bucketKey,
                $rule->maxAttempts,
                $rule->decaySeconds,
                $rule->algorithm,
                $rule->cost,
            );

            if (!$result->allowed) {
                $limiting = $result;
                break;
            }

            if ($selected === null || $result->remaining < $selected->remaining) {
                $selected = $result;
            }
        }

        if ($limiting !== null) {
            return $this->exceededResponse($request, $limiting);
        }

        $response = $handler->handle($request);

        return RateLimitHeaders::apply($response, RateLimitHeaders::build($selected, $includeLegacy));
    }

    /**
     * @param array<array-key, mixed> $rules
     * @return list<RateLimitRule>
     */
    private function normalizeRules(array $rules): array
    {
        $normalized = [];

        foreach ($rules as $rule) {
            if (!$rule instanceof RateLimitRule) {
                throw new InvalidRateLimitException('Rate limit rules must be instances of RateLimitRule');
            }

            $normalized[] = $rule;
        }

        return $normalized;
    }

    /**
     * @return list<RateLimitRule>
     */
    private function resolveRules(ServerRequestInterface $request): array
    {
        $value = ($this->ruleResolver)($request);

        if ($value === null) {
            return [];
        }

        if ($value instanceof RateLimitRule) {
            return [$value];
        }

        if (\is_array($value)) {
            return $this->normalizeRules($value);
        }

        throw new InvalidRateLimitException('Rate limit rule resolver must return a rule, a list of rules or null');
    }

    private function exceededResponse(ServerRequestInterface $request, RateLimitResult $result): ResponseInterface
    {
        $headers = $result->headers($this->options->includeLegacyHeaders);

        if ($this->onExceeded !== null) {
            $response = ($this->onExceeded)($request, $result);

            if (!$response instanceof ResponseInterface) {
                throw new RateLimitException('Rate limit exceeded handler must return a PSR-7 response');
            }

            return RateLimitHeaders::apply($response, $headers);
        }

        return new Response(
            429,
            $headers + ['Content-Type' => 'text/plain; charset=utf-8'],
            'Too Many Requests',
        );
    }
}
