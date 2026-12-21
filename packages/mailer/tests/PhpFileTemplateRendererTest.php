<?php

declare(strict_types=1);

namespace Renesans\Mailer\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Mailer\Exception\MailerException;
use Renesans\Mailer\Exception\TemplateRenderException;
use Renesans\Mailer\Template\PhpFileTemplateRenderer;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class PhpFileTemplateRendererTest extends TestCase
{
    /**
     * @var list<string>
     */
    private array $paths = [];

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) {
            self::removePath($path);
        }

        $this->paths = [];
    }

    #[Test]
    public function rendersPhpTemplateWithDataAndHelper(): void
    {
        $base = $this->tempDirectory();
        $this->writeFile($base . '/welcome.php', <<<'PHP'
<?php /** @var array<string, mixed> $data */ ?>
<h1><?= $esc($name) ?></h1>
<p><?= $data['city'] ?></p>
<p><?= $count ?> / <?= $flag ? 'yes' : 'no' ?></p>
PHP);
        $this->writeFile($base . '/emails/notice.php', '<?php echo "Notice: " . $esc($title); ?>');

        $renderer = new PhpFileTemplateRenderer($base);

        self::assertSame(
            "<h1>&lt;Alice &amp; Bob&gt;</h1>\n<p>Paris</p>\n<p>2 / yes</p>",
            $renderer->render('welcome.php', [
                'name' => '<Alice & Bob>',
                'city' => 'Paris',
                'count' => 2,
                'flag' => true,
            ]),
        );
        self::assertSame(
            'Notice: &quot;Sale&quot; &amp; more',
            $renderer->render('emails/notice.php', ['title' => '"Sale" & more']),
        );
        self::assertSame('Hello &lt;User&gt;', $renderer->render('Hello {{ name }}', ['name' => '<User>']));
        self::assertSame('Hello <User>', $renderer->render('Hello {{ name }}', ['name' => '<User>'], false));
        self::assertSame('Plain subject', $renderer->render('Plain subject'));
    }

    #[Test]
    public function wrapsTemplateInConfiguredLayout(): void
    {
        $base = $this->tempDirectory();
        $this->writeFile($base . '/layout.php', <<<'PHP'
<html><body><header><?= $esc($title) ?></header><main><?= $content ?></main></body></html>
PHP);
        $this->writeFile($base . '/page.php', '<p><?= $esc($text) ?></p>');

        $renderer = new PhpFileTemplateRenderer($base, 'layout.php');

        self::assertSame(
            '<html><body><header>Welcome &lt;all&gt;</header><main><p>Hello &amp; bye</p></main></body></html>',
            $renderer->render('page.php', [
                'title' => 'Welcome <all>',
                'text' => 'Hello & bye',
            ]),
        );
        self::assertSame(
            '<html><body><header></header><main><p>missing data ok</p></main></body></html>',
            $renderer->render('page.php', [
                'title' => '',
                'text' => 'missing data ok',
            ], false),
        );
    }

    #[Test]
    public function supportsTemplatesReturningString(): void
    {
        $base = $this->tempDirectory();
        $this->writeFile($base . '/return.php', "<?php return 'returned ' . \$value; ?>");

        $renderer = new PhpFileTemplateRenderer($base);

        self::assertSame('returned value', $renderer->render('return.php', ['value' => 'value']));
    }

    #[Test]
    public function rejectsPathTraversalAbsolutePathsAndSymlinkEscapes(): void
    {
        $root = $this->tempDirectory();
        $base = $root . '/templates';
        mkdir($base, 0777, true);
        $this->writeFile($base . '/ok.php', '<?php echo "ok"; ?>');
        $this->writeFile($root . '/outside.php', '<?php echo "secret"; ?>');
        $this->writeFile($base . '/secret.txt', 'secret');
        mkdir($base . '/sub', 0777, true);
        $linkCreated = @symlink($root . '/outside.php', $base . '/link.php');

        $renderer = new PhpFileTemplateRenderer($base);
        $templates = [
            '../outside.php',
            'sub/../../outside.php',
            $root . '/outside.php',
            'ok.php\\..\\outside.php',
            './ok.php',
            'sub//ok.php',
            'emails/secret.txt',
            "ok.php\0",
            'missing.php',
        ];

        if ($linkCreated) {
            $templates[] = 'link.php';
        }

        foreach ($templates as $template) {
            try {
                $renderer->render($template);
                self::fail('Expected TemplateRenderException for ' . $template);
            } catch (TemplateRenderException $error) {
                self::assertNotSame('', $error->getMessage());
            }
        }
    }

    #[Test]
    public function wrapsTemplateErrorsIntoMailerException(): void
    {
        $base = $this->tempDirectory();
        $this->writeFile($base . '/throws.php', "<?php throw new \\RuntimeException('boom'); ?>");
        $this->writeFile($base . '/broken.php', '<?php this is not valid php syntax !!!');
        $renderer = new PhpFileTemplateRenderer($base);

        try {
            $renderer->render('throws.php');
            self::fail('Expected TemplateRenderException');
        } catch (TemplateRenderException $error) {
            self::assertStringContainsString('Failed to render PHP template "throws.php"', $error->getMessage());
            self::assertStringContainsString('boom', $error->getMessage());
            self::assertNotNull($error->getPrevious());
        }

        try {
            $renderer->render('broken.php');
            self::fail('Expected TemplateRenderException');
        } catch (TemplateRenderException $error) {
            self::assertStringContainsString('Failed to render PHP template "broken.php"', $error->getMessage());
        }
    }

    #[Test]
    public function rejectsInvalidConfiguration(): void
    {
        $base = $this->tempDirectory();

        try {
            new PhpFileTemplateRenderer($base . '/missing');
            self::fail('Expected MailerException');
        } catch (MailerException) {
            self::addToAssertionCount(1);
        }

        try {
            new PhpFileTemplateRenderer($base, '   ');
            self::fail('Expected MailerException');
        } catch (MailerException) {
            self::addToAssertionCount(1);
        }

        $this->writeFile($base . '/ok.php', '<?php echo "ok"; ?>');
        $renderer = new PhpFileTemplateRenderer($base, 'missing-layout.php');

        $this->expectException(TemplateRenderException::class);
        $renderer->render('ok.php');
    }

    private function tempDirectory(): string
    {
        $path = sys_get_temp_dir() . '/renesans-mailer-template-' . bin2hex(random_bytes(8));
        mkdir($path, 0777, true);
        $this->paths[] = $path;

        return $path;
    }

    private function writeFile(string $path, string $content): void
    {
        $directory = dirname($path);

        if (!is_dir($directory)) {
            mkdir($directory, 0777, true);
        }

        file_put_contents($path, $content);
    }

    private static function removePath(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }

        if (!is_dir($path)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            $filePath = $file->getPathname();

            if ($file->isLink() || $file->isFile()) {
                @unlink($filePath);
            } elseif ($file->isDir()) {
                @rmdir($filePath);
            }
        }

        @rmdir($path);
    }
}
