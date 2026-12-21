<?php

declare(strict_types=1);

namespace Renesans\Mailer\Template;

use Renesans\Mailer\Exception\TemplateRenderException;
use Stringable;

/**
 * Inline string templates with `{{ path.to.value }}` placeholders.
 *
 * Interpolated values are HTML-escaped by default. Use `{{ value | raw }}` for
 * unescaped output, `{{ value | e }}` (or `escape`) to force escaping, or pass
 * `$escape = false` to render() to disable escaping globally.
 */
final class StringTemplateRenderer implements TemplateRendererInterface
{
    private const EXPRESSION_PATTERN = '/^([A-Za-z_][A-Za-z0-9_-]*(?:\.[A-Za-z0-9_-]+)*)(?:\s*\|\s*([A-Za-z_][A-Za-z0-9_]*))?$/D';

    /**
     * @param array<string, mixed> $data
     */
    public function render(string $template, array $data = [], bool $escape = true): string
    {
        $output = '';
        $offset = 0;
        $length = strlen($template);

        while (true) {
            $start = strpos($template, '{{', $offset);

            if ($start === false) {
                $output .= substr($template, $offset);

                break;
            }

            $output .= substr($template, $offset, $start - $offset);
            $end = strpos($template, '}}', $start + 2);

            if ($end === false) {
                throw new TemplateRenderException('Invalid template: unclosed "{{" placeholder');
            }

            $expression = trim(substr($template, $start + 2, $end - ($start + 2)));
            $output .= $this->renderExpression($expression, $data, $escape);
            $offset = $end + 2;

            if ($offset >= $length) {
                break;
            }
        }

        return $output;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function renderExpression(string $expression, array $data, bool $escape): string
    {
        if (preg_match(self::EXPRESSION_PATTERN, $expression, $matches) !== 1) {
            throw new TemplateRenderException(sprintf('Invalid template expression "{{ %s }}"', $expression));
        }

        $path = $matches[1];
        $filter = $matches[2] ?? null;
        $shouldEscape = $escape;

        if ($filter !== null) {
            $normalized = strtolower($filter);

            if ($normalized === 'raw') {
                $shouldEscape = false;
            } elseif ($normalized === 'e' || $normalized === 'escape') {
                $shouldEscape = true;
            } else {
                throw new TemplateRenderException(sprintf(
                    'Unknown template filter "%s" in expression "{{ %s }}"',
                    $filter,
                    $expression,
                ));
            }
        }

        $value = $this->resolvePath($data, $path);
        $rendered = self::stringify($value, $path);

        if ($shouldEscape) {
            return htmlspecialchars($rendered, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
        }

        return $rendered;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function resolvePath(array $data, string $path): mixed
    {
        $segments = explode('.', $path);
        $cursor = $data;
        $traversed = '';

        foreach ($segments as $segment) {
            $traversed = $traversed === '' ? $segment : $traversed . '.' . $segment;

            if (is_array($cursor)) {
                if (!array_key_exists($segment, $cursor)) {
                    throw new TemplateRenderException(sprintf('Template variable "%s" is missing', $traversed));
                }

                $cursor = $cursor[$segment];

                continue;
            }

            if ($cursor instanceof \ArrayAccess) {
                if (!$cursor->offsetExists($segment)) {
                    throw new TemplateRenderException(sprintf('Template variable "%s" is missing', $traversed));
                }

                $cursor = $cursor[$segment];

                continue;
            }

            if (is_object($cursor)) {
                $vars = get_object_vars($cursor);

                if (!array_key_exists($segment, $vars)) {
                    throw new TemplateRenderException(sprintf('Template variable "%s" is missing', $traversed));
                }

                $cursor = $vars[$segment];

                continue;
            }

            throw new TemplateRenderException(sprintf('Template variable "%s" is missing', $traversed));
        }

        return $cursor;
    }

    private static function stringify(mixed $value, string $path): string
    {
        if ($value === null) {
            return '';
        }

        if (is_string($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        if (is_bool($value)) {
            return $value ? '1' : '';
        }

        if ($value instanceof Stringable) {
            return (string) $value;
        }

        throw new TemplateRenderException(sprintf(
            'Template variable "%s" cannot be converted to string',
            $path,
        ));
    }
}
