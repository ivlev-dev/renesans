<?php

declare(strict_types=1);

namespace Renesans\Security\Tests;

use PHPUnit\Framework\TestCase;
use Renesans\Cookie\CookieException;
use Renesans\Cookie\CookieParser;
use Renesans\Http\Message\ServerRequest;
use Renesans\Http\Message\Uri;
use Renesans\Jwt\Base64Url;
use Renesans\Jwt\Exception\InvalidTokenException;
use Renesans\Security\ContentSecurityPolicy;
use Renesans\Security\ForwardedHeader;
use Renesans\Security\ForwardedHeaderException;
use Renesans\Security\InvalidSecurityHeaderException;
use Renesans\Security\PermissionsPolicy;
use Renesans\WebAuthn\CborDecoder;
use Renesans\WebAuthn\CborException;
use Renesans\WebAuthn\CoseKey;
use Renesans\WebAuthn\WebAuthnException;
use RuntimeException;
use Throwable;

final class FuzzConformanceTest extends TestCase
{
    /**
     * @param callable(string): mixed $parser
     * @param list<string> $corpus
     * @param list<class-string<Throwable>> $allowed
     */
    private function runFuzz(
        string $name,
        callable $parser,
        array $corpus,
        int $iterations,
        int $seed,
        array $allowed,
    ): void {
        $errors = [];
        $rng = new FuzzRng($seed);
        $memoryBefore = memory_get_usage(true);
        $startedAt = microtime(true);

        set_error_handler(static function (int $severity, string $message, string $file, int $line) use (&$errors): bool {
            $errors[] = sprintf('[%d] %s in %s:%d', $severity, $message, $file, $line);

            return true;
        });

        try {
            foreach ($corpus as $boundaryInput) {
                $this->executeParser($name, $parser, $boundaryInput, $allowed);
                $this->assertNoPhpErrors($name, $boundaryInput, $errors);
            }

            $mutableCorpus = array_values(array_filter(
                $corpus,
                static fn (string $item): bool => strlen($item) <= 1024,
            ));

            if ($mutableCorpus === []) {
                $mutableCorpus = [''];
            }

            for ($iteration = 0; $iteration < $iterations; $iteration++) {
                $base = $mutableCorpus[$rng->nextInt(0, count($mutableCorpus) - 1)];
                $input = $rng->mutate($base, $mutableCorpus);
                $this->executeParser($name, $parser, $input, $allowed);
                $this->assertNoPhpErrors($name, $input, $errors);
            }
        } finally {
            restore_error_handler();
        }

        if ($errors !== []) {
            throw new RuntimeException('PHP warnings were emitted in ' . $name . ': ' . implode('; ', array_slice($errors, 0, 5)));
        }

        $elapsed = microtime(true) - $startedAt;
        $memoryDelta = memory_get_usage(true) - $memoryBefore;

        self::assertLessThan(5.0, $elapsed, $name . ' fuzz took too long: ' . $elapsed . 's');
        self::assertLessThan(32 * 1024 * 1024, $memoryDelta, $name . ' fuzz used too much memory');
    }

    /**
     * @param callable(string): mixed $parser
     * @param list<class-string<Throwable>> $allowed
     */
    private function executeParser(string $name, callable $parser, string $input, array $allowed): void
    {
        try {
            $parser($input);
        } catch (Throwable $throwable) {
            foreach ($allowed as $class) {
                if ($throwable instanceof $class) {
                    return;
                }
            }

            throw new RuntimeException(
                sprintf(
                    'Unexpected %s in %s fuzz on input %s: %s',
                    $throwable::class,
                    $name,
                    bin2hex(substr($input, 0, 96)),
                    $throwable->getMessage(),
                ),
                0,
                $throwable,
            );
        }
    }

    /**
     * @param list<string> $errors
     */
    private function assertNoPhpErrors(string $name, string $input, array $errors): void
    {
        if ($errors !== []) {
            throw new RuntimeException(
                sprintf(
                    'PHP error in %s fuzz on input %s: %s',
                    $name,
                    bin2hex(substr($input, 0, 96)),
                    implode('; ', array_slice($errors, 0, 5)),
                ),
            );
        }
    }

    public function testFuzzCookieParser(): void
    {
        $parser = new CookieParser();
        $corpus = [
            '',
            'a=b',
            'a=b; c=d',
            'session=abc%20def',
            'quoted="hello world"',
            'bad name=1',
            'a="unterminated',
            'a=1; Expires=Wed, 02 Jan 2030 03:04:05 GMT; Max-Age=3600; Path=/; Domain=.Example.COM; Secure; HttpOnly; SameSite=None; Partitioned',
            'a=b; Expires=invalid date; Max-Age=999999999999999999999; Path=/x; Domain=...; SameSite=weird',
            'a=b; Max-Age=-1; Expires=Thu, 01 Jan 1970 00:00:00 GMT',
            '__Host-x=y; Path=/; Secure; Partitioned',
            str_repeat('a=b; ', 64),
            str_repeat('a', 70000),
            'a=%FF%00%ZZ%',
        ];

        $this->runFuzz(
            'CookieParser',
            static function (string $input) use ($parser): void {
                $parser->parseCookieHeader($input);
                $parser->parseSetCookieHeader($input);
            },
            $corpus,
            4000,
            0xC00C1E,
            [CookieException::class, \ValueError::class],
        );
    }

    public function testFuzzUri(): void
    {
        $corpus = [
            '',
            '/',
            'https://example.com:8443/path?query=1#frag',
            'http://user:pass@[2001:db8::1]:8080/a%20b?x=%ZZ',
            'mailto:user@example.com',
            '//example.com/path',
            'http://example.com:99999/',
            'http://[::1',
            'a:b:c',
            "http://example.com/\x00",
            'https://example.com/?a[]=1&b=2',
            '//@',
            'https://example.com/%FF%',
            str_repeat('../', 64),
            str_repeat('a', 70000),
        ];

        $this->runFuzz(
            'Uri',
            static function (string $input): void {
                $uri = new Uri($input);
                (string) $uri;
                $parts = [
                    $uri->getScheme(),
                    $uri->getHost(),
                    $uri->getPort(),
                    $uri->getPath(),
                    $uri->getQuery(),
                    $uri->getFragment(),
                    $uri->getUserInfo(),
                    $uri->getAuthority(),
                ];
                self::assertCount(8, $parts);
            },
            $corpus,
            4000,
            0x0A11C0DE,
            [\InvalidArgumentException::class],
        );
    }

    public function testFuzzCborDecoderAndCoseKey(): void
    {
        $decoder = new CborDecoder();
        $corpus = [
            '',
            "\x00",
            "\x01",
            "\x18\xff",
            "\x20",
            "\x40",
            "\x60",
            "\x80",
            "\xa0",
            "\x9f\xff",
            "\xbf\xff",
            "\xc0\x00",
            "\xf8\xff",
            "\xfa\x7f\xc0\x00\x00",
            "\xfb\x7f\xf0\x00\x00\x00\x00\x00\x00",
            "\x5f\x41\x01\xff",
            "\x7f\x61a\xff",
            "\x84\x01\x02\x03\x04",
            "\xa2\x01\x02\x03\x04",
            str_repeat("\x81", 70) . "\x00",
            "\x59\xff\xff" . str_repeat('a', 100),
            str_repeat('a', 70000),
        ];

        $this->runFuzz(
            'CborDecoder',
            static function (string $input) use ($decoder): void {
                $decoder->decode($input);
            },
            $corpus,
            4000,
            0xC0B0,
            [CborException::class],
        );

        $this->runFuzz(
            'CoseKey',
            static function (string $input): void {
                CoseKey::fromCbor($input);
            },
            $corpus,
            1000,
            0xC05E,
            [WebAuthnException::class],
        );
    }

    public function testFuzzBase64Url(): void
    {
        $corpus = [
            '',
            'A',
            'AA',
            'AAA',
            'AAAA',
            'abc-_',
            'abc+/',
            '====',
            'a b',
            "\x00",
            'SGVsbG8',
            'SGVsbG8=',
            str_repeat('A', 100),
            str_repeat('A', 70000),
        ];

        $this->runFuzz(
            'Base64Url',
            static function (string $input): void {
                Base64Url::decode($input);
            },
            $corpus,
            3000,
            0xB64,
            [InvalidTokenException::class],
        );
    }

    public function testFuzzSecurityParsers(): void
    {
        $forwardedCorpus = [
            '',
            'for=192.0.2.60;proto=https;host=example.com;by=203.0.113.43',
            'for=192.0.2.43, for="[2001:db8:cafe::17]:4711";proto=HTTPS;host="example.org:8443"',
            'for="192.0.2.1:8080";by="203.0.113.2";ext="a,b;c\"d\\e"',
            'for=unknown;by=_hidden',
            'for=2001:db8::1',
            'for=[::1]',
            'for=bad;proto=;host="',
            "for=192.0.2.1\r\nX-Evil: 1",
            str_repeat('for=192.0.2.1;', 100),
            str_repeat('a', 70000),
        ];

        $this->runFuzz(
            'ForwardedHeader',
            static function (string $input): void {
                ForwardedHeader::parse($input);
                ForwardedHeader::tryParse($input);
            },
            $forwardedCorpus,
            4000,
            0xF04A4D,
            [ForwardedHeaderException::class],
        );

        $cspCorpus = [
            '',
            "default-src 'self'; script-src 'self' 'nonce-abc123' https://cdn.example.com; upgrade-insecure-requests",
            "default-src 'none'; img-src data: https:; report-uri /csp-report; sandbox allow-scripts",
            "script-src 'sha256-" . base64_encode(hash('sha256', 'x', true)) . "'",
            "default-src 'self'; bad_name 'self'",
            "default-src 'self'\r\nX-Evil: 1",
            "default-src 'unterminated",
            'a' . str_repeat(' ', 10) . str_repeat('b', 300),
            str_repeat('a', 70000),
        ];

        $this->runFuzz(
            'ContentSecurityPolicy',
            static function (string $input): void {
                ContentSecurityPolicy::fromString($input);
            },
            $cspCorpus,
            3500,
            0xC5F,
            [InvalidSecurityHeaderException::class],
        );

        $permissionsCorpus = [
            '',
            'camera=(), geolocation=(self "https://example.com"), fullscreen=*',
            'microphone=(self), payment=(*)',
            'camera=()',
            'camera=(',
            'camera=(self "unterminated)',
            'camera=self)',
            'camera',
            "camera=()\r\nX-Evil: 1",
            'camera=();;',
            str_repeat('camera=(), ', 100),
            str_repeat('a', 70000),
        ];

        $this->runFuzz(
            'PermissionsPolicy',
            static function (string $input): void {
                PermissionsPolicy::fromString($input);
            },
            $permissionsCorpus,
            3500,
            0x9E4,
            [InvalidSecurityHeaderException::class],
        );

        $messageCorpus = [
            '',
            'GET',
            'https://example.com/path',
            '/relative?x=1',
            "bad\r\nheader",
            "value\0",
            'X-Test',
            'host',
            'a' . str_repeat('b', 300),
            str_repeat('a', 70000),
        ];

        $this->runFuzz(
            'HttpMessage',
            static function (string $input): void {
                $request = new ServerRequest('GET', '/', ['X-' . $input => $input], null, '1.1', ['REMOTE_ADDR' => $input]);
                $request->getHeaderLine('X-' . $input);
                (string) $request->getBody();
            },
            $messageCorpus,
            2000,
            0x4D56,
            [\InvalidArgumentException::class],
        );
    }
}
