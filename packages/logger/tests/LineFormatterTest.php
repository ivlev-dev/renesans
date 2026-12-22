<?php

declare(strict_types=1);

namespace Renesans\Logger\Tests;

require_once __DIR__ . '/Fixtures/Fixtures.php';

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Logger\LineFormatter;
use Renesans\Logger\LogRecord;
use Renesans\Logger\Tests\Fixtures\JsonValue;
use Renesans\Logger\Tests\Fixtures\RecursiveValue;
use Renesans\Logger\Tests\Fixtures\StringableValue;
use RuntimeException;

final class LineFormatterTest extends TestCase
{
    /**
     * @param array<string, mixed> $context
     */
    private function record(
        string $message = 'hello',
        array $context = [],
        string $level = 'info',
        string $channel = 'app',
    ): LogRecord {
        return new LogRecord(
            $channel,
            $level,
            $message,
            $context,
            new DateTimeImmutable('2026-01-02 03:04:05'),
        );
    }

    #[Test]
    public function itFormatsDefaultLine(): void
    {
        $formatter = new LineFormatter();

        self::assertSame(
            '[2026-01-02 03:04:05] app.INFO: hello',
            $formatter->format($this->record()),
        );
        self::assertSame(LineFormatter::DEFAULT_FORMAT, $formatter->getFormat());
    }

    #[Test]
    public function itReplacesAllPlaceholdersAndEncodesContext(): void
    {
        $formatter = new LineFormatter('{timestamp}|{channel}|{level}|{message}|{context}|{context}');
        $record = $this->record('msg', [
            'user' => 'ivan',
            'path' => '/a/b',
            'note' => 'привет',
            'nested' => ['ok' => true, 'n' => 1],
        ], 'warning', 'main');

        self::assertSame(
            '2026-01-02 03:04:05|main|WARNING|msg|'
            . '{"user":"ivan","path":"/a/b","note":"привет","nested":{"ok":true,"n":1}}|'
            . '{"user":"ivan","path":"/a/b","note":"привет","nested":{"ok":true,"n":1}}',
            $formatter->format($record),
        );
    }

    #[Test]
    public function itRendersEmptyContextAsEmptyString(): void
    {
        $formatter = new LineFormatter('{message}{context}');
        $record = $this->record('hello');

        self::assertSame('hello', $formatter->format($record));
    }

    #[Test]
    public function itNormalizesThrowableInContext(): void
    {
        $formatter = new LineFormatter('{context}');
        $record = $this->record('', ['error' => new RuntimeException('boom')]);

        self::assertSame(
            '{"error":{"class":"RuntimeException","message":"boom"}}',
            $formatter->format($record),
        );
    }

    #[Test]
    public function itRecursivelyNormalizesObjectsAndGuardsRecursion(): void
    {
        $recursive = new RecursiveValue();
        $recursive->self = $recursive;
        $formatter = new LineFormatter('{context}');
        $record = $this->record('', [
            'obj' => $recursive,
            'json' => new JsonValue(['a' => 1, 'list' => [1, 2]]),
            'str' => new StringableValue('value'),
        ]);

        $decoded = json_decode($formatter->format($record), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame([
            'obj' => ['self' => '[recursion]', 'name' => 'root'],
            'json' => ['a' => 1, 'list' => [1, 2]],
            'str' => 'value',
        ], $decoded);
    }

    #[Test]
    public function itMasksSensitiveContextValuesInFormatter(): void
    {
        $formatter = new LineFormatter('{context}');
        $record = $this->record('', [
            'user' => 'alice',
            'password' => 'hunter2',
            'nested' => ['Authorization' => 'Bearer abc', 'token' => 't', 'ok' => true],
        ]);

        $encoded = $formatter->format($record);
        $decoded = json_decode($encoded, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('[REDACTED]', $decoded['password']);
        self::assertSame('[REDACTED]', $decoded['nested']['Authorization']);
        self::assertSame('[REDACTED]', $decoded['nested']['token']);
        self::assertTrue($decoded['nested']['ok']);
        self::assertStringNotContainsString('hunter2', $encoded);
        self::assertStringNotContainsString('Bearer abc', $encoded);
    }

    #[Test]
    public function itEscapesLineBreaksAndControlCharactersInMessageAndChannel(): void
    {
        $formatter = new LineFormatter('[{timestamp}] {channel}.{level}: {message} {context}');
        $record = $this->record(
            "first\nsecond\r\nthird\x1b[31m\x00",
            ['note' => "context\nline"],
            'info',
            "bad\nchannel",
        );

        $formatted = $formatter->format($record);

        self::assertStringNotContainsString("\n", $formatted);
        self::assertStringNotContainsString("\r", $formatted);
        self::assertStringNotContainsString("\x1b", $formatted);
        self::assertStringNotContainsString("\x00", $formatted);
        self::assertStringContainsString(
            'bad\nchannel.INFO: first\nsecond\r\nthird\x1B[31m\x00',
            $formatted,
        );
        self::assertStringContainsString('{"note":"context\nline"}', $formatted);

        $default = new LineFormatter();
        $defaultLine = $default->format($this->record("a\nb\r", channel: "c\nd"));
        self::assertStringNotContainsString("\n", $defaultLine);
        self::assertStringNotContainsString("\r", $defaultLine);
        self::assertSame('[2026-01-02 03:04:05] c\nd.INFO: a\nb\r', $defaultLine);
    }

    #[Test]
    public function itKeepsUnknownPlaceholdersAndSupportsCustomFormat(): void
    {
        $formatter = new LineFormatter('{unknown} {message} {level}');
        $record = $this->record('hi', [], 'error');

        self::assertSame('{unknown} hi ERROR', $formatter->format($record));
        self::assertSame('{unknown} {message} {level}', $formatter->getFormat());
    }
}
