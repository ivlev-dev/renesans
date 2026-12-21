<?php

declare(strict_types=1);

namespace Renesans\Mailer\Template;

interface TemplateRendererInterface
{
    /**
     * Render a template with the given data.
     *
     * For inline string templates `$template` is the template source; for file
     * templates it is a path relative to the configured base directory.
     * `$escape` controls HTML escaping of interpolated values where the renderer
     * supports it (enabled by default).
     *
     * @param array<string, mixed> $data
     *
     * @throws \Renesans\Mailer\Exception\TemplateRenderException
     */
    public function render(string $template, array $data = [], bool $escape = true): string;
}
