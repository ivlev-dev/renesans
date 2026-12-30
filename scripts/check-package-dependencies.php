#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Проверяет зависимости пакетов монорепозитория по их composer.json и исходникам packages/<pkg>/src.
 *
 * Что проверяется:
 *  1. Каждый `use Renesans\...` / FQCN / строковая ссылка на класс Renesans\... в src пакета
 *     ссылается на пакет, объявленный в require (кроме самого пакета). Явно опциональные и
 *     динамические ссылки перечислены в allowlist с обоснованием и должны быть объявлены в suggest.
 *  2. Для критичных расширений PHP (pcntl, posix, inotify, openssl, sodium, mbstring, dom, libxml,
 *     xml, sqlite3, fileinfo) использование функций/классов/констант отражено в require
 *     (безусловное) либо в suggest и защищено проверкой function_exists/defined/class_exists/
 *     extension_loaded (опциональное).
 *  3. В графе require между renesans-пакетами нет прямых циклов.
 *  4. Нет новых зависимостей пакетов на прикладной слой (renesans/application, renesans/console)
 *     относительно зафиксированного baseline существующих нарушений.
 *
 * Использование:
 *   php scripts/check-package-dependencies.php
 *
 * Код выхода: 0 — ошибок нет, 1 — найдены нарушения.
 */

$root = dirname(__DIR__);
$packagesDirectory = $root . '/packages';

if (!is_dir($packagesDirectory)) {
    fwrite(STDERR, "Каталог packages не найден: {$packagesDirectory}\n");
    exit(1);
}

/**
 * Опциональные/динамические ссылки, которые нельзя выразить через require.
 * Формат: [пакет => [целевой пакет => обоснование]]. Цель должна быть объявлена в suggest.
 *
 * @var array<string, array<string, string>> $optionalReferenceAllowlist
 */
$optionalReferenceAllowlist = [
    'renesans/application' => [
        'renesans/events' => 'Application/HttpKernel ищут EventDispatcher и EventDispatcherInterface в контейнере по строковым именам классов (PSR-14), не требуя пакет событий; пакет в suggest.',
    ],
    'renesans/session' => [
        'renesans/redis' => 'Redis*-хранилища — опциональная интеграция; адаптеры остаются в пакете, пакет redis не требуется',
    ],
    'renesans/translation' => [
        'renesans/coroutine' => 'Translator опционально определяет текущую корутину через class_exists(Renesans\Coroutine\Coroutine); пакет в suggest.',
    ],
    'renesans/orm' => [
        'renesans/database-mysql' => 'Класс MysqlDriver выбирается по строке driver в конфигурации и проверяется через class_exists(); пакет в suggest.',
        'renesans/database-postgres' => 'Класс PostgresDriver выбирается по строке driver в конфигурации и проверяется через class_exists(); пакет в suggest.',
        'renesans/database-sqlite' => 'Класс SqliteDriver выбирается по строке driver в конфигурации и проверяется через class_exists(); пакет в suggest.',
    ],
    'renesans/rate-limit' => [
        'renesans/auth' => 'UserOrIpKeyResolver опционально читает атрибут AuthContext через class_exists() и instanceof; пакет в suggest.',
        'renesans/redis' => 'Redis*-хранилища — опциональная интеграция; адаптеры остаются в пакете, пакет redis не требуется',
    ],
    'renesans/observability' => [
        'renesans/redis' => 'Redis*-хранилища — опциональная интеграция; адаптеры остаются в пакете, пакет redis не требуется',
    ],
    'renesans/http-core' => [
        'renesans/observability' => 'HtmlErrorRenderer извлекает trace_id из Span/SpanContext по строковым именам классов, не требуя пакет; пакет в suggest.',
        'renesans/redis' => 'Redis*-хранилища — опциональная интеграция; адаптеры остаются в пакете, пакет redis не требуется',
        'renesans/validation' => 'ExceptionMapper распознаёт ValidationException по строковому имени класса через is_a(), не требуя пакет; пакет в suggest.',
        'renesans/serializer' => 'ExceptionMapper распознаёт исключения сериализатора по строковым именам классов через is_a(), не требуя пакет; пакет в suggest.',
        'renesans/auth' => 'ExceptionMapper распознаёт AuthenticationException и AuthorizationException по строковым именам классов через is_a(), не требуя пакет; пакет в suggest.',
        'renesans/auth-contracts' => 'ExceptionMapper распознаёт контрактную AuthorizationException по строковому имени класса через is_a(), не требуя пакет; пакет в suggest.',
        'renesans/orm' => 'ExceptionMapper распознаёт EntityNotFoundException по строковому имени класса через is_a(), не требуя пакет; пакет в suggest.',
    ],
    'renesans/websocket' => [
        'renesans/redis' => 'RedisBroadcastBridge — опциональный pub/sub-мост для нескольких воркеров; пакет в suggest.',
    ],
    'renesans/features' => [
        'renesans/redis' => 'RedisFeatureStore — опциональное хранилище флагов; пакет в suggest.',
        'renesans/database' => 'DatabaseFeatureStore — опциональное хранилище флагов; пакет в suggest.',
    ],
    'renesans/auth' => [
        'renesans/redis' => 'Redis*-хранилища — опциональная интеграция; адаптеры остаются в пакете, пакет redis не требуется',
    ],
    'renesans/cache' => [
        'renesans/redis' => 'Redis*-хранилища — опциональная интеграция; адаптеры остаются в пакете, пакет redis не требуется',
    ],
    'renesans/oauth2-client' => [
        'renesans/redis' => 'Redis*-хранилища — опциональная интеграция; адаптеры остаются в пакете, пакет redis не требуется',
        'renesans/coroutine' => 'waitForDeviceToken проверяет class_exists(Coroutine) и использует Coroutine\\delay только внутри активной корутины; вне её sleep, пакет в suggest.',
    ],
    'renesans/oauth2-server' => [
        'renesans/redis' => 'Redis*-хранилища — опциональная интеграция; адаптеры остаются в пакете, пакет redis не требуется',
    ],
    'renesans/oidc' => [
        'renesans/redis' => 'Redis*-хранилища — опциональная интеграция; адаптеры остаются в пакете, пакет redis не требуется',
    ],
    'renesans/queue' => [
        'renesans/redis' => 'Redis*-хранилища — опциональная интеграция; адаптеры остаются в пакете, пакет redis не требуется',
    ],
    'renesans/scheduler' => [
        'renesans/redis' => 'Redis*-хранилища — опциональная интеграция; адаптеры остаются в пакете, пакет redis не требуется',
    ],
    'renesans/two-factor' => [
        'renesans/redis' => 'Redis*-хранилища — опциональная интеграция; адаптеры остаются в пакете, пакет redis не требуется',
    ],
    'renesans/webauthn' => [
        'renesans/redis' => 'Redis*-хранилища — опциональная интеграция; адаптеры остаются в пакете, пакет redis не требуется',
    ],
    'renesans/application-bindings' => [
        'renesans/auth-storage-rate-limit' => 'RateLimitServiceProvider выбирает DatabaseRateLimitStore по строковому имени класса через class_exists(); auth-storage-rate-limit остаётся опциональным, пакет в suggest.',
        'renesans/database-mysql' => 'OrmServiceProvider выбирает MysqlDriver по строке driver и проверяет через class_exists(); пакет в suggest.',
        'renesans/database-postgres' => 'OrmServiceProvider выбирает PostgresDriver по строке driver и проверяет через class_exists(); пакет в suggest.',
        'renesans/database-sqlite' => 'OrmServiceProvider выбирает SqliteDriver по строке driver и проверяет через class_exists(); пакет в suggest.',
    ],
];

/**
 * Расширения, для которых ищем безусловное/опциональное использование в исходниках.
 * Каждое правило: kind = function|constant|class, pattern с захватывающей группой имени символа.
 *
 * @var array<string, list<array{kind: string, pattern: string}>> $extensionRules
 */
$extensionRules = [
    'pcntl' => [
        ['kind' => 'function', 'pattern' => '/\b(pcntl_[a-z_]+)\s*\(/'],
        ['kind' => 'constant', 'pattern' => '/\b(SIG(?:TERM|INT|HUP|USR1|USR2|CHLD|KILL|QUIT|ALRM|PIPE|STOP|CONT|TSTP|TTIN|TTOU|WINCH|ABRT|SEGV|BUS|FPE|ILL|TRAP|SYS|URG|IO|PWR|STKFLT|CLD|POLL|PROF|VTALRM|XCPU|XFSZ|RTMIN|RTMAX|DFL|IGN)|WNOHANG)\b/'],
    ],
    'posix' => [
        ['kind' => 'function', 'pattern' => '/\b(posix_[a-z_]+)\s*\(/'],
    ],
    'inotify' => [
        ['kind' => 'function', 'pattern' => '/\b(inotify_[a-z_]+)\s*\(/'],
    ],
    'openssl' => [
        ['kind' => 'function', 'pattern' => '/\b(openssl_[a-z_]+)\s*\(/'],
        ['kind' => 'class', 'pattern' => '/\b(OpenSSL(?:AsymmetricKey|Certificate))\b/'],
    ],
    'sodium' => [
        ['kind' => 'function', 'pattern' => '/\b(sodium_[a-z0-9_]+)\s*\(/'],
        ['kind' => 'class', 'pattern' => '/\b(SodiumException)\b/'],
    ],
    'mbstring' => [
        ['kind' => 'function', 'pattern' => '/\b(mb_[a-z_]+)\s*\(/'],
    ],
    'dom' => [
        ['kind' => 'class', 'pattern' => '/\b(DOMDocument|DOMElement|DOMNode|DOMXPath|DOMAttr|DOMText|DOMComment|DOMProcessingInstruction|DOMDocumentFragment|DOMNamedNodeMap|DOMNodeList)\b/'],
    ],
    'libxml' => [
        ['kind' => 'function', 'pattern' => '/\b(libxml_[a-z_]+)\s*\(/'],
        ['kind' => 'constant', 'pattern' => '/\b(LIBXML_[A-Z_]+)\b/'],
    ],
    'xml' => [
        ['kind' => 'function', 'pattern' => '/\b(xml_[a-z_]+)\s*\(/'],
        ['kind' => 'class', 'pattern' => '/\b(XMLParser)\b/'],
    ],
    'sqlite3' => [
        ['kind' => 'class', 'pattern' => '/\b(SQLite3|SQLite3Stmt|SQLite3Result)\b/'],
    ],
    'fileinfo' => [
        ['kind' => 'class', 'pattern' => '/(?<![\$A-Za-z0-9_])(finfo)\b/i'],
    ],
];

/**
 * Baseline нарушений слоёв пуст: провайдеры и команды вынесены в renesans/application-bindings,
 * доменные пакеты не зависят от application/console. Единственный пакет, которому разрешено
 * зависеть от прикладного слоя, — сам интеграционный renesans/application-bindings
 * (см. $layerIntegrationPackages); новые зависимости остальных пакетов запрещены.
 *
 * @var array<string, array<string, string>>
 */
$layerBaseline = [];

/**
 * Интеграционный пакет верхнего уровня, которому разрешено зависеть от application/console
 * (провайдеры и команды предметных пакетов).
 *
 * @var list<string>
 */
$layerIntegrationPackages = ['renesans/application-bindings'];

/**
 * Исключения для тестовых ссылок: пакет => [целевой пакет => обоснование].
 * По умолчанию тесты обязаны объявлять все используемые пакеты Renesans в require/require-dev.
 *
 * @var array<string, array<string, string>>
 */
$testReferenceAllowlist = [];

/**
 * @var array<string, array{
 *     name: string,
 *     dir: string,
 *     type: string,
 *     namespaces: list<string>,
 *     psr4: array<string, list<string>>,
 *     require: array<string, string>,
 *     requireDev: array<string, string>,
 *     suggest: array<string, string>,
 *     srcFiles: list<string>,
 *     testFiles: list<string>,
 *     hasAutoloadDev: bool
 * }> $packages
 */
$packages = [];
/** @var array<string, list<string>> $namespaceToPackages */
$namespaceToPackages = [];
$errors = [];
$warnings = [];

$manifestPaths = glob($packagesDirectory . '/*/composer.json');
if ($manifestPaths === false || $manifestPaths === []) {
    fwrite(STDERR, "Не найдены манифесты packages/*/composer.json\n");
    exit(1);
}
sort($manifestPaths);

foreach ($manifestPaths as $manifestPath) {
    $raw = file_get_contents($manifestPath);
    if ($raw === false) {
        $errors[] = "Не удалось прочитать {$manifestPath}";
        continue;
    }

    try {
        $manifest = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        $errors[] = "Некорректный JSON в {$manifestPath}: {$exception->getMessage()}";
        continue;
    }

    if (!is_array($manifest)) {
        $errors[] = "Манифест {$manifestPath} должен быть JSON-объектом";
        continue;
    }

    $name = $manifest['name'] ?? null;
    if (!is_string($name) || !str_starts_with($name, 'renesans/')) {
        $errors[] = "Манифест {$manifestPath} не содержит корректного name renesans/*";
        continue;
    }

    if (isset($packages[$name])) {
        $errors[] = "Дублирующийся пакет {$name} в {$manifestPath}";
        continue;
    }

    $isMetapackage = ($manifest['type'] ?? null) === 'metapackage';
    $autoload = $manifest['autoload'] ?? null;
    $psr4 = is_array($autoload) ? ($autoload['psr-4'] ?? null) : null;
    if ($psr4 === null && $isMetapackage) {
        $psr4 = [];
    }
    if (!is_array($psr4) || ($psr4 === [] && !$isMetapackage)) {
        $errors[] = "Пакет {$name}: отсутствует autoload.psr-4 в {$manifestPath}";
        continue;
    }

    $namespaces = [];
    /** @var array<string, list<string>> $psr4Map */
    $psr4Map = [];
    foreach ($psr4 as $namespace => $target) {
        if (!is_string($namespace) || !str_ends_with($namespace, '\\')) {
            $errors[] = "Пакет {$name}: некорректный namespace autoload.psr-4 в {$manifestPath}";
            continue;
        }
        $namespaces[] = $namespace;
        $targets = is_string($target)
            ? [$target]
            : (is_array($target) ? array_values(array_filter($target, 'is_string')) : []);
        $psr4Map[$namespace] = $targets;
        $namespaceToPackages[$namespace] ??= [];
        if (!in_array($name, $namespaceToPackages[$namespace], true)) {
            $namespaceToPackages[$namespace][] = $name;
        }
    }

    $require = [];
    foreach (($manifest['require'] ?? []) as $dependency => $version) {
        if (is_string($dependency) && is_string($version)) {
            $require[$dependency] = $version;
        }
    }

    $requireDev = [];
    foreach (($manifest['require-dev'] ?? []) as $dependency => $version) {
        if (is_string($dependency) && is_string($version)) {
            $requireDev[$dependency] = $version;
        }
    }

    $suggest = [];
    foreach (($manifest['suggest'] ?? []) as $dependency => $description) {
        if (is_string($dependency) && is_string($description)) {
            $suggest[$dependency] = $description;
        }
    }

    $packageDir = dirname($manifestPath);
    $autoloadDev = $manifest['autoload-dev'] ?? null;
    $autoloadDevPsr4 = is_array($autoloadDev) ? ($autoloadDev['psr-4'] ?? null) : null;
    $packages[$name] = [
        'name' => $name,
        'dir' => $packageDir,
        'type' => isset($manifest['type']) && is_string($manifest['type']) ? $manifest['type'] : 'library',
        'namespaces' => $namespaces,
        'psr4' => $psr4Map,
        'require' => $require,
        'requireDev' => $requireDev,
        'suggest' => $suggest,
        'srcFiles' => phpFilesInDirectory($packageDir . '/src'),
        'testFiles' => phpFilesInDirectory($packageDir . '/tests'),
        'hasAutoloadDev' => is_array($autoloadDevPsr4) && $autoloadDevPsr4 !== [],
    ];
}

/**
 * Строит карту FQCN => пакет по файлам autoload.psr-4 и проверяет дубли классов.
 * Несколько пакетов могут делить общий namespace-префикс (например, renesans/http-core
 * и renesans/http-server для Renesans\Http\), если их классы не пересекаются.
 *
 * @param array<string, array{
 *     name: string,
 *     dir: string,
 *     type: string,
 *     namespaces: list<string>,
 *     psr4: array<string, list<string>>,
 *     require: array<string, string>,
 *     requireDev: array<string, string>,
 *     suggest: array<string, string>,
 *     srcFiles: list<string>,
 *     testFiles: list<string>,
 *     hasAutoloadDev: bool
 * }> $packages
 * @return array<string, string>
 */
function buildClassToPackageMap(array $packages, array &$errors): array
{
    $classToPackage = [];

    foreach ($packages as $packageName => $package) {
        foreach ($package['psr4'] as $namespace => $targets) {
            foreach ($targets as $target) {
                $baseDirectory = rtrim($package['dir'] . '/' . trim($target, '/'), '/');
                foreach (phpFilesInDirectory($baseDirectory) as $file) {
                    $relative = substr($file, strlen($baseDirectory) + 1);
                    if (!str_ends_with($relative, '.php')) {
                        continue;
                    }

                    $class = $namespace . str_replace('/', '\\', substr($relative, 0, -4));
                    if (isset($classToPackage[$class]) && $classToPackage[$class] !== $packageName) {
                        $errors[] = "Класс {$class} объявлен в разных пакетах: {$classToPackage[$class]} и {$packageName}";
                        continue;
                    }

                    $classToPackage[$class] = $packageName;
                }
            }
        }
    }

    return $classToPackage;
}

/**
 * Возвращает PHP-файлы каталога рекурсивно (отсортированные).
 *
 * @return list<string>
 */
function phpFilesInDirectory(string $directory): array
{
    if (!is_dir($directory)) {
        return [];
    }

    $files = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
    );

    foreach ($iterator as $file) {
        if (!$file instanceof SplFileInfo || !$file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }

        $files[] = $file->getPathname();
    }

    sort($files);

    return $files;
}

/**
 * Удаляет комментарии и строковые литералы, оставляя PHP-код для поиска вызовов/классов.
 */
function stripCommentsAndStrings(string $source): string
{
    $result = '';
    $tokens = token_get_all($source);

    foreach ($tokens as $token) {
        if (is_array($token)) {
            $id = $token[0];
            if (
                $id === T_COMMENT
                || $id === T_DOC_COMMENT
                || $id === T_CONSTANT_ENCAPSED_STRING
                || $id === T_ENCAPSED_AND_WHITESPACE
                || $id === T_INLINE_HTML
            ) {
                $result .= ' ';
                continue;
            }

            $result .= $token[1];
            continue;
        }

        $result .= $token;
    }

    return $result;
}

/**
 * Проверяет, что символ расширения в файле защищён проверкой доступности.
 */
function isExtensionSymbolGuarded(string $rawSource, string $extension, string $symbol, string $kind): bool
{
    $quotedExtension = preg_quote($extension, '~');
    if (preg_match("~extension_loaded\\s*\\(\\s*['\"]{$quotedExtension}['\"]\\s*\\)~i", $rawSource) === 1) {
        return true;
    }

    $quotedSymbol = preg_quote($symbol, '~');
    $check = match ($kind) {
        'function' => 'function_exists',
        'constant' => 'defined',
        'class' => '(?:class_exists|interface_exists)',
        default => null,
    };

    if ($check === null) {
        return false;
    }

    if (preg_match("~\\b{$check}\\s*\\(\\s*['\"]{$quotedSymbol}['\"]\\s*\\)~i", $rawSource) === 1) {
        return true;
    }

    return $kind === 'class'
        && preg_match("~\\b{$check}\\s*\\(\\s*\\\\?{$quotedSymbol}::class\\s*\\)~i", $rawSource) === 1;
}

/**
 * Возвращает пакет, владеющий классом, а для функций/констант — по самому длинному
 * namespace-префиксу. Классы ищутся в карте файлов, что позволяет нескольким пакетам
 * делить общий namespace-префикс без дублирования классов.
 *
 * @param array<string, list<string>> $namespaceToPackages
 * @param array<string, string> $classToPackage
 */
function packageForName(string $name, array $namespaceToPackages, array $classToPackage): ?string
{
    $normalized = ltrim($name, '\\');

    if (isset($classToPackage[$normalized])) {
        return $classToPackage[$normalized];
    }

    $bestPackages = [];
    $bestLength = -1;

    foreach ($namespaceToPackages as $namespace => $packages) {
        if (!str_starts_with($normalized, $namespace)) {
            continue;
        }

        $length = strlen($namespace);
        if ($length > $bestLength) {
            $bestLength = $length;
            $bestPackages = $packages;
        } elseif ($length === $bestLength) {
            $bestPackages = array_merge($bestPackages, $packages);
        }
    }

    $bestPackages = array_values(array_unique($bestPackages));

    return $bestPackages[0] ?? null;
}

/**
 * Собирает ссылки из файла на пакеты Renesans по use-инструкциям, FQCN и строковым именам классов.
 *
 * @param array<string, list<string>> $namespaceToPackages
 * @param array<string, string> $classToPackage
 * @return array<string, list<string>> целевой пакет => список локаций file:line
 */
function collectRenesansReferences(
    string $relativeFile,
    string $source,
    string $selfPackage,
    array $namespaceToPackages,
    array $classToPackage,
): array {
    $references = [];
    $register = static function (string $name, string $location) use (&$references, $selfPackage, $namespaceToPackages, $classToPackage): void {
        $target = packageForName($name, $namespaceToPackages, $classToPackage);
        if ($target === null || $target === $selfPackage) {
            return;
        }

        $references[$target][$location] = true;
    };

    $tokens = token_get_all($source);
    $count = count($tokens);
    $depth = 0;
    $expectNamespaceName = false;

    for ($i = 0; $i < $count; $i++) {
        $token = $tokens[$i];

        if (is_string($token)) {
            if ($token === '{') {
                $depth++;
            } elseif ($token === '}') {
                $depth = max(0, $depth - 1);
            }
            continue;
        }

        $id = $token[0];
        $text = $token[1];
        $line = $token[2];

        if ($expectNamespaceName) {
            if ($id === T_WHITESPACE || $id === T_COMMENT || $id === T_DOC_COMMENT) {
                continue;
            }
            $expectNamespaceName = false;
            if ($id === T_STRING || $id === T_NAME_QUALIFIED || $id === T_NAME_FULLY_QUALIFIED) {
                continue;
            }
        }

        if ($id === T_NAMESPACE) {
            $expectNamespaceName = true;
            continue;
        }

        if ($id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) {
            $depth++;
            continue;
        }

        if ($id === T_USE && $depth === 0) {
            $statement = '';
            $j = $i + 1;
            while ($j < $count) {
                $part = $tokens[$j];
                if ($part === ';') {
                    break;
                }
                $statement .= is_array($part) ? $part[1] : $part;
                $j++;
            }
            $i = $j;

            $statement = preg_replace('/\s+/', ' ', trim($statement)) ?? '';
            if (str_starts_with($statement, 'function ')) {
                $statement = substr($statement, strlen('function '));
            } elseif (str_starts_with($statement, 'const ')) {
                $statement = substr($statement, strlen('const '));
            }

            $location = "{$relativeFile}:{$line}";

            if (str_contains($statement, '{')) {
                [$prefix, $rest] = explode('{', $statement, 2);
                $prefix = rtrim(trim($prefix), '\\') . '\\';
                $rest = rtrim($rest, '}');
                foreach (explode(',', $rest) as $item) {
                    $item = trim($item);
                    if ($item === '') {
                        continue;
                    }
                    $parts = preg_split('/\s+as\s+/i', $item);
                    $name = is_array($parts) ? trim((string) $parts[0]) : $item;
                    if ($name !== '') {
                        $register($prefix . ltrim($name, '\\'), $location);
                    }
                }
                continue;
            }

            foreach (explode(',', $statement) as $item) {
                $item = trim($item);
                if ($item === '') {
                    continue;
                }
                $parts = preg_split('/\s+as\s+/i', $item);
                $name = is_array($parts) ? trim((string) $parts[0]) : $item;
                if ($name !== '') {
                    $register($name, $location);
                }
            }
            continue;
        }

        if ($id === T_NAME_FULLY_QUALIFIED || $id === T_NAME_QUALIFIED) {
            $name = ltrim($text, '\\');
            if (str_starts_with($name, 'Renesans\\')) {
                $register($name, "{$relativeFile}:{$line}");
            }
            continue;
        }

        if ($id === T_CONSTANT_ENCAPSED_STRING && strlen($text) >= 2) {
            $quote = $text[0];
            if (($quote !== "'" && $quote !== '"') || substr($text, -1) !== $quote) {
                continue;
            }

            $inner = substr($text, 1, -1);
            $inner = str_replace('\\\\', '\\', $inner);
            if (str_starts_with($inner, 'Renesans\\') && preg_match('/^Renesans\\\\[A-Za-z0-9_\\\\]+$/', $inner) === 1) {
                $register($inner, "{$relativeFile}:{$line}");
            }
        }
    }

    /** @var array<string, list<string>> $normalized */
    $normalized = [];
    foreach ($references as $target => $locations) {
        $normalized[$target] = array_keys($locations);
    }

    return $normalized;
}

$classToPackage = buildClassToPackageMap($packages, $errors);

// 1. Ссылки на пакеты Renesans в src.
$totalReferences = 0;
foreach ($packages as $name => $package) {
    /** @var array<string, array<string, true>> $references */
    $references = [];

    foreach ($package['srcFiles'] as $file) {
        $source = file_get_contents($file);
        if ($source === false) {
            $errors[] = "Не удалось прочитать исходник {$file}";
            continue;
        }

        $relativeFile = str_starts_with($file, $root . '/') ? substr($file, strlen($root) + 1) : $file;
        foreach (collectRenesansReferences($relativeFile, $source, $name, $namespaceToPackages, $classToPackage) as $target => $locations) {
            foreach ($locations as $location) {
                $references[$target][$location] = true;
            }
        }
    }

    foreach ($references as $target => $locations) {
        $totalReferences++;
        if (isset($package['require'][$target])) {
            continue;
        }

        // Пакет-фасад (type=metapackage, например renesans/http) устанавливает свои
        // зависимости, поэтому его require покрывает ссылки на них для BC-потребителей.
        $satisfiedByMetapackage = false;
        foreach (array_keys($package['require']) as $requiredDependency) {
            $requiredPackage = $packages[$requiredDependency] ?? null;
            if ($requiredPackage !== null && $requiredPackage['type'] === 'metapackage' && isset($requiredPackage['require'][$target])) {
                $satisfiedByMetapackage = true;
                break;
            }
        }
        if ($satisfiedByMetapackage) {
            continue;
        }

        $reason = $optionalReferenceAllowlist[$name][$target] ?? null;
        if ($reason !== null) {
            if (!isset($package['suggest'][$target])) {
                $errors[] = "Пакет {$name}: цель {$target} в allowlist опциональных ссылок, но отсутствует в suggest ({$reason})";
            }
            continue;
        }

        $sample = implode(', ', array_slice(array_keys($locations), 0, 3));
        $errors[] = "Пакет {$name}: есть ссылки на {$target} ({$sample}), но {$target} не указан в require";
    }
}

// Проверка устаревших записей allowlist.
foreach ($optionalReferenceAllowlist as $packageName => $targets) {
    if (!isset($packages[$packageName])) {
        $warnings[] = "Allowlist ссылается на несуществующий пакет {$packageName}";
        continue;
    }

    foreach ($targets as $target => $reason) {
        if (isset($packages[$packageName]['require'][$target])) {
            $warnings[] = "Allowlist для {$packageName} -> {$target} устарел: зависимость уже в require";
        }
        if (!isset($packages[$packageName]['suggest'][$target])) {
            $warnings[] = "Allowlist для {$packageName} -> {$target} не подкреплён записью в suggest ({$reason})";
        }
    }
}

// 1b. Ссылки на пакеты Renesans в тестах и тестовые dev-зависимости.
$totalTestReferences = 0;
foreach ($packages as $name => $package) {
    if ($package['testFiles'] === []) {
        continue;
    }

    if (!$package['hasAutoloadDev']) {
        $errors[] = "Пакет {$name}: есть каталог tests, но не объявлен autoload-dev.psr-4";
    }

    if (!isset($package['require']['phpunit/phpunit']) && !isset($package['requireDev']['phpunit/phpunit'])) {
        $errors[] = "Пакет {$name}: есть тесты, но phpunit/phpunit не указан в require или require-dev";
    }

    /** @var array<string, array<string, true>> $testReferences */
    $testReferences = [];

    foreach ($package['testFiles'] as $file) {
        $source = file_get_contents($file);
        if ($source === false) {
            $errors[] = "Не удалось прочитать тест {$file}";
            continue;
        }

        $relativeFile = str_starts_with($file, $root . '/') ? substr($file, strlen($root) + 1) : $file;
        foreach (collectRenesansReferences($relativeFile, $source, $name, $namespaceToPackages, $classToPackage) as $target => $locations) {
            foreach ($locations as $location) {
                $testReferences[$target][$location] = true;
            }
        }
    }

    foreach ($testReferences as $target => $locations) {
        $totalTestReferences++;

        if (isset($package['require'][$target]) || isset($package['requireDev'][$target])) {
            continue;
        }

        $reason = $testReferenceAllowlist[$name][$target] ?? null;
        if ($reason !== null) {
            $warnings[] = "Тестовая зависимость {$name} -> {$target} разрешена исключением: {$reason}";
            continue;
        }

        $sample = implode(', ', array_slice(array_keys($locations), 0, 3));
        $errors[] = "Пакет {$name}: тесты ссылаются на {$target} ({$sample}), но {$target} не указан в require или require-dev";
    }
}

foreach ($testReferenceAllowlist as $packageName => $targets) {
    if (!isset($packages[$packageName])) {
        $warnings[] = "Test allowlist ссылается на несуществующий пакет {$packageName}";
        continue;
    }

    foreach ($targets as $target => $reason) {
        if (isset($packages[$packageName]['require'][$target]) || isset($packages[$packageName]['requireDev'][$target])) {
            $warnings[] = "Test allowlist для {$packageName} -> {$target} устарел: зависимость уже объявлена ({$reason})";
        }
    }
}

// 2. Расширения PHP.
$totalExtensions = 0;
foreach ($packages as $name => $package) {
    /** @var array<string, array<string, true>> $usedExtensions */
    $usedExtensions = [];
    /** @var array<string, array<string, true>> $unguardedExtensions */
    $unguardedExtensions = [];

    foreach ($package['srcFiles'] as $file) {
        $rawSource = file_get_contents($file);
        if ($rawSource === false) {
            continue;
        }

        $code = stripCommentsAndStrings($rawSource);
        $relativeFile = str_starts_with($file, $root . '/') ? substr($file, strlen($root) + 1) : $file;

        foreach ($extensionRules as $extension => $rules) {
            foreach ($rules as $rule) {
                $matches = preg_match_all($rule['pattern'], $code, $found);
                if ($matches === false || $matches === 0) {
                    continue;
                }

                /** @var array<string, true> $symbols */
                $symbols = [];
                foreach ($found[1] as $symbol) {
                    $symbols[$symbol] = true;
                }

                foreach (array_keys($symbols) as $symbol) {
                    $usedExtensions[$extension][$symbol] = true;
                    if (!isExtensionSymbolGuarded($rawSource, $extension, $symbol, $rule['kind'])) {
                        $unguardedExtensions[$extension]["{$relativeFile} ({$symbol})"] = true;
                    }
                }
            }
        }
    }

    foreach ($usedExtensions as $extension => $symbols) {
        $totalExtensions++;
        $requireKey = "ext-{$extension}";
        $declaredInRequire = isset($package['require'][$requireKey]);
        $declaredInSuggest = isset($package['suggest'][$requireKey]);
        $hasUnguarded = isset($unguardedExtensions[$extension]);

        if ($declaredInRequire) {
            continue;
        }

        $sample = implode(', ', array_slice(array_keys($symbols), 0, 4));

        if ($declaredInSuggest) {
            if ($hasUnguarded) {
                $locations = implode(', ', array_slice(array_keys($unguardedExtensions[$extension]), 0, 3));
                $errors[] = "Пакет {$name}: {$requireKey} указан только в suggest, но используется без проверки доступности ({$locations})";
            }
            continue;
        }

        $hint = $hasUnguarded
            ? 'добавьте в require'
            : 'добавьте в require или в suggest с guard-проверкой';
        $errors[] = "Пакет {$name}: используется {$requireKey} ({$sample}), но расширение не объявлено; {$hint}";
    }
}

// 3. Циклы в графе require между renesans-пакетами.
/** @var array<string, list<string>> $graph */
$graph = [];
foreach ($packages as $name => $package) {
    $graph[$name] = [];
    foreach (array_keys($package['require']) as $dependency) {
        if (!str_starts_with($dependency, 'renesans/')) {
            continue;
        }
        if (!isset($packages[$dependency])) {
            $errors[] = "Пакет {$name}: require содержит неизвестный пакет {$dependency}";
            continue;
        }
        $graph[$name][] = $dependency;
    }
    sort($graph[$name]);
}

$seenCycles = [];
$visit = static function (string $node, array $stack) use (&$visit, &$seenCycles, $graph, &$errors): void {
    foreach ($graph[$node] ?? [] as $dependency) {
        $index = array_search($dependency, $stack, true);
        if (is_int($index)) {
            $cycle = array_slice($stack, $index);
            $cycle[] = $dependency;
            $minPosition = 0;
            $minValue = $cycle[0];
            foreach ($cycle as $position => $value) {
                if ($position > 0 && $value < $minValue) {
                    $minValue = $value;
                    $minPosition = $position;
                }
            }
            $rotated = array_merge(array_slice($cycle, $minPosition, -1), array_slice($cycle, 0, $minPosition), [$cycle[$minPosition]]);
            $key = implode(' -> ', $rotated);
            if (!isset($seenCycles[$key])) {
                $seenCycles[$key] = true;
                $errors[] = 'Циклическая зависимость пакетов: ' . $key;
            }
            continue;
        }

        if (!isset($graph[$dependency])) {
            continue;
        }

        $visit($dependency, [...$stack, $dependency]);
    }
};

foreach (array_keys($packages) as $packageName) {
    $visit($packageName, [$packageName]);
}

// 4. Слои: новые зависимости на application/console.
$knownLayerViolations = [];
$restrictedTargets = ['renesans/application', 'renesans/console'];

foreach ($packages as $name => $package) {
    if (in_array($name, $layerIntegrationPackages, true)) {
        continue;
    }

    foreach ($restrictedTargets as $target) {
        if (!isset($package['require'][$target])) {
            continue;
        }

        $reason = $layerBaseline[$name][$target] ?? null;
        if ($reason !== null) {
            $knownLayerViolations[] = "{$name} -> {$target}: {$reason}";
            continue;
        }

        $errors[] = "Регрессия слоёв: пакет {$name} зависит от {$target}; перенесите ServiceProvider/Command в отдельный пакет или обоснуйте baseline";
    }
}

foreach ($layerBaseline as $packageName => $targets) {
    if (!isset($packages[$packageName])) {
        $warnings[] = "Layer baseline ссылается на несуществующий пакет {$packageName}";
        continue;
    }
    foreach ($targets as $target => $reason) {
        if (!isset($packages[$packageName]['require'][$target])) {
            $warnings[] = "Layer baseline для {$packageName} -> {$target} устарел: зависимости больше нет ({$reason})";
        }
    }
}

// Вывод результатов.
echo "Проверка зависимостей пакетов: пакетов=" . count($packages)
    . ", ссылок между пакетами={$totalReferences}, тестовых ссылок={$totalTestReferences}, использований расширений={$totalExtensions}\n";

if ($knownLayerViolations !== []) {
    echo "Известные нарушения слоёв (baseline, не блокируют проверку):\n";
    foreach ($knownLayerViolations as $violation) {
        echo "  - {$violation}\n";
    }
}

if ($warnings !== []) {
    echo "Предупреждения:\n";
    foreach ($warnings as $warning) {
        echo "  - {$warning}\n";
    }
}

if ($errors !== []) {
    fwrite(STDERR, "Найдены ошибки зависимостей пакетов (" . count($errors) . "):\n");
    foreach ($errors as $error) {
        fwrite(STDERR, "  - {$error}\n");
    }
    exit(1);
}

echo "Зависимости пакетов корректны.\n";
exit(0);
