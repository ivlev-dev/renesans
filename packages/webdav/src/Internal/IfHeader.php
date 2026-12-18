<?php

declare(strict_types=1);

namespace Renesans\WebDav\Internal;

use Renesans\WebDav\Exceptions\BadRequestException;
use Renesans\WebDav\PathNormalizer;
use Throwable;

final class IfHeader
{
    /**
     * @param list<IfList> $lists
     */
    private function __construct(
        private readonly array $lists,
    ) {
    }

    public static function parse(string $header): self
    {
        $header = \trim($header);

        if ($header === '') {
            throw new BadRequestException('If header must not be empty');
        }

        $length = \strlen($header);
        $position = 0;
        $lists = [];
        $hasUntagged = false;
        $hasTagged = false;

        while (true) {
            self::skipWhitespace($header, $position, $length);

            if ($position >= $length) {
                break;
            }

            $char = $header[$position];

            if ($char === '(') {
                if ($hasTagged) {
                    throw new BadRequestException('If header must not mix tagged and untagged lists');
                }

                $hasUntagged = true;
                $conditions = self::parseList($header, $position, $length);
                $lists[] = new IfList($conditions, null);

                continue;
            }

            if ($char === '<') {
                if ($hasUntagged) {
                    throw new BadRequestException('If header must not mix tagged and untagged lists');
                }

                $hasTagged = true;
                $tag = self::readCodedUrl($header, $position, $length);
                $listCount = 0;

                while (true) {
                    self::skipWhitespace($header, $position, $length);

                    if ($position >= $length || $header[$position] !== '(') {
                        break;
                    }

                    $conditions = self::parseList($header, $position, $length);
                    $lists[] = new IfList($conditions, $tag);
                    $listCount++;
                }

                if ($listCount === 0) {
                    throw new BadRequestException('Resource tag must be followed by a list');
                }

                continue;
            }

            throw new BadRequestException('Unexpected token in If header');
        }

        if ($lists === []) {
            throw new BadRequestException('If header must contain at least one list');
        }

        return new self($lists);
    }

    public function isEmpty(): bool
    {
        return $this->lists === [];
    }

    /**
     * @return list<string>
     */
    public function positiveTokens(): array
    {
        $tokens = [];

        foreach ($this->lists as $list) {
            foreach ($list->conditions as $condition) {
                if ($condition->token === null || $condition->not) {
                    continue;
                }

                $tokens[$condition->token] = true;
            }
        }

        return \array_keys($tokens);
    }

    public function evaluate(
        string $resourcePath,
        callable $tokenValidator,
        callable $etagProvider,
        bool $includeUntagged = true,
        string $basePath = '',
    ): ?bool {
        $resourcePath = PathNormalizer::normalize($resourcePath);
        $hrefPath = PathNormalizer::join($basePath, $resourcePath);
        $applicable = [];

        foreach ($this->lists as $list) {
            if ($list->isUntagged()) {
                if ($includeUntagged) {
                    $applicable[] = $list;
                }

                continue;
            }

            $tag = $list->tag;

            if ($tag !== null && self::tagMatches($tag, $hrefPath)) {
                $applicable[] = $list;
            }
        }

        if ($applicable === []) {
            return null;
        }

        $currentEtag = null;
        $etagResolved = false;

        foreach ($applicable as $list) {
            $listResult = true;

            foreach ($list->conditions as $condition) {
                if ($condition->isToken()) {
                    $matched = (bool) $tokenValidator($condition->token);
                } else {
                    if (!$etagResolved) {
                        $currentEtag = $etagProvider();
                        $etagResolved = true;
                    }

                    $matched = $currentEtag !== null && \trim($currentEtag) === $condition->etag;
                }

                if ($condition->not) {
                    $matched = !$matched;
                }

                if (!$matched) {
                    $listResult = false;

                    break;
                }
            }

            if ($listResult) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<IfCondition>
     */
    private static function parseList(string $header, int &$position, int $length): array
    {
        $position++;
        $conditions = [];

        while (true) {
            self::skipWhitespace($header, $position, $length);

            if ($position >= $length) {
                throw new BadRequestException('Unterminated If list');
            }

            if ($header[$position] === ')') {
                $position++;

                break;
            }

            $conditions[] = self::parseCondition($header, $position, $length);
        }

        if ($conditions === []) {
            throw new BadRequestException('If list must not be empty');
        }

        return $conditions;
    }

    private static function parseCondition(string $header, int &$position, int $length): IfCondition
    {
        $not = false;

        if (
            $position + 3 <= $length
            && \strcasecmp(\substr($header, $position, 3), 'Not') === 0
            && $position + 3 < $length
            && \in_array($header[$position + 3], [' ', "\t", "\r", "\n", '<', '['], true)
        ) {
            $not = true;
            $position += 3;
            self::skipWhitespace($header, $position, $length);
        }

        if ($position >= $length) {
            throw new BadRequestException('Invalid If condition');
        }

        $char = $header[$position];

        if ($char === '<') {
            $token = self::readCodedUrl($header, $position, $length);

            return new IfCondition($token, null, $not);
        }

        if ($char === '[') {
            $etag = self::readEtag($header, $position, $length);

            return new IfCondition(null, $etag, $not);
        }

        throw new BadRequestException('Invalid If condition');
    }

    private static function readCodedUrl(string $header, int &$position, int $length): string
    {
        $position++;
        $start = $position;

        while ($position < $length && $header[$position] !== '>') {
            $position++;
        }

        if ($position >= $length) {
            throw new BadRequestException('Unterminated coded URL');
        }

        $value = \substr($header, $start, $position - $start);
        $position++;

        if ($value === '' || \preg_match('/[\x00-\x20<>]/', $value) === 1) {
            throw new BadRequestException('Invalid coded URL');
        }

        return $value;
    }

    private static function readEtag(string $header, int &$position, int $length): string
    {
        $position++;
        $start = $position;
        $inQuote = false;
        $escaped = false;

        while ($position < $length) {
            $char = $header[$position];

            if ($inQuote) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($char === '\\') {
                    $escaped = true;
                } elseif ($char === '"') {
                    $inQuote = false;
                }
            } elseif ($char === '"') {
                $inQuote = true;
            } elseif ($char === ']') {
                break;
            }

            $position++;
        }

        if ($position >= $length || $header[$position] !== ']') {
            throw new BadRequestException('Unterminated entity tag');
        }

        $value = \trim(\substr($header, $start, $position - $start));
        $position++;

        if (\preg_match('/^(?:W\/)?"(?:[^"\\\\]|\\\\.)*"$/', $value) !== 1) {
            throw new BadRequestException('Invalid entity tag');
        }

        return $value;
    }

    private static function skipWhitespace(string $header, int &$position, int $length): void
    {
        while ($position < $length && \str_contains(" \t\r\n", $header[$position])) {
            $position++;
        }
    }

    private static function tagMatches(string $tag, string $resourcePath): bool
    {
        $path = \parse_url($tag, \PHP_URL_PATH);

        if (!\is_string($path) || $path === '') {
            $path = '/';
        }

        try {
            return PathNormalizer::normalize(\rawurldecode($path)) === $resourcePath;
        } catch (Throwable) {
            return false;
        }
    }
}
