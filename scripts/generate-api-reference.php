<?php

declare(strict_types=1);

/**
 * Генерирует Markdown-справочник публичного API пакетов packages/*\/src.
 *
 * Использование:
 *   php scripts/generate-api-reference.php
 *
 * Результат: docs/reference/api/index.md и docs/reference/api/<package>.md.
 * Внутренние типы (namespace ...\Internal, PHPDoc @internal, члены с @internal)
 * в справочник не попадают.
 */

$root = dirname(__DIR__);
$outputDir = $root . '/docs/reference/api';
$autoload = $root . '/vendor/autoload.php';

if (!is_file($autoload)) {
    fwrite(STDERR, "Не найден {$autoload}. Выполните composer install.\n");
    exit(1);
}

require_once $autoload;

/**
 * Возвращает список FQCN, объявленных в PHP-файле.
 *
 * @return list<string>
 */
function declaredTypesInFile(string $file): array
{
    $source = file_get_contents($file);
    if ($source === false) {
        return [];
    }

    $tokens = token_get_all($source);
    $count = count($tokens);
    $namespace = '';
    $types = [];

    $significantBefore = static function (int $index) use ($tokens): ?array {
        for ($i = $index - 1; $i >= 0; $i--) {
            $token = $tokens[$i];
            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            return is_array($token) ? $token : [$token, $token, 0];
        }

        return null;
    };

    for ($i = 0; $i < $count; $i++) {
        $token = $tokens[$i];
        if (!is_array($token)) {
            continue;
        }

        if ($token[0] === T_NAMESPACE) {
            $namespace = '';
            for ($j = $i + 1; $j < $count; $j++) {
                $next = $tokens[$j];
                if ($next === ';' || $next === '{') {
                    break;
                }
                if (is_array($next) && in_array($next[0], [T_STRING, T_NAME_QUALIFIED, T_NS_SEPARATOR], true)) {
                    $namespace .= $next[1];
                }
            }
            $namespace = trim($namespace, '\\');
            $i = $j;
            continue;
        }

        if (!in_array($token[0], [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM], true)) {
            continue;
        }

        $previous = $significantBefore($i);
        if ($previous !== null && $previous[0] === T_DOUBLE_COLON) {
            continue; // Foo::class
        }
        if ($previous !== null && $previous[0] === T_NEW) {
            continue; // анонимный класс
        }
        if ($previous !== null && $previous[0] === T_READONLY) {
            $beforeReadonly = $significantBefore($i - 1);
            if ($beforeReadonly !== null && $beforeReadonly[0] === T_NEW) {
                continue;
            }
        }

        $name = null;
        for ($j = $i + 1; $j < $count; $j++) {
            $next = $tokens[$j];
            if (is_array($next) && in_array($next[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            if (is_array($next) && $next[0] === T_STRING) {
                $name = $next[1];
            }
            break;
        }

        if ($name === null || $namespace === '' || !str_starts_with($namespace, 'Renesans\\')) {
            continue;
        }

        $types[] = $namespace . '\\' . $name;
    }

    return array_values(array_unique($types));
}

function isInternalNamespace(string $fqcn): bool
{
    $parts = explode('\\', $fqcn);
    array_pop($parts);

    foreach ($parts as $part) {
        if (strcasecmp($part, 'Internal') === 0) {
            return true;
        }
    }

    return false;
}

/**
 * @return array{summary: string, deprecated: bool, internal: bool}
 */
function parseDoc(string|false $doc): array
{
    if ($doc === false) {
        return ['summary' => '', 'deprecated' => false, 'internal' => false];
    }

    $doc = trim($doc);
    $doc = preg_replace('#^/\*\*?#u', '', $doc) ?? $doc;
    $doc = preg_replace('#\*/$#u', '', $doc) ?? $doc;
    $lines = preg_split('/\R/u', $doc) ?: [];
    $description = [];
    $tags = [];
    $inTags = false;

    foreach ($lines as $line) {
        $line = preg_replace('/^\s*\*(?: )?/u', '', $line) ?? $line;
        $trimmed = trim($line);
        if ($trimmed === '') {
            if (!$inTags) {
                $description[] = '';
            }
            continue;
        }
        if (str_starts_with($trimmed, '@')) {
            $inTags = true;
            $tags[] = $trimmed;
            continue;
        }
        if ($inTags) {
            $tags[count($tags) - 1] .= ' ' . $trimmed;
            continue;
        }
        $description[] = $trimmed;
    }

    $paragraphs = [];
    $current = [];
    foreach ($description as $line) {
        if ($line === '') {
            if ($current !== []) {
                $paragraphs[] = implode(' ', $current);
                $current = [];
            }
            continue;
        }
        $current[] = $line;
    }
    if ($current !== []) {
        $paragraphs[] = implode(' ', $current);
    }

    $joinedTags = implode("\n", $tags);
    $deprecated = preg_match('/^@deprecated\b/mi', $joinedTags) === 1;
    $internal = preg_match('/^@internal\b/mi', $joinedTags) === 1;

    return [
        'summary' => implode(' ', $paragraphs),
        'deprecated' => $deprecated,
        'internal' => $internal,
    ];
}

function escapeMd(string $text): string
{
    $text = preg_replace('/\s+/u', ' ', trim($text)) ?? trim($text);

    return strtr($text, [
        '\\' => '\\\\',
        '`' => '\\`',
        '*' => '\\*',
        '_' => '\\_',
        '[' => '\\[',
        ']' => '\\]',
        '<' => '&lt;',
        '>' => '&gt;',
        '|' => '\\|',
        '#' => '\\#',
    ]);
}

function codeSpan(string $text): string
{
    if (!str_contains($text, '`')) {
        return '`' . $text . '`';
    }

    return '`` ' . str_replace('`', '\`', $text) . ' ``';
}

function formatValue(mixed $value, int $depth = 0): string
{
    if ($value instanceof \BackedEnum) {
        return $value::class . '::' . $value->name . ' (' . var_export($value->value, true) . ')';
    }
    if ($value instanceof \UnitEnum) {
        return $value::class . '::' . $value->name;
    }
    if (is_array($value)) {
        if ($depth > 2) {
            return '[...]';
        }
        $parts = [];
        foreach ($value as $key => $item) {
            $keyText = is_int($key) ? (string) $key : var_export($key, true);
            $parts[] = $keyText . ' => ' . formatValue($item, $depth + 1);
        }

        return '[' . implode(', ', $parts) . ']';
    }
    if (is_object($value)) {
        if ($value instanceof \Stringable) {
            return 'new \\' . $value::class . '(...)';
        }

        return 'new \\' . $value::class . '(...)';
    }
    if ($value === null) {
        return 'null';
    }
    if (is_bool($value)) {
        return $value ? 'true' : 'false';
    }
    if (is_string($value)) {
        return var_export($value, true);
    }
    if (is_float($value)) {
        $encoded = var_export($value, true);

        return $encoded;
    }

    return (string) $value;
}

function typeToText(?\ReflectionType $type): string
{
    return $type === null ? '' : (string) $type;
}

function formatMethodSignature(\ReflectionMethod $method): string
{
    $signature = 'public ';
    if ($method->isStatic()) {
        $signature .= 'static ';
    }
    $signature .= 'function ' . $method->getName() . '(';

    $params = [];
    foreach ($method->getParameters() as $parameter) {
        $part = '';
        $type = typeToText($parameter->getType());
        if ($type !== '') {
            $part .= $type . ' ';
        }
        if ($parameter->isPassedByReference()) {
            $part .= '&';
        }
        if ($parameter->isVariadic()) {
            $part .= '...';
        }
        $part .= '$' . $parameter->getName();

        if ($parameter->isDefaultValueAvailable()) {
            try {
                $constant = $parameter->isDefaultValueConstant() ? $parameter->getDefaultValueConstantName() : null;
                $part .= ' = ' . ($constant !== null ? $constant : formatValue($parameter->getDefaultValue()));
            } catch (\Throwable) {
                // Некоторые внутренние/специальные значения по умолчанию недоступны.
            }
        }

        $params[] = $part;
    }

    $signature .= implode(', ', $params) . ')';
    $returnType = typeToText($method->getReturnType());
    if ($returnType !== '') {
        $signature .= ': ' . $returnType;
    }

    return $signature;
}

function formatPropertySignature(\ReflectionProperty $property): string
{
    $signature = 'public ';
    if ($property->isStatic()) {
        $signature .= 'static ';
    }
    if ($property->isReadOnly()) {
        $signature .= 'readonly ';
    }
    $type = typeToText($property->getType());
    if ($type !== '') {
        $signature .= $type . ' ';
    }
    $signature .= '$' . $property->getName();

    try {
        if ($property->hasDefaultValue()) {
            $signature .= ' = ' . formatValue($property->getDefaultValue());
        }
    } catch (\Throwable) {
        // Значение по умолчанию недоступно.
    }

    return $signature;
}

function formatConstantSignature(\ReflectionClassConstant $constant): string
{
    $signature = 'public const';
    if (method_exists($constant, 'getType')) {
        $type = typeToText($constant->getType());
        if ($type !== '') {
            $signature .= ' ' . $type;
        }
    }
    $signature .= ' ' . $constant->getName();

    try {
        $signature .= ' = ' . formatValue($constant->getValue());
    } catch (\Throwable) {
        // Значение константы недоступно.
    }

    return $signature;
}

function renderMember(string $signature, string $description, bool $deprecated): string
{
    $line = '- ' . codeSpan($signature);
    if ($description !== '') {
        $line .= ' — ' . escapeMd($description);
    }
    if ($deprecated) {
        $line .= ' _(deprecated)_';
    }

    return $line . "\n";
}

/**
 * @param list<array{fqcn: string, package: string}> $types
 */
function renderPackagePage(string $packageName, array $types): string
{
    $md = "# Пакет `renesans/{$packageName}`\n\n";
    $md .= "> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.\n\n";
    $md .= "[← API Reference](index.md)\n\n";

    $namespaces = [];
    foreach ($types as $type) {
        $namespace = substr($type['fqcn'], 0, (int) strrpos($type['fqcn'], '\\'));
        $namespaces[$namespace] = true;
    }
    ksort($namespaces);
    $nsText = implode(', ', array_map(static fn (string $ns): string => codeSpan($ns), array_keys($namespaces)));
    $md .= "Namespace: {$nsText}. Публичных типов: " . count($types) . ".\n\n";

    if ($types === []) {
        $md .= "Публичных типов не найдено.\n";

        return $md;
    }

    foreach ($types as $type) {
        $fqcn = $type['fqcn'];
        try {
            $reflection = new \ReflectionClass($fqcn);
        } catch (\Throwable $error) {
            fwrite(STDERR, "Ошибка Reflection для {$fqcn}: {$error->getMessage()}\n");
            continue;
        }

        $classDoc = parseDoc($reflection->getDocComment());
        $kindParts = [];
        if ($reflection->isFinal()) {
            $kindParts[] = 'final';
        }
        if ($reflection->isAbstract() && !$reflection->isInterface() && !$reflection->isTrait()) {
            $kindParts[] = 'abstract';
        }
        if ($reflection->isReadOnly()) {
            $kindParts[] = 'readonly';
        }
        if ($reflection->isEnum()) {
            $kindParts[] = 'enum';
        } elseif ($reflection->isInterface()) {
            $kindParts[] = 'interface';
        } elseif ($reflection->isTrait()) {
            $kindParts[] = 'trait';
        } else {
            $kindParts[] = 'class';
        }

        $namespace = substr($fqcn, 0, (int) strrpos($fqcn, '\\'));
        $md .= "## " . codeSpan($fqcn) . "\n\n";
        $md .= '**' . implode(' ', $kindParts) . '** · namespace ' . codeSpan($namespace);
        if ($classDoc['deprecated']) {
            $md .= ' · **deprecated**';
        }
        if ($reflection->isEnum() && $reflection instanceof \ReflectionEnum && $reflection->isBacked()) {
            $md .= ' · backing type ' . codeSpan((string) $reflection->getBackingType());
        }
        $md .= "\n\n";

        if ($classDoc['summary'] !== '') {
            $md .= escapeMd($classDoc['summary']) . "\n\n";
        }

        $parent = $reflection->getParentClass();
        if ($parent !== false) {
            $md .= '- Наследует: ' . codeSpan($parent->getName()) . "\n";
        }
        $interfaces = $reflection->getInterfaceNames();
        sort($interfaces);
        if ($interfaces !== []) {
            $label = $reflection->isInterface() ? 'Расширяет интерфейсы' : 'Реализует';
            $md .= '- ' . $label . ': ' . implode(', ', array_map(static fn (string $name): string => codeSpan($name), $interfaces)) . "\n";
        }
        if ($parent !== false || $interfaces !== []) {
            $md .= "\n";
        }

        $constants = [];
        if ($reflection->isEnum() && $reflection instanceof \ReflectionEnum) {
            foreach ($reflection->getCases() as $case) {
                $caseDoc = parseDoc($case->getDocComment());
                if ($caseDoc['internal']) {
                    continue;
                }
                $value = $case instanceof \ReflectionEnumBackedCase ? $case->getBackingValue() : null;
                $signature = 'case ' . $case->getName();
                if ($case instanceof \ReflectionEnumBackedCase) {
                    $signature .= ' = ' . formatValue($value);
                }
                $constants[] = ['signature' => $signature, 'doc' => $caseDoc];
            }
        }

        foreach ($reflection->getReflectionConstants(\ReflectionClassConstant::IS_PUBLIC) as $constant) {
            if ($constant->getDeclaringClass()->getName() !== $fqcn) {
                continue;
            }
            if (method_exists($constant, 'isEnumCase') && $constant->isEnumCase()) {
                continue;
            }
            $doc = parseDoc($constant->getDocComment());
            if ($doc['internal']) {
                continue;
            }
            $constants[] = ['signature' => formatConstantSignature($constant), 'doc' => $doc];
        }
        usort($constants, static fn (array $a, array $b): int => strcmp($a['signature'], $b['signature']));

        $properties = [];
        foreach ($reflection->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->getDeclaringClass()->getName() !== $fqcn) {
                continue;
            }
            $doc = parseDoc($property->getDocComment());
            if ($doc['internal']) {
                continue;
            }
            $properties[] = ['signature' => formatPropertySignature($property), 'doc' => $doc];
        }
        usort($properties, static fn (array $a, array $b): int => strcmp($a['signature'], $b['signature']));

        $methods = [];
        foreach ($reflection->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->getDeclaringClass()->getName() !== $fqcn) {
                continue;
            }
            $doc = parseDoc($method->getDocComment());
            if ($doc['internal']) {
                continue;
            }
            $methods[] = ['signature' => formatMethodSignature($method), 'doc' => $doc, 'name' => $method->getName()];
        }
        usort($methods, static function (array $a, array $b): int {
            if ($a['name'] === '__construct') {
                return $b['name'] === '__construct' ? 0 : -1;
            }
            if ($b['name'] === '__construct') {
                return 1;
            }

            return strcmp($a['name'], $b['name']);
        });

        if ($constants === [] && $properties === [] && $methods === []) {
            $md .= "_Публичных членов, объявленных в этом типе, нет._\n\n";
            continue;
        }

        if ($constants !== []) {
            $md .= "**Cases / Constants**\n\n";
            foreach ($constants as $constant) {
                $md .= renderMember($constant['signature'], $constant['doc']['summary'], $constant['doc']['deprecated']);
            }
            $md .= "\n";
        }

        if ($properties !== []) {
            $md .= "**Properties**\n\n";
            foreach ($properties as $property) {
                $md .= renderMember($property['signature'], $property['doc']['summary'], $property['doc']['deprecated']);
            }
            $md .= "\n";
        }

        if ($methods !== []) {
            $md .= "**Methods**\n\n";
            foreach ($methods as $method) {
                $md .= renderMember($method['signature'], $method['doc']['summary'], $method['doc']['deprecated']);
            }
            $md .= "\n";
        }
    }

    return $md;
}

// ---------------------------------------------------------------------------
// Сбор типов
// ---------------------------------------------------------------------------

$packageDirs = glob($root . '/packages/*/src', GLOB_ONLYDIR) ?: [];
sort($packageDirs);

/** @var array<string, array<string, string>> $packageTypes package => [fqcn => file] */
$packageTypes = [];
$allTypes = [];

foreach ($packageDirs as $srcDir) {
    $packageName = basename(dirname($srcDir));
    $packageTypes[$packageName] = [];

    $iterator = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($srcDir, \FilesystemIterator::SKIP_DOTS),
    );

    /** @var list<string> $files */
    $files = [];
    foreach ($iterator as $fileInfo) {
        if ($fileInfo instanceof \SplFileInfo && $fileInfo->isFile() && $fileInfo->getExtension() === 'php') {
            $files[] = $fileInfo->getPathname();
        }
    }
    sort($files);

    foreach ($files as $file) {
        foreach (declaredTypesInFile($file) as $fqcn) {
            if (isset($allTypes[$fqcn])) {
                continue;
            }
            if (isInternalNamespace($fqcn)) {
                continue;
            }
            $allTypes[$fqcn] = $file;
            $packageTypes[$packageName][$fqcn] = $file;
        }
    }
}

if (!is_dir($outputDir) && !mkdir($outputDir, 0775, true) && !is_dir($outputDir)) {
    fwrite(STDERR, "Не удалось создать каталог {$outputDir}\n");
    exit(1);
}

// Удаляем прежние сгенерированные страницы, чтобы не оставалось устаревших файлов.
foreach (glob($outputDir . '/*.md') ?: [] as $oldFile) {
    @unlink($oldFile);
}

$errors = [];
$indexRows = [];
$totalTypes = 0;
$renderedPackages = 0;

foreach ($packageTypes as $packageName => $typesMap) {
    $types = [];
    foreach ($typesMap as $fqcn => $file) {
        $exists = class_exists($fqcn) || interface_exists($fqcn) || trait_exists($fqcn) || enum_exists($fqcn);
        if (!$exists) {
            $errors[] = "Не удалось загрузить {$fqcn} ({$file})";
            continue;
        }
        try {
            $reflection = new \ReflectionClass($fqcn);
        } catch (\Throwable $error) {
            $errors[] = "Reflection ошибка для {$fqcn}: {$error->getMessage()}";
            continue;
        }
        $doc = parseDoc($reflection->getDocComment());
        if ($doc['internal']) {
            continue;
        }
        $types[] = ['fqcn' => $fqcn, 'package' => $packageName];
    }

    usort($types, static fn (array $a, array $b): int => strcmp($a['fqcn'], $b['fqcn']));

    $page = renderPackagePage($packageName, $types);
    $target = $outputDir . '/' . $packageName . '.md';
    if (file_put_contents($target, $page) === false) {
        $errors[] = "Не удалось записать {$target}";
        continue;
    }

    $renderedPackages++;
    $totalTypes += count($types);
    $indexRows[] = [$packageName, count($types)];
}

$index = "# API Reference\n\n";
$index .= "> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.\n";
$index .= "> Обновить: `php scripts/generate-api-reference.php` (или `make docs-api`).\n\n";
$repositoryPackages = count(glob($root . '/packages/*/composer.json') ?: []);
$index .= "Публичный API пакетов `renesans/*` (Namespace `Renesans\\...`). Внутренние типы ";
$index .= "(namespace `...\\Internal` и PHPDoc `@internal`) исключены. Всего пакетов в монорепозитории: ";
$index .= "**{$repositoryPackages}** (из них с публичными типами: **{$renderedPackages}**), ";
$index .= "публичных типов: **{$totalTypes}**.\n\n";
$index .= "| Пакет | Публичных типов | Страница |\n";
$index .= "|-------|----------------:|----------|\n";
foreach ($indexRows as [$packageName, $count]) {
    $index .= "| `renesans/{$packageName}` | {$count} | [" . $packageName . ".md](" . $packageName . ".md) |\n";
}

if (file_put_contents($outputDir . '/index.md', $index) === false) {
    $errors[] = "Не удалось записать {$outputDir}/index.md";
}

if ($errors !== []) {
    foreach ($errors as $error) {
        fwrite(STDERR, $error . "\n");
    }
    fwrite(STDERR, 'Сгенерировано пакетов: ' . $renderedPackages . ", ошибок: " . count($errors) . "\n");
    exit(1);
}

echo "API reference сгенерирован: {$renderedPackages} пакетов, {$totalTypes} типов, файлов: " . ($renderedPackages + 1) . "\n";
echo "Каталог: {$outputDir}\n";
