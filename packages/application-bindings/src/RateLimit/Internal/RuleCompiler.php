<?php

declare(strict_types=1);

namespace Renesans\Bindings\RateLimit\Internal;

use Closure;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Application\Application;
use Renesans\RateLimit\InvalidRateLimitException;
use Renesans\RateLimit\RateLimitAlgorithm;
use Renesans\RateLimit\RateLimitRule;

/**
 * @internal
 */
final class RuleCompiler
{
    /**
     * @param array<array-key, mixed> $config
     * @return RateLimitRule|list<RateLimitRule>|Closure
     */
    public static function buildRuleSpec(Application $app, array $config): RateLimitRule|array|Closure
    {
        if (array_key_exists('rule_resolver', $config) && $config['rule_resolver'] !== null) {
            return ConfigReader::resolveCallable($app, $config['rule_resolver'], 'rate_limit.rule_resolver');
        }

        if (array_key_exists('rule', $config) && $config['rule'] !== null) {
            return self::buildRuleValue($app, $config['rule'], $config, 'rate_limit.rule');
        }

        if (array_key_exists('rules', $config) && $config['rules'] !== null) {
            return self::buildRuleValue($app, $config['rules'], $config, 'rate_limit.rules');
        }

        return [];
    }

    /**
     * @param array<array-key, mixed> $rootConfig
     * @return RateLimitRule|list<RateLimitRule>|Closure
     */
    private static function buildRuleValue(Application $app, mixed $value, array $rootConfig, string $label): RateLimitRule|array|Closure
    {
        if ($value instanceof RateLimitRule) {
            return $value;
        }

        if ($value instanceof Closure) {
            return $value;
        }

        if (is_array($value)) {
            if (is_callable($value)) {
                return Closure::fromCallable($value);
            }

            return self::compileRulesArray($app, $value, $label);
        }

        if (is_callable($value)) {
            return Closure::fromCallable($value);
        }

        if (is_string($value)) {
            $trimmed = trim($value);

            if ($trimmed === '') {
                throw new InvalidRateLimitException(sprintf("Configuration '%s' must not be empty", $label));
            }

            $container = $app->getContainer();

            if ($container->isRegistered($trimmed) || class_exists($trimmed)) {
                $resolved = ConfigReader::resolveService($app, $trimmed, $label);

                if ($resolved instanceof RateLimitRule) {
                    return $resolved;
                }

                if (is_array($resolved)) {
                    if (is_callable($resolved)) {
                        return Closure::fromCallable($resolved);
                    }

                    return self::compileRulesArray($app, $resolved, $label);
                }

                if (is_callable($resolved)) {
                    return Closure::fromCallable($resolved);
                }

                throw new InvalidRateLimitException(sprintf(
                    "Rate limit rule service '%s' must return RateLimitRule, rule array or callable",
                    $trimmed,
                ));
            }

            throw new InvalidRateLimitException(sprintf("Configuration '%s' references unknown rule service '%s'", $label, $trimmed));
        }

        throw new InvalidRateLimitException(sprintf("Configuration '%s' must be a RateLimitRule, rule array, callable or service id", $label));
    }

    /**
     * @param array<array-key, mixed> $rulesConfig
     * @return list<RateLimitRule>|Closure
     */
    private static function compileRulesArray(Application $app, array $rulesConfig, string $label): array|Closure
    {
        if ($rulesConfig === []) {
            return [];
        }

        if (!array_is_list($rulesConfig)) {
            if (self::isSingleRuleDefinition($rulesConfig)) {
                $entries = [$rulesConfig];
            } else {
                $entries = [];

                foreach ($rulesConfig as $pattern => $entry) {
                    if (!is_string($pattern) || preg_match('/^([A-Za-z*]+)\s+(\*|\/\S*)$/', trim($pattern), $matches) !== 1) {
                        throw new InvalidRateLimitException(sprintf(
                            "Configuration '%s' rule keys must be rule fields or 'METHOD /path' patterns",
                            $label,
                        ));
                    }

                    if ($entry instanceof RateLimitRule) {
                        $entries[] = [
                            'method' => $matches[1],
                            'path' => $matches[2],
                            '__rule' => $entry,
                        ];
                        continue;
                    }

                    if (!is_array($entry)) {
                        throw new InvalidRateLimitException(sprintf("Configuration '%s.%s' must be a rule array or RateLimitRule", $label, $pattern));
                    }

                    $entry['method'] = $matches[1];
                    $entry['path'] = $matches[2];
                    $entries[] = $entry;
                }
            }
        } else {
            $entries = $rulesConfig;
        }

        $staticRules = [];

        /** @var array<string, array{method: string, path: string, rules: list<RateLimitRule>}> $routes */
        $routes = [];

        foreach ($entries as $index => $entry) {
            if ($entry instanceof RateLimitRule) {
                $staticRules[] = $entry;
                continue;
            }

            if (is_string($entry)) {
                $serviceId = trim($entry);

                if ($serviceId === '') {
                    throw new InvalidRateLimitException(sprintf("Configuration '%s.%s' must not be empty", $label, (string) $index));
                }

                $resolved = ConfigReader::resolveService($app, $serviceId, $label . '.' . (string) $index);

                if ($resolved instanceof RateLimitRule) {
                    $staticRules[] = $resolved;
                    continue;
                }

                throw new InvalidRateLimitException(sprintf(
                    "Rate limit rule service '%s' must return a %s instance",
                    $serviceId,
                    RateLimitRule::class,
                ));
            }

            if (!is_array($entry)) {
                throw new InvalidRateLimitException(sprintf("Configuration '%s.%s' must be a rule array or RateLimitRule", $label, (string) $index));
            }

            $embeddedRule = $entry['__rule'] ?? null;
            $hasRoute = array_key_exists('method', $entry)
                || array_key_exists('path', $entry)
                || $embeddedRule instanceof RateLimitRule;

            if ($hasRoute) {
                $method = self::routeMethod($entry, $label, (string) $index);
                $path = self::routePath($entry, $label, (string) $index);
                $defaultKey = self::defaultRouteKey($method, $path, (string) $index);
                $rule = $embeddedRule instanceof RateLimitRule
                    ? $embeddedRule
                    : self::buildRule($entry, $defaultKey, $label . '.' . (string) $index);
                $routeKey = $method . ' ' . $path;

                if (!isset($routes[$routeKey])) {
                    $routes[$routeKey] = ['method' => $method, 'path' => $path, 'rules' => []];
                }

                $routes[$routeKey]['rules'][] = $rule;
                continue;
            }

            $staticRules[] = self::buildRule($entry, null, $label . '.' . (string) $index);
        }

        if ($routes === []) {
            return $staticRules;
        }

        $routeList = array_values($routes);

        return static function (ServerRequestInterface $request) use ($staticRules, $routeList): array {
            $method = strtoupper(trim($request->getMethod()));
            $path = $request->getUri()->getPath();

            if ($path === '') {
                $path = '/';
            }

            $rules = $staticRules;

            foreach ($routeList as $route) {
                if ($route['method'] !== '*' && $route['method'] !== $method) {
                    continue;
                }

                if ($route['path'] !== '*' && $route['path'] !== $path) {
                    continue;
                }

                foreach ($route['rules'] as $rule) {
                    $rules[] = $rule;
                }
            }

            return $rules;
        };
    }

    /**
     * @param array<array-key, mixed> $config
     */
    private static function isSingleRuleDefinition(array $config): bool
    {
        foreach (['key', 'max_attempts', 'decay_seconds', 'algorithm', 'cost', 'method', 'path'] as $key) {
            if (array_key_exists($key, $config)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<array-key, mixed> $entry
     */
    private static function routeMethod(array $entry, string $label, string $index): string
    {
        if (!array_key_exists('method', $entry) || $entry['method'] === null) {
            return '*';
        }

        $value = $entry['method'];

        if (!is_string($value) || preg_match('/^[A-Za-z*]+$/', trim($value)) !== 1) {
            throw new InvalidRateLimitException(sprintf("Configuration '%s.%s.method' must be an HTTP method or '*'", $label, $index));
        }

        $normalized = strtoupper(trim($value));

        return $normalized === 'ANY' ? '*' : $normalized;
    }

    /**
     * @param array<array-key, mixed> $entry
     */
    private static function routePath(array $entry, string $label, string $index): string
    {
        $value = $entry['path'] ?? null;

        if (!is_string($value) || $value === '') {
            throw new InvalidRateLimitException(sprintf("Configuration '%s.%s.path' must be a non-empty path or '*'", $label, $index));
        }

        if ($value !== '*' && !str_starts_with($value, '/')) {
            throw new InvalidRateLimitException(sprintf("Configuration '%s.%s.path' must start with '/' or be '*'", $label, $index));
        }

        return $value;
    }

    private static function defaultRouteKey(string $method, string $path, string $index): string
    {
        $methodPart = $method === '*' ? 'any' : strtolower($method);
        $pathPart = trim($path, '/');
        $key = strtolower($methodPart . ($pathPart === '' ? '' : '-' . $pathPart));

        return $key !== '' && $key !== '-' ? $key : 'rule-' . $index;
    }

    /**
     * @param array<array-key, mixed> $entry
     */
    private static function buildRule(array $entry, ?string $defaultKey, string $label): RateLimitRule
    {
        $keyRaw = array_key_exists('key', $entry) ? $entry['key'] : $defaultKey;

        if (!is_string($keyRaw) || trim($keyRaw) === '') {
            throw new InvalidRateLimitException(sprintf("Configuration '%s.key' must be a non-empty string", $label));
        }

        $maxAttempts = ConfigReader::intOption($entry, 'max_attempts', 5, $label);
        $decaySeconds = ConfigReader::intOption($entry, 'decay_seconds', 60, $label);
        $cost = ConfigReader::intOption($entry, 'cost', 1, $label);
        $algorithm = self::algorithmOption($entry['algorithm'] ?? RateLimitAlgorithm::FixedWindow, $label);

        return new RateLimitRule(
            key: trim($keyRaw),
            maxAttempts: $maxAttempts,
            decaySeconds: $decaySeconds,
            algorithm: $algorithm,
            cost: $cost,
        );
    }

    private static function algorithmOption(mixed $value, string $label): RateLimitAlgorithm
    {
        if ($value instanceof RateLimitAlgorithm) {
            return $value;
        }

        if (!is_string($value) || trim($value) === '') {
            throw new InvalidRateLimitException(sprintf("Configuration '%s.algorithm' must be fixed_window, sliding_window or token_bucket", $label));
        }

        $normalized = strtolower(trim($value));
        $normalized = str_replace(['-', ' '], '_', $normalized);

        return match ($normalized) {
            'fixed_window', 'fixed', 'fixedwindow' => RateLimitAlgorithm::FixedWindow,
            'sliding_window', 'sliding', 'slidingwindow' => RateLimitAlgorithm::SlidingWindow,
            'token_bucket', 'token', 'bucket', 'tokenbucket' => RateLimitAlgorithm::TokenBucket,
            default => throw new InvalidRateLimitException(sprintf(
                "Configuration '%s.algorithm' has unsupported value '%s'",
                $label,
                $value,
            )),
        };
    }
}
