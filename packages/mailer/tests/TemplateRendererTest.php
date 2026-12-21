<?php

declare(strict_types=1);

namespace Renesans\Mailer\Tests;

use ArrayObject;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Mailer\Exception\TemplateRenderException;
use Renesans\Mailer\Template\StringTemplateRenderer;
use Stringable;

final class TemplateRendererTest extends TestCase
{
    #[Test]
    public function escapesInterpolatedValuesByDefaultAndSupportsNestedPaths(): void
    {
        $renderer = new StringTemplateRenderer();
        $data = [
            'user' => [
                'name' => '<script>alert("x")</script>',
                'profile' => [
                    'city' => "O'Reilly & Co",
                ],
            ],
            'object' => (object) ['title' => '<i>Title</i>'],
            'arrayAccess' => new ArrayObject(['key' => '<b>value</b>']),
            'count' => 42,
            'ratio' => 1.5,
            'enabled' => true,
            'disabled' => false,
            'empty' => null,
            'link' => new class () implements Stringable {
                public function __toString(): string
                {
                    return '<a>link</a>';
                }
            },
        ];

        $rendered = $renderer->render(
            'body { color: red; } Hello {{ user.name }}, {{ user.profile.city }} / '
            . '{{ object.title }} / {{ arrayAccess.key }} / {{ count }} / {{ ratio }} / '
            . '{{ enabled }}-{{ disabled }}-{{ empty }} / {{ link }}',
            $data,
        );

        self::assertSame(
            'body { color: red; } Hello &lt;script&gt;alert(&quot;x&quot;)&lt;/script&gt;, '
            . 'O&apos;Reilly &amp; Co / &lt;i&gt;Title&lt;/i&gt; / &lt;b&gt;value&lt;/b&gt; / '
            . '42 / 1.5 / 1-- / &lt;a&gt;link&lt;/a&gt;',
            $rendered,
        );
    }

    #[Test]
    public function supportsRawFilterAndEscapeOption(): void
    {
        $renderer = new StringTemplateRenderer();
        $data = [
            'html' => '<strong>bold</strong>',
            'plain' => 'Tom & Jerry',
        ];

        self::assertSame(
            '<strong>bold</strong>',
            $renderer->render('{{ html | raw }}', $data),
        );
        self::assertSame(
            '<strong>bold</strong>',
            $renderer->render('{{ html|raw }}', $data),
        );
        self::assertSame(
            '<strong>bold</strong>',
            $renderer->render('{{ html }}', $data, false),
        );
        self::assertSame(
            'Tom &amp; Jerry',
            $renderer->render('{{ plain | e }}', $data, false),
        );
        self::assertSame(
            'Tom &amp; Jerry',
            $renderer->render('{{ plain | escape }}', $data),
        );
        self::assertSame(
            'Raw: <strong>bold</strong>; escaped: &lt;b&gt;',
            $renderer->render('Raw: {{ html | raw }}; escaped: {{ tag }}', $data + ['tag' => '<b>']),
        );
    }

    #[Test]
    public function throwsOnMissingVariable(): void
    {
        $renderer = new StringTemplateRenderer();

        try {
            $renderer->render('Hello {{ user.email }}', ['user' => ['name' => 'Alice']]);
            self::fail('Expected TemplateRenderException');
        } catch (TemplateRenderException $error) {
            self::assertSame('Template variable "user.email" is missing', $error->getMessage());
        }

        try {
            $renderer->render('{{ missing }}', []);
            self::fail('Expected TemplateRenderException');
        } catch (TemplateRenderException $error) {
            self::assertSame('Template variable "missing" is missing', $error->getMessage());
        }
    }

    #[Test]
    public function throwsOnInvalidTemplateExpressions(): void
    {
        $renderer = new StringTemplateRenderer();
        $cases = [
            ['{{ }}', 'Invalid template expression "{{  }}"'],
            ['{{ user..name }}', 'Invalid template expression "{{ user..name }}"'],
            ['{{ name | unknown }}', 'Unknown template filter "unknown" in expression "{{ name | unknown }}"'],
            ['Hello {{ name', 'Invalid template: unclosed "{{" placeholder'],
        ];

        foreach ($cases as [$template, $expected]) {
            try {
                $renderer->render($template, ['name' => 'Alice']);
                self::fail('Expected TemplateRenderException for ' . $template);
            } catch (TemplateRenderException $error) {
                self::assertSame($expected, $error->getMessage());
            }
        }
    }

    #[Test]
    public function throwsOnNonStringableValue(): void
    {
        $renderer = new StringTemplateRenderer();

        try {
            $renderer->render('{{ items }}', ['items' => ['a', 'b']]);
            self::fail('Expected TemplateRenderException');
        } catch (TemplateRenderException $error) {
            self::assertSame('Template variable "items" cannot be converted to string', $error->getMessage());
        }
    }

    #[Test]
    public function rendersTemplateWithoutPlaceholdersAsIs(): void
    {
        $renderer = new StringTemplateRenderer();

        self::assertSame('Plain text', $renderer->render('Plain text'));
        self::assertSame('', $renderer->render(''));
    }
}
