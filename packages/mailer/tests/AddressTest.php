<?php

declare(strict_types=1);

namespace Renesans\Mailer\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Mailer\Address;
use Renesans\Mailer\Exception\InvalidAddressException;

final class AddressTest extends TestCase
{
    #[Test]
    public function plainAddressNormalizesDomainAndFormats(): void
    {
        $address = new Address('  User.Name+tag@Example.COM  ');

        self::assertSame('User.Name+tag@example.com', $address->email);
        self::assertNull($address->name);
        self::assertSame('User.Name+tag@example.com', $address->format());
        self::assertSame($address->format(), $address->toString());
        self::assertSame($address->format(), (string) $address);
    }

    #[Test]
    public function simpleAsciiNameIsNotQuoted(): void
    {
        $address = new Address('john@example.com', 'John Doe');

        self::assertSame('John Doe <john@example.com>', $address->format());
    }

    #[Test]
    public function asciiSpecialNameIsQuotedAndEscaped(): void
    {
        $address = new Address('john@example.com', 'John "Johnny" Doe');

        self::assertSame('"John \\"Johnny\\" Doe" <john@example.com>', $address->format());
    }

    #[Test]
    public function unicodeNameUsesEncodedWordsAndRoundTrips(): void
    {
        $name = 'Иван Иванов';
        $address = new Address('ivan@example.com', $name);
        $formatted = $address->format();

        self::assertStringContainsString('=?UTF-8?B?', $formatted);
        self::assertStringEndsWith(' <ivan@example.com>', $formatted);
        self::assertSame($name, self::decodeEncodedWords($formatted));
    }

    #[Test]
    public function longUnicodeNameSplitsIntoValidEncodedWords(): void
    {
        $name = str_repeat('Привет мир ', 12);
        $address = new Address('long@example.com', trim($name));
        $formatted = $address->format();
        preg_match_all('/=\?UTF-8\?B\?([^?]+)\?=/', $formatted, $matches);

        self::assertGreaterThan(1, count($matches[0]));

        foreach ($matches[0] as $word) {
            self::assertLessThanOrEqual(75, strlen($word));
        }

        self::assertSame(trim($name), self::decodeEncodedWords($formatted));
    }

    #[Test]
    public function emptyNameBecomesNull(): void
    {
        $address = new Address('john@example.com', '   ');

        self::assertNull($address->name);
    }

    #[Test]
    public function fromStringParsesAngleAddress(): void
    {
        $address = Address::fromString('"John Doe" <john@example.com>');

        self::assertSame('john@example.com', $address->email);
        self::assertSame('John Doe', $address->name);
        self::assertSame('John Doe <john@example.com>', $address->format());
    }

    #[Test]
    public function equalsComparesEmailCaseInsensitivelyAndNameStrictly(): void
    {
        $first = new Address('John@Example.com', 'John');
        $same = new Address('john@example.com', 'John');
        $differentName = new Address('john@example.com', 'Johnny');
        $differentEmail = new Address('jane@example.com', 'John');

        self::assertTrue($first->equals($same));
        self::assertFalse($first->equals($differentName));
        self::assertFalse($first->equals($differentEmail));
    }

    #[Test]
    public function rejectsInvalidEmails(): void
    {
        $invalid = [
            '',
            '   ',
            'not-an-email',
            'user@',
            '@example.com',
            'user@localhost',
            "user\r\n@example.com",
            "user\n@example.com",
            "user@example.com\r\nBcc: evil@example.com",
            'user,name@example.com',
            'user<name@example.com',
            'user>name@example.com',
            'user name@example.com',
            "user\x00@example.com",
            "user\t@example.com",
        ];

        foreach ($invalid as $email) {
            try {
                new Address($email);
                self::fail('Expected InvalidAddressException for: ' . $email);
            } catch (InvalidAddressException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function rejectsForbiddenCharactersInName(): void
    {
        $invalidNames = [
            "John\r\nBcc: evil@example.com",
            "John\nDoe",
            "Doe, John",
            'John <evil>',
            "John\x00Doe",
            "John\x1FDoe",
        ];

        foreach ($invalidNames as $name) {
            try {
                new Address('john@example.com', $name);
                self::fail('Expected InvalidAddressException for name with forbidden characters');
            } catch (InvalidAddressException) {
                self::addToAssertionCount(1);
            }
        }
    }

    private static function decodeEncodedWords(string $value): string
    {
        preg_match_all('/=\?UTF-8\?B\?([^?]+)\?=/', $value, $matches);
        $decoded = '';

        foreach ($matches[1] as $encoded) {
            $decoded .= base64_decode($encoded, true);
        }

        return $decoded;
    }
}
