<?php

declare(strict_types=1);

namespace Renesans\Console;

use InvalidArgumentException;
use Renesans\Console\Exception\ConsoleException;

final class Output
{
    public const VERBOSITY_QUIET = 0;

    public const VERBOSITY_NORMAL = 1;

    public const VERBOSITY_VERBOSE = 2;

    public const VERBOSITY_VERY_VERBOSE = 3;

    public const VERBOSITY_DEBUG = 4;

    private const RESET = "\033[0m";

    /** @var array<string, string> */
    private const NAMED_TAGS = [
        'info' => "\033[32m",
        'comment' => "\033[33m",
        'question' => "\033[36m",
        'error' => "\033[37;41m",
    ];

    /** @var array<string, string> */
    private const FOREGROUND_COLORS = [
        'black' => '30',
        'red' => '31',
        'green' => '32',
        'yellow' => '33',
        'blue' => '34',
        'magenta' => '35',
        'cyan' => '36',
        'white' => '37',
    ];

    /** @var array<string, string> */
    private const BACKGROUND_COLORS = [
        'black' => '40',
        'red' => '41',
        'green' => '42',
        'yellow' => '43',
        'blue' => '44',
        'magenta' => '45',
        'cyan' => '46',
        'white' => '47',
    ];

    /** @var array<string, string> */
    private const OPTIONS = [
        'bold' => "\033[1m",
        'underscore' => "\033[4m",
    ];

    /** @var resource */
    private mixed $stdout;

    /** @var resource */
    private mixed $stderr;

    private bool $decorated;

    private bool $quiet = false;

    private int $verbosity = self::VERBOSITY_NORMAL;

    public function __construct(mixed $stdout = null, mixed $stderr = null, ?bool $decorated = null)
    {
        $stdout ??= \STDOUT;
        $stderr ??= \STDERR;

        self::validateStream($stdout, 'stdout');
        self::validateStream($stderr, 'stderr');

        $this->stdout = $stdout;
        $this->stderr = $stderr;
        $this->decorated = $decorated ?? self::detectDecorated($stdout);
    }

    public function setDecorated(bool $decorated): void
    {
        $this->decorated = $decorated;
    }

    public function isDecorated(): bool
    {
        return $this->decorated;
    }

    public function setQuiet(bool $quiet): void
    {
        $this->quiet = $quiet;

        if ($quiet) {
            $this->verbosity = self::VERBOSITY_QUIET;
        } elseif ($this->verbosity === self::VERBOSITY_QUIET) {
            $this->verbosity = self::VERBOSITY_NORMAL;
        }
    }

    public function isQuiet(): bool
    {
        return $this->quiet || $this->verbosity === self::VERBOSITY_QUIET;
    }

    public function setVerbosity(int $verbosity): void
    {
        if ($verbosity < self::VERBOSITY_QUIET || $verbosity > self::VERBOSITY_DEBUG) {
            throw new InvalidArgumentException(sprintf('Invalid verbosity level %d', $verbosity));
        }

        $this->verbosity = $verbosity;
        $this->quiet = $verbosity === self::VERBOSITY_QUIET;
    }

    public function getVerbosity(): int
    {
        return $this->verbosity;
    }

    public function write(string $message): void
    {
        if ($this->isQuiet()) {
            return;
        }

        $this->writeTo($this->stdout, $this->formatMessage($message, $this->decorated), 'stdout');
    }

    public function writeln(string $message = ''): void
    {
        $this->write($message . \PHP_EOL);
    }

    public function writeError(string $message): void
    {
        $decorated = $this->decorated && !$this->isQuiet();

        $this->writeTo($this->stderr, $this->formatMessage($message, $decorated), 'stderr');
    }

    public function writelnError(string $message = ''): void
    {
        $this->writeError($message . \PHP_EOL);
    }

    public function formatTags(string $text): string
    {
        return $this->renderTags($text, true);
    }

    public function stripTags(string $text): string
    {
        return $this->renderTags($text, false);
    }

    private function formatMessage(string $message, bool $decorated): string
    {
        return $this->renderTags($message, $decorated);
    }

    private function renderTags(string $text, bool $decorated): string
    {
        if (!str_contains($text, '<')) {
            return $text;
        }

        $length = strlen($text);
        $result = '';
        /** @var list<array{tag: string, code: string}> $stack */
        $stack = [];

        for ($i = 0; $i < $length; $i++) {
            $char = $text[$i];

            if ($char === '\\' && $i + 1 < $length && $text[$i + 1] === '<') {
                $result .= '<';
                $i++;
                continue;
            }

            if ($char !== '<') {
                $result .= $char;
                continue;
            }

            $closePosition = strpos($text, '>', $i + 1);

            if ($closePosition === false) {
                $result .= $char;
                continue;
            }

            $rawTag = substr($text, $i + 1, $closePosition - $i - 1);

            if ($rawTag === '' || str_contains($rawTag, '<')) {
                $result .= $char;

                if ($rawTag === '') {
                    $i = $closePosition;
                }

                continue;
            }

            $tag = strtolower(trim($rawTag));

            if (str_starts_with($tag, '/')) {
                $closingName = substr($tag, 1);

                if ($closingName !== '' && $closingName !== '/') {
                    if ($stack === [] || $stack[count($stack) - 1]['tag'] !== $closingName) {
                        $result .= '<' . $rawTag . '>';
                        $i = $closePosition;
                        continue;
                    }
                }

                if ($stack === []) {
                    $result .= '<' . $rawTag . '>';
                    $i = $closePosition;
                    continue;
                }

                array_pop($stack);
                $i = $closePosition;

                if ($decorated) {
                    $result .= self::RESET;

                    foreach ($stack as $entry) {
                        $result .= $entry['code'];
                    }
                }

                continue;
            }

            $code = self::tagCode($tag);

            if ($code === null) {
                $result .= '<' . $rawTag . '>';
                $i = $closePosition;
                continue;
            }

            $i = $closePosition;

            if ($decorated) {
                $result .= $code;
            }

            $stack[] = ['tag' => $tag, 'code' => $code];
        }

        if ($decorated && $stack !== []) {
            $result .= self::RESET;
        }

        return $result;
    }

    private static function tagCode(string $tag): ?string
    {
        if (isset(self::NAMED_TAGS[$tag])) {
            return self::NAMED_TAGS[$tag];
        }

        if (str_starts_with($tag, 'fg=')) {
            $color = substr($tag, 3);
            $code = self::FOREGROUND_COLORS[$color] ?? null;

            return $code === null ? null : "\033[" . $code . 'm';
        }

        if (str_starts_with($tag, 'bg=')) {
            $color = substr($tag, 3);
            $code = self::BACKGROUND_COLORS[$color] ?? null;

            return $code === null ? null : "\033[" . $code . 'm';
        }

        if (str_starts_with($tag, 'options=')) {
            $option = substr($tag, 8);
            $code = self::OPTIONS[$option] ?? null;

            return $code === null ? null : $code;
        }

        return null;
    }

    private static function detectDecorated(mixed $stdout): bool
    {
        $noColor = getenv('NO_COLOR');

        if (is_string($noColor) && $noColor !== '') {
            return false;
        }

        $term = getenv('TERM');

        if (is_string($term) && strtolower($term) === 'dumb') {
            return false;
        }

        return is_resource($stdout) && stream_isatty($stdout);
    }

    /**
     * @param resource $stream
     */
    private function writeTo(mixed $stream, string $message, string $name): void
    {
        $written = fwrite($stream, $message);

        if ($written === false) {
            throw new ConsoleException(sprintf('Unable to write to %s stream', $name));
        }
    }

    private static function validateStream(mixed $stream, string $name): void
    {
        if (!is_resource($stream) || get_resource_type($stream) !== 'stream') {
            throw new InvalidArgumentException(sprintf('The %s stream must be a valid resource', $name));
        }
    }
}
