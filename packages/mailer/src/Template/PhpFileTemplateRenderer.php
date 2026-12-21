<?php

declare(strict_types=1);

namespace Renesans\Mailer\Template;

use Renesans\Mailer\Exception\MailerException;
use Renesans\Mailer\Exception\TemplateRenderException;
use Stringable;
use Throwable;

/**
 * Renders PHP template files located under a fixed base directory.
 *
 * Templates are executed in an isolated scope with `$data` (array), extracted
 * data keys, `$esc` (HTML escaping helper) and, when a layout is configured,
 * the rendered child template available as `$content` inside the layout.
 * Path traversal, absolute paths, null bytes and symlink escapes are rejected.
 *
 * Values that do not look like file paths (no slash/backslash, not starting
 * with a dot and not ending with `.php`) are treated as inline string
 * templates, so inline subjects work with file-based bodies. Inline templates
 * are delegated to StringTemplateRenderer and do not receive a layout.
 */
final class PhpFileTemplateRenderer implements TemplateRendererInterface
{
    private readonly string $basePath;

    private readonly ?string $layout;

    private readonly StringTemplateRenderer $inlineRenderer;

    public function __construct(string $baseDirectory, ?string $layout = null)
    {
        $resolved = realpath($baseDirectory);

        if ($resolved === false || !is_dir($resolved)) {
            throw new MailerException(sprintf('Template base directory does not exist: %s', $baseDirectory));
        }

        $this->basePath = rtrim($resolved, DIRECTORY_SEPARATOR);
        $this->inlineRenderer = new StringTemplateRenderer();

        if ($layout !== null) {
            $layout = trim($layout);

            if ($layout === '') {
                throw new MailerException('Template layout path must not be empty');
            }

            $this->layout = $layout;
        } else {
            $this->layout = null;
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    public function render(string $template, array $data = [], bool $escape = true): string
    {
        if (!self::looksLikePath($template)) {
            return $this->inlineRenderer->render($template, $data, $escape);
        }

        try {
            $path = $this->resolvePath($template);
            $output = self::capture($path, $data);

            if ($this->layout !== null) {
                $layoutPath = $this->resolvePath($this->layout);
                $layoutData = $data;
                $layoutData['content'] = $output;
                $output = self::capture($layoutPath, $layoutData);
            }

            return $output;
        } catch (TemplateRenderException $error) {
            throw $error;
        } catch (Throwable $error) {
            throw new TemplateRenderException(sprintf(
                'Failed to render PHP template "%s": %s',
                $template,
                $error->getMessage(),
            ), 0, $error);
        }
    }

    private static function looksLikePath(string $template): bool
    {
        $trimmed = trim($template, " \t\n\r\v");

        return str_contains($template, "\0")
            || str_contains($template, '/')
            || str_contains($template, '\\')
            || str_starts_with($trimmed, '.')
            || str_ends_with(strtolower($trimmed), '.php')
            || preg_match('/^[A-Za-z]:/', $trimmed) === 1;
    }

    private function resolvePath(string $template): string
    {
        if (str_contains($template, "\0")) {
            throw new TemplateRenderException('Template path contains a null byte');
        }

        $candidate = trim($template);

        if ($candidate === '') {
            throw new TemplateRenderException('Template path must not be empty');
        }

        if (str_contains($candidate, '\\')) {
            throw new TemplateRenderException(sprintf('Template path must use forward slashes: %s', $template));
        }

        if (str_starts_with($candidate, '/') || preg_match('/^[A-Za-z]:/', $candidate) === 1) {
            throw new TemplateRenderException(sprintf('Template path must be relative: %s', $template));
        }

        $segments = explode('/', $candidate);

        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new TemplateRenderException(sprintf(
                    'Template path contains forbidden segment: %s',
                    $template,
                ));
            }
        }

        if (!str_ends_with(strtolower($candidate), '.php')) {
            throw new TemplateRenderException(sprintf('Template file must have .php extension: %s', $template));
        }

        $path = $this->basePath . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $segments);
        $resolved = realpath($path);

        if ($resolved === false || !is_file($resolved)) {
            throw new TemplateRenderException(sprintf('Template file not found: %s', $template));
        }

        if (!str_starts_with($resolved, $this->basePath . DIRECTORY_SEPARATOR)) {
            throw new TemplateRenderException(sprintf('Template path escapes base directory: %s', $template));
        }

        if (!is_readable($resolved)) {
            throw new TemplateRenderException(sprintf('Template file is not readable: %s', $template));
        }

        return $resolved;
    }

    /**
     * @param array<string, mixed> $__data
     */
    private static function capture(string $__path, array $__data): string
    {
        $esc = static function (mixed $value): string {
            if ($value === null) {
                return '';
            }

            if (is_string($value)) {
                $string = $value;
            } elseif (is_int($value) || is_float($value)) {
                $string = (string) $value;
            } elseif (is_bool($value)) {
                $string = $value ? '1' : '';
            } elseif ($value instanceof Stringable) {
                $string = (string) $value;
            } else {
                throw new TemplateRenderException('Template value cannot be converted to string');
            }

            return htmlspecialchars($string, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
        };

        $data = $__data;
        extract($__data, EXTR_SKIP);

        ob_start();

        try {
            $__result = include $__path;
            $buffer = ob_get_clean();
        } catch (Throwable $error) {
            ob_end_clean();

            throw $error;
        }

        $buffer = is_string($buffer) ? $buffer : '';

        if (is_string($__result)) {
            return $buffer . $__result;
        }

        if ($__result instanceof Stringable) {
            return $buffer . (string) $__result;
        }

        if ($__result !== null && $__result !== 1 && $__result !== true && $__result !== false) {
            throw new TemplateRenderException('PHP template returned an unsupported value type');
        }

        return $buffer;
    }
}
