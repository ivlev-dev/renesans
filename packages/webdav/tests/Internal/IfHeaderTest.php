<?php

declare(strict_types=1);

namespace Renesans\WebDav\Tests\Internal;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\WebDav\Exceptions\BadRequestException;
use Renesans\WebDav\Internal\IfHeader;

final class IfHeaderTest extends TestCase
{
    #[Test]
    public function parseUntaggedSingleToken(): void
    {
        $header = IfHeader::parse('(<opaquelocktoken:abc>)');

        $this->assertFalse($header->isEmpty());
        $this->assertSame(['opaquelocktoken:abc'], $header->positiveTokens());
    }

    #[Test]
    public function positiveTokensAreUniqueAndSkipNegated(): void
    {
        $header = IfHeader::parse(
            '(<opaquelocktoken:a> Not <opaquelocktoken:b>) (Not <opaquelocktoken:c> <opaquelocktoken:a>)',
        );

        $this->assertSame(['opaquelocktoken:a'], $header->positiveTokens());
    }

    #[Test]
    public function positiveTokensAreCaseSensitiveAndOrdered(): void
    {
        $header = IfHeader::parse('(<opaquelocktoken:z> <opaquelocktoken:a> <opaquelocktoken:z>)');

        $this->assertSame(['opaquelocktoken:z', 'opaquelocktoken:a'], $header->positiveTokens());
    }

    #[Test]
    public function parseRejectsEmptyHeader(): void
    {
        $this->expectException(BadRequestException::class);
        IfHeader::parse('');
    }

    #[Test]
    public function parseRejectsWhitespaceOnlyHeader(): void
    {
        $this->expectException(BadRequestException::class);
        IfHeader::parse("  \t\r\n ");
    }

    #[Test]
    public function parseRejectsEmptyList(): void
    {
        $this->expectException(BadRequestException::class);
        IfHeader::parse('()');
    }

    #[Test]
    public function parseRejectsEmptyListWithSpaces(): void
    {
        $this->expectException(BadRequestException::class);
        IfHeader::parse('(   )');
    }

    #[Test]
    public function parseRejectsUnterminatedList(): void
    {
        $this->expectException(BadRequestException::class);
        IfHeader::parse('(<opaquelocktoken:abc>');
    }

    #[Test]
    public function parseRejectsUnterminatedToken(): void
    {
        $this->expectException(BadRequestException::class);
        IfHeader::parse('(<opaquelocktoken:abc)');
    }

    #[Test]
    public function parseRejectsEmptyToken(): void
    {
        $this->expectException(BadRequestException::class);
        IfHeader::parse('(<>)');
    }

    #[Test]
    public function parseRejectsGarbage(): void
    {
        $this->expectException(BadRequestException::class);
        IfHeader::parse('garbage');
    }

    #[Test]
    public function parseRejectsLoneNot(): void
    {
        $this->expectException(BadRequestException::class);
        IfHeader::parse('(Not)');
    }

    #[Test]
    public function parseRejectsInvalidEtag(): void
    {
        $this->expectException(BadRequestException::class);
        IfHeader::parse('([abc])');
    }

    #[Test]
    public function parseRejectsUnterminatedEtag(): void
    {
        $this->expectException(BadRequestException::class);
        IfHeader::parse('(["abc")');
    }

    #[Test]
    public function parseRejectsTagWithoutList(): void
    {
        $this->expectException(BadRequestException::class);
        IfHeader::parse('<http://example.com/a>');
    }

    #[Test]
    public function parseRejectsMixedTaggedAndUntagged(): void
    {
        $this->expectException(BadRequestException::class);
        IfHeader::parse('(<opaquelocktoken:a>) <http://example.com/a> (<opaquelocktoken:b>)');
    }

    #[Test]
    public function parseAcceptsWeakEtagAndMultipleConditionsWithoutSpaces(): void
    {
        $header = IfHeader::parse('(<opaquelocktoken:a>["etag1"]Not[W/"etag2"])');

        $this->assertSame(['opaquelocktoken:a'], $header->positiveTokens());
    }

    #[Test]
    public function parseHandlesEscapedQuotesAndBracketsInsideEtag(): void
    {
        $header = IfHeader::parse('(["a\\"b]c"])');

        $result = $header->evaluate(
            '/file',
            static fn (string $token): bool => true,
            static fn (): string => '"a\\"b]c"',
        );

        $this->assertTrue($result);
    }

    #[Test]
    public function parseHandlesCaseInsensitiveNot(): void
    {
        $header = IfHeader::parse('(not <opaquelocktoken:a>)');

        $this->assertSame([], $header->positiveTokens());
        $this->assertTrue($header->evaluate(
            '/file',
            static fn (string $token): bool => false,
            static fn (): ?string => null,
        ));
    }

    #[Test]
    public function evaluateUntaggedTrueWhenTokenValid(): void
    {
        $header = IfHeader::parse('(<opaquelocktoken:abc>)');

        $this->assertTrue($header->evaluate(
            '/file',
            static fn (string $token): bool => $token === 'opaquelocktoken:abc',
            static fn (): ?string => null,
        ));
    }

    #[Test]
    public function evaluateUntaggedFalseWhenTokenInvalid(): void
    {
        $header = IfHeader::parse('(<opaquelocktoken:abc>)');

        $this->assertFalse($header->evaluate(
            '/file',
            static fn (string $token): bool => false,
            static fn (): ?string => null,
        ));
    }

    #[Test]
    public function evaluateUntaggedCanBeDisabled(): void
    {
        $header = IfHeader::parse('(<opaquelocktoken:abc>)');

        $this->assertNull($header->evaluate(
            '/file',
            static fn (string $token): bool => true,
            static fn (): ?string => null,
            false,
        ));
    }

    #[Test]
    public function evaluateNotInvertsTokenCondition(): void
    {
        $header = IfHeader::parse('(Not <opaquelocktoken:abc>)');

        $this->assertTrue($header->evaluate(
            '/file',
            static fn (string $token): bool => false,
            static fn (): ?string => null,
        ));
        $this->assertFalse($header->evaluate(
            '/file',
            static fn (string $token): bool => true,
            static fn (): ?string => null,
        ));
    }

    #[Test]
    public function evaluateEtagExactMatch(): void
    {
        $header = IfHeader::parse('(["abc"])');

        $this->assertTrue($header->evaluate(
            '/file',
            static fn (string $token): bool => false,
            static fn (): string => '"abc"',
        ));
        $this->assertFalse($header->evaluate(
            '/file',
            static fn (string $token): bool => false,
            static fn (): string => '"other"',
        ));
        $this->assertFalse($header->evaluate(
            '/file',
            static fn (string $token): bool => false,
            static fn (): ?string => null,
        ));
    }

    #[Test]
    public function evaluateWeakEtagMatchesWeakOnly(): void
    {
        $header = IfHeader::parse('([W/"abc"])');

        $this->assertTrue($header->evaluate(
            '/file',
            static fn (string $token): bool => false,
            static fn (): string => 'W/"abc"',
        ));
        $this->assertFalse($header->evaluate(
            '/file',
            static fn (string $token): bool => false,
            static fn (): string => '"abc"',
        ));
    }

    #[Test]
    public function evaluateAndWithinListOrBetweenLists(): void
    {
        $header = IfHeader::parse(
            '(<opaquelocktoken:a> ["e1"]) (Not <opaquelocktoken:b> ["e2"])',
        );

        $this->assertTrue($header->evaluate(
            '/file',
            static fn (string $token): bool => $token === 'opaquelocktoken:a',
            static fn (): string => '"e1"',
        ));
        $this->assertFalse($header->evaluate(
            '/file',
            static fn (string $token): bool => $token === 'opaquelocktoken:b',
            static fn (): string => '"e2"',
        ));
        $this->assertTrue($header->evaluate(
            '/file',
            static fn (string $token): bool => false,
            static fn (): string => '"e2"',
        ));
    }

    #[Test]
    public function evaluateTaggedListMatchesResourcePath(): void
    {
        $header = IfHeader::parse(
            '<http://example.com/docs/a%20b.txt?x=1> (<opaquelocktoken:tagged>)',
        );

        $calls = 0;
        $validator = static function (string $token) use (&$calls): bool {
            $calls++;

            return $token === 'opaquelocktoken:tagged';
        };

        $this->assertTrue($header->evaluate('/docs/a b.txt', $validator, static fn (): ?string => null));
        $this->assertSame(1, $calls);
    }

    #[Test]
    public function evaluateTaggedListNonMatchingPathReturnsNull(): void
    {
        $header = IfHeader::parse(
            '<http://example.com/other> (<opaquelocktoken:tagged>)',
        );

        $this->assertNull($header->evaluate(
            '/docs/file.txt',
            static fn (string $token): bool => true,
            static fn (): ?string => null,
        ));
    }

    #[Test]
    public function evaluateIgnoresUntaggedWhenDisabled(): void
    {
        $header = IfHeader::parse('(<opaquelocktoken:untagged>)');

        $this->assertNull($header->evaluate(
            '/docs/file.txt',
            static fn (string $token): bool => true,
            static fn (): ?string => null,
            false,
        ));
    }

    #[Test]
    public function evaluateMultipleTaggedListsForSameResourceAreOred(): void
    {
        $header = IfHeader::parse(
            '<http://example.com/a> (["e1"]) (["e2"])',
        );

        $this->assertTrue($header->evaluate(
            '/a',
            static fn (string $token): bool => false,
            static fn (): string => '"e2"',
        ));
        $this->assertFalse($header->evaluate(
            '/a',
            static fn (string $token): bool => false,
            static fn (): string => '"e3"',
        ));
    }

    #[Test]
    public function evaluateTaggedListsForDifferentResourcesAreSeparate(): void
    {
        $header = IfHeader::parse(
            '<http://example.com/a> (<opaquelocktoken:a>) <http://example.com/b> (<opaquelocktoken:b>)',
        );

        $this->assertTrue($header->evaluate(
            '/b',
            static fn (string $token): bool => $token === 'opaquelocktoken:b',
            static fn (): ?string => null,
        ));
        $this->assertFalse($header->evaluate(
            '/b',
            static fn (string $token): bool => $token === 'opaquelocktoken:a',
            static fn (): ?string => null,
        ));
        $this->assertNull($header->evaluate(
            '/c',
            static fn (string $token): bool => true,
            static fn (): ?string => null,
        ));
    }

    #[Test]
    public function evaluateTagWithPathOnlyUri(): void
    {
        $header = IfHeader::parse('</docs/a> (<opaquelocktoken:x>)');

        $this->assertTrue($header->evaluate(
            '/docs/a',
            static fn (string $token): bool => $token === 'opaquelocktoken:x',
            static fn (): ?string => null,
        ));
    }

    #[Test]
    public function evaluateTagWithDotSegmentsIsNormalizedOrRejected(): void
    {
        $header = IfHeader::parse('<http://example.com/docs/../secret> (<opaquelocktoken:x>)');

        $this->assertNull($header->evaluate(
            '/secret',
            static fn (string $token): bool => true,
            static fn (): ?string => null,
        ));
    }
}
