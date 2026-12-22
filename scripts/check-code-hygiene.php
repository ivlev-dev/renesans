#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Проверяет гигиену исходников пакетов (packages/<pkg>/src):
 *  1. Пустой catch допустим только с комментарием-обоснованием внутри блока.
 *  2. Подавление ошибок через @ допустимо только с комментарием-обоснованием
 *     на той же строке или строкой выше.
 *  3. Языковой eval() запрещён, кроме явного allowlist.
 *  4. unserialize() обязан ограничивать классы через allowed_classes
 *     и не должен разрешать allowed_classes => true.
 *
 * Использование:
 *   php scripts/check-code-hygiene.php
 *   php scripts/check-code-hygiene.php --help
 *
 * Код выхода: 0 — нарушений нет, 1 — найдены нарушения.
 */

const MIN_JUSTIFICATION_LENGTH = 8;

/**
 * Узкий allowlist для пакетов, которые обрабатываются в отдельной ветке и
 * временно не могут быть изменены в этой. Ключ — путь от корня репозитория.
 *
 * @var array<string, array{empty_catch: int, reason: string}>
 */
$emptyCatchAllowlist = [
    'packages/coroutine/src/TaskGroup.php' => [
        'empty_catch' => 1,
        'reason' => 'Пакет coroutine ведётся в параллельной ветке; обоснование будет добавлено там.',
    ],
    'packages/coroutine/src/Coroutine.php' => [
        'empty_catch' => 1,
        'reason' => 'Пакет coroutine ведётся в параллельной ветке; обоснование будет добавлено там.',
    ],
];

/**
 * Allowlist для @-подавлений в пакетах параллельной ветки.
 * Ключ — путь от корня репозитория; значение — число допустимых вхождений и причина.
 *
 * @var array<string, array{count: int, reason: string}>
 */
$suppressionAllowlist = [
    'packages/event-loop/src/EventLoop.php' => [
        'count' => 5,
        'reason' => 'Пакет event-loop ведётся в параллельной ветке; подавления будут разобраны там.',
    ],
];

/**
 * Allowlist для языкового eval(). Ключ — путь от корня репозитория.
 *
 * @var array<string, string>
 */
$evalAllowlist = [
    'packages/orm/src/Internal/ProxyGenerator.php' => 'Генерация proxy-классов ORM из контролируемого внутреннего шаблона.',
];

/**
 * @var list<string> $errors
 */
$errors = [];

foreach (array_slice($argv, 1) as $argument) {
    if ($argument === '--help' || $argument === '-h') {
        echo <<<'TXT'
Использование: php scripts/check-code-hygiene.php

Проверки:
  - пустой catch без комментария-обоснования внутри блока;
  - @-подавление без комментария на той же строке или строкой выше;
  - языковой eval() вне allowlist;
  - unserialize() без allowed_classes или с allowed_classes => true.

Код выхода: 0 — нарушений нет, 1 — найдены нарушения.

TXT;
        exit(0);
    }

    fwrite(STDERR, "Неизвестная опция: {$argument}\n");
    exit(1);
}

$root = dirname(__DIR__);
$files = [];

foreach (glob($root . '/packages/*/src', GLOB_ONLYDIR) ?: [] as $directory) {
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
    );

    foreach ($iterator as $file) {
        if (!$file instanceof SplFileInfo || !$file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }

        $files[] = $file->getPathname();
    }
}

sort($files);

foreach ($files as $path) {
    $relativePath = str_replace('\\', '/', substr($path, strlen($root) + 1));
    $code = file_get_contents($path);

    if ($code === false) {
        $errors[] = "{$relativePath}: не удалось прочитать файл";
        continue;
    }

    $tokens = token_get_all($code);
    $comments = collectComments($tokens);

    checkEmptyCatches($tokens, $relativePath, $comments, $emptyCatchAllowlist, $errors);
    checkErrorSuppressions($tokens, $relativePath, $comments, $suppressionAllowlist, $errors);
    checkEval($tokens, $relativePath, $comments, $evalAllowlist, $errors);
    checkUnserialize($tokens, $relativePath, $errors);
}

if ($errors !== []) {
    foreach ($errors as $error) {
        fwrite(STDERR, $error . "\n");
    }

    fwrite(STDERR, sprintf("Нарушений гигиены кода: %d\n", count($errors)));
    exit(1);
}

echo sprintf("Гигиена кода: проверено файлов — %d, нарушений нет\n", count($files));

/**
 * @param list<array{0:int,1:string,2:int}|string> $tokens
 * @return list<array{start:int,end:int,text:string}>
 */
function collectComments(array $tokens): array
{
    $comments = [];
    $line = 1;

    foreach ($tokens as $token) {
        if (is_array($token)) {
            $line = $token[2];

            if ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {
                $comments[] = [
                    'start' => $line,
                    'end' => $line + substr_count($token[1], "\n"),
                    'text' => $token[1],
                ];
            }
        }
    }

    return $comments;
}

/**
 * @param list<array{0:int,1:string,2:int}|string> $tokens
 * @param list<array{start:int,end:int,text:string}> $comments
 * @param array<string, array{empty_catch: int, reason: string}> $allowlist
 * @param list<string> $errors
 */
function checkEmptyCatches(
    array $tokens,
    string $relativePath,
    array $comments,
    array $allowlist,
    array &$errors,
): void {
    $count = count($tokens);
    $found = 0;
    $unjustified = [];

    for ($i = 0; $i < $count; $i++) {
        $token = $tokens[$i];

        if (!is_array($token) || $token[0] !== T_CATCH) {
            continue;
        }

        $line = $token[2];
        $bodyStart = findCatchBodyStart($tokens, $i);

        if ($bodyStart === null) {
            continue;
        }

        $bodyEnd = findMatchingBrace($tokens, $bodyStart);

        if ($bodyEnd === null) {
            continue;
        }

        if (!isCatchBodyEffectivelyEmpty($tokens, $bodyStart, $bodyEnd)) {
            continue;
        }

        $found++;

        if (hasJustificationComment($comments, $line, $tokens, $bodyStart, $bodyEnd)) {
            continue;
        }

        $unjustified[] = $line;
    }

    $allowed = $allowlist[$relativePath]['empty_catch'] ?? 0;

    if ($allowed > 0) {
        $unjustified = array_slice($unjustified, $allowed);
    }

    foreach ($unjustified as $line) {
        $errors[] = "{$relativePath}:{$line}: пустой catch без комментария-обоснования";
    }
}

/**
 * @param list<array{0:int,1:string,2:int}|string> $tokens
 */
function findCatchBodyStart(array $tokens, int $catchIndex): ?int
{
    $count = count($tokens);
    $depth = 0;

    for ($i = $catchIndex + 1; $i < $count; $i++) {
        $token = $tokens[$i];

        if ($token === '(') {
            $depth++;
            continue;
        }

        if ($token === ')') {
            $depth--;
            continue;
        }

        if ($token === '{' && $depth === 0) {
            return $i;
        }
    }

    return null;
}

/**
 * @param list<array{0:int,1:string,2:int}|string> $tokens
 */
function findMatchingBrace(array $tokens, int $openingBraceIndex): ?int
{
    $depth = 0;
    $count = count($tokens);

    for ($i = $openingBraceIndex; $i < $count; $i++) {
        if ($tokens[$i] === '{') {
            $depth++;
            continue;
        }

        if ($tokens[$i] === '}') {
            $depth--;

            if ($depth === 0) {
                return $i;
            }
        }
    }

    return null;
}

/**
 * @param list<array{0:int,1:string,2:int}|string> $tokens
 */
function isCatchBodyEffectivelyEmpty(array $tokens, int $bodyStart, int $bodyEnd): bool
{
    for ($i = $bodyStart + 1; $i < $bodyEnd; $i++) {
        $token = $tokens[$i];

        if (is_array($token)) {
            if (in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            return false;
        }

        if (!ctype_space($token)) {
            return false;
        }
    }

    return true;
}

/**
 * @param list<array{start:int,end:int,text:string}> $comments
 * @param list<array{0:int,1:string,2:int}|string> $tokens
 */
function hasJustificationComment(
    array $comments,
    int $catchLine,
    array $tokens,
    int $bodyStart,
    int $bodyEnd,
): bool {
    for ($i = $bodyStart + 1; $i < $bodyEnd; $i++) {
        $token = $tokens[$i];

        if (is_array($token) && ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT)) {
            if (isMeaningfulCommentText($token[1])) {
                return true;
            }
        }
    }

    return hasCommentOnOrAboveLine($comments, $catchLine);
}

/**
 * @param list<array{start:int,end:int,text:string}> $comments
 */
function hasCommentOnOrAboveLine(array $comments, int $line): bool
{
    foreach ($comments as $comment) {
        if (!isMeaningfulCommentText($comment['text'])) {
            continue;
        }

        if ($comment['start'] === $line || $comment['end'] === $line - 1) {
            return true;
        }
    }

    return false;
}

function isMeaningfulCommentText(string $comment): bool
{
    $text = preg_replace('/^\/\*+|\*+\/$|^\s*\/\/|^\s*#|^\s*\/\*|\*\/\s*$|^\s*\*/m', '', $comment) ?? '';

    return strlen(trim($text)) >= MIN_JUSTIFICATION_LENGTH;
}

/**
 * @param list<array{0:int,1:string,2:int}|string> $tokens
 * @param list<array{start:int,end:int,text:string}> $comments
 * @param array<string, array{count: int, reason: string}> $allowlist
 * @param list<string> $errors
 */
function checkErrorSuppressions(
    array $tokens,
    string $relativePath,
    array $comments,
    array $allowlist,
    array &$errors,
): void {
    $allowed = $allowlist[$relativePath]['count'] ?? 0;
    $unjustified = 0;

    foreach ($tokens as $i => $token) {
        if ($token !== '@') {
            continue;
        }

        $line = determineLine($tokens, $i);
        $nextToken = $tokens[$i + 1] ?? null;
        $target = is_array($nextToken) ? $nextToken[1] : (string) $nextToken;

        if (hasCommentOnOrAboveLine($comments, $line)) {
            continue;
        }

        $unjustified++;

        if ($unjustified <= $allowed) {
            continue;
        }

        $errors[] = "{$relativePath}:{$line}: @-подавление перед {$target} без комментария-обоснования";
    }
}

/**
 * @param list<array{0:int,1:string,2:int}|string> $tokens
 */
function determineLine(array $tokens, int $index): int
{
    for ($i = $index; $i >= 0; $i--) {
        $token = $tokens[$i];

        if (is_array($token)) {
            return $token[2];
        }
    }

    return 1;
}

/**
 * @param list<array{0:int,1:string,2:int}|string> $tokens
 * @param list<array{start:int,end:int,text:string}> $comments
 * @param array<string, string> $allowlist
 * @param list<string> $errors
 */
function checkEval(
    array $tokens,
    string $relativePath,
    array $comments,
    array $allowlist,
    array &$errors,
): void {
    foreach ($tokens as $i => $token) {
        if (!is_array($token) || $token[0] !== T_EVAL) {
            continue;
        }

        if (previousSignificantToken($tokens, $i) === T_FUNCTION) {
            continue;
        }

        $line = $token[2];

        if (array_key_exists($relativePath, $allowlist)) {
            continue;
        }

        $errors[] = "{$relativePath}:{$line}: языковой eval() запрещён (кроме явного allowlist)";
    }
}

/**
 * @param list<array{0:int,1:string,2:int}|string> $tokens
 */
function previousSignificantToken(array $tokens, int $index): int|string|null
{
    for ($i = $index - 1; $i >= 0; $i--) {
        $token = $tokens[$i];

        if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }

        return is_array($token) ? $token[0] : $token;
    }

    return null;
}

/**
 * @param list<array{0:int,1:string,2:int}|string> $tokens
 * @param list<string> $errors
 */
function checkUnserialize(array $tokens, string $relativePath, array &$errors): void
{
    $count = count($tokens);

    foreach ($tokens as $i => $token) {
        if (!is_array($token) || !in_array($token[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true)) {
            continue;
        }

        if (strtolower(ltrim($token[1], '\\')) !== 'unserialize') {
            continue;
        }

        $line = $token[2];
        $openParen = findNextCharacter($tokens, $i + 1, '(');

        if ($openParen === null) {
            continue;
        }

        $closeParen = findMatchingParenthesis($tokens, $openParen);

        if ($closeParen === null) {
            continue;
        }

        $callText = '';

        for ($k = $openParen + 1; $k < $closeParen; $k++) {
            $part = $tokens[$k];
            $callText .= is_array($part) ? $part[1] : $part;
        }

        if (!str_contains($callText, 'allowed_classes')) {
            $errors[] = "{$relativePath}:{$line}: unserialize() без ограничения allowed_classes";
            continue;
        }

        if (preg_match('/[\'"]allowed_classes[\'"]\s*=>\s*true\b/i', $callText) === 1) {
            $errors[] = "{$relativePath}:{$line}: unserialize() с allowed_classes => true запрещён";
        }
    }
}

/**
 * @param list<array{0:int,1:string,2:int}|string> $tokens
 */
function findNextCharacter(array $tokens, int $from, string $character): ?int
{
    $count = count($tokens);

    for ($i = $from; $i < $count; $i++) {
        $token = $tokens[$i];

        if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }

        return $token === $character ? $i : null;
    }

    return null;
}

/**
 * @param list<array{0:int,1:string,2:int}|string> $tokens
 */
function findMatchingParenthesis(array $tokens, int $openParen): ?int
{
    $depth = 0;
    $count = count($tokens);

    for ($i = $openParen; $i < $count; $i++) {
        if ($tokens[$i] === '(') {
            $depth++;
            continue;
        }

        if ($tokens[$i] === ')') {
            $depth--;

            if ($depth === 0) {
                return $i;
            }
        }
    }

    return null;
}
