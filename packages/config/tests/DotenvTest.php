<?php

declare(strict_types=1);

namespace Renesans\Config\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Config\Dotenv;
use Renesans\Config\Exception\ConfigException;

final class DotenvTest extends TestCase
{
    /**
     * @var list<string>
     */
    private array $temporaryPaths = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryPaths as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }

        $this->temporaryPaths = [];
    }

    #[Test]
    public function itParsesBasicAndEmptyLinesAndComments(): void
    {
        $contents = <<<'ENV'
# leading comment

APP_NAME=renesans
EMPTY=
SPACED = value

   # indented comment
ENV;

        self::assertSame([
            'APP_NAME' => 'renesans',
            'EMPTY' => '',
            'SPACED' => 'value',
        ], Dotenv::parse($contents));
    }

    #[Test]
    public function itParsesExportPrefix(): void
    {
        self::assertSame(
            ['FOO' => 'bar', 'BAZ' => 'qux'],
            Dotenv::parse("export FOO=bar\nexport   BAZ=qux\n"),
        );
    }

    #[Test]
    public function itParsesSingleAndDoubleQuotedValues(): void
    {
        $contents = <<<'ENV'
SINGLE='hello world'
DOUBLE="hello world"
HASH_SINGLE='value # not comment'
HASH_DOUBLE="value # not comment"
SPACES="  padded  "
ENV;

        self::assertSame([
            'SINGLE' => 'hello world',
            'DOUBLE' => 'hello world',
            'HASH_SINGLE' => 'value # not comment',
            'HASH_DOUBLE' => 'value # not comment',
            'SPACES' => '  padded  ',
        ], Dotenv::parse($contents));
    }

    #[Test]
    public function itParsesDoubleQuotedEscapes(): void
    {
        $contents = <<<'ENV'
NEWLINE="line1\nline2"
TABS="a\tb"
RETURN="a\rb"
QUOTE="say \"hi\""
SLASH="c:\\path"
DOLLAR="cost \$5"
ENV;

        self::assertSame([
            'NEWLINE' => "line1\nline2",
            'TABS' => "a\tb",
            'RETURN' => "a\rb",
            'QUOTE' => 'say "hi"',
            'SLASH' => 'c:\\path',
            'DOLLAR' => 'cost $5',
        ], Dotenv::parse($contents));
    }

    #[Test]
    public function itIgnoresEscapesInSingleQuotes(): void
    {
        self::assertSame(
            ['VAR' => 'value', 'RAW' => 'line1\nline2 $VAR'],
            Dotenv::parse("VAR=value\nRAW='line1\\nline2 \$VAR'\n"),
        );
    }

    #[Test]
    public function itStripsInlineCommentsForUnquotedAndAfterQuotes(): void
    {
        $contents = <<<'ENV'
UNQUOTED=value # comment
UNQUOTED_HASH=abc#def
QUOTED="value" # comment
SINGLE='value' # comment
ENV;

        self::assertSame([
            'UNQUOTED' => 'value',
            'UNQUOTED_HASH' => 'abc#def',
            'QUOTED' => 'value',
            'SINGLE' => 'value',
        ], Dotenv::parse($contents));
    }

    #[Test]
    public function itKeepsLastValueForDuplicateKeys(): void
    {
        self::assertSame(
            ['A' => 'two', 'B' => '2'],
            Dotenv::parse("A=one\nB=1\nA=two\nB=2\n"),
        );
    }

    #[Test]
    public function itInterpolatesPreviouslyParsedValues(): void
    {
        $contents = <<<'ENV'
HOST=localhost
PORT=5432
URL="postgres://${HOST}:$PORT/db"
DSN=postgres://${HOST}:${PORT}/${NAME}
ESCAPED="\${HOST}"
ENV;

        self::assertSame([
            'HOST' => 'localhost',
            'PORT' => '5432',
            'URL' => 'postgres://localhost:5432/db',
            'DSN' => 'postgres://localhost:5432/${NAME}',
            'ESCAPED' => '${HOST}',
        ], Dotenv::parse($contents));
    }

    #[Test]
    public function itKeepsUnknownAndMalformedInterpolationMarkers(): void
    {
        $contents = <<<'ENV'
NAME=world
BARE=$NAME-${NAME}-$5-$-${}-${1BAD}-$UNKNOWN-${UNKNOWN}
BRACES={x}
ENV;

        self::assertSame([
            'NAME' => 'world',
            'BARE' => 'world-world-$5-$-${}-${1BAD}-$UNKNOWN-${UNKNOWN}',
            'BRACES' => '{x}',
        ], Dotenv::parse($contents));
    }

    #[Test]
    public function itDoesNotInterpolateSingleQuotedValues(): void
    {
        self::assertSame(
            ['VAL' => 'x', 'REF' => '$VAL'],
            Dotenv::parse("VAL=x\nREF='\$VAL'\n"),
        );
    }

    #[Test]
    public function itRejectsLinesWithoutEquals(): void
    {
        $this->expectException(ConfigException::class);
        Dotenv::parse("VALID=1\nINVALID LINE\n");
    }

    #[Test]
    public function itRejectsInvalidKeys(): void
    {
        $this->expectException(ConfigException::class);
        Dotenv::parse("1INVALID=value\n");
    }

    #[Test]
    public function itRejectsInvalidKeyCharacters(): void
    {
        $this->expectException(ConfigException::class);
        Dotenv::parse("BAD-KEY=value\n");
    }

    #[Test]
    public function itRejectsUnterminatedQuotes(): void
    {
        $this->expectException(ConfigException::class);
        Dotenv::parse("KEY=\"unterminated\n");
    }

    #[Test]
    public function itRejectsUnterminatedSingleQuotes(): void
    {
        $this->expectException(ConfigException::class);
        Dotenv::parse("KEY='unterminated\n");
    }

    #[Test]
    public function itRejectsContentAfterClosingQuote(): void
    {
        $this->expectException(ConfigException::class);
        Dotenv::parse("KEY=\"value\" trailing\n");
    }

    #[Test]
    public function itParsesFile(): void
    {
        $path = sys_get_temp_dir() . '/renesans-dotenv-' . bin2hex(random_bytes(8)) . '.env';
        file_put_contents($path, "APP_NAME=renesans\nPORT=8080\n");
        $this->temporaryPaths[] = $path;

        self::assertSame(['APP_NAME' => 'renesans', 'PORT' => '8080'], Dotenv::parseFile($path));
    }

    #[Test]
    public function itThrowsWhenParsingMissingFile(): void
    {
        $this->expectException(ConfigException::class);
        Dotenv::parseFile(sys_get_temp_dir() . '/renesans-missing-' . bin2hex(random_bytes(8)) . '.env');
    }
}
