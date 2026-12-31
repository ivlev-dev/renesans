#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Проверка и синхронизация версий релиза монорепозитория Renesans.
 *
 * Проверяет:
 *  - SemVer 2.0-тег вида vX.Y.Z[-pre][+build];
 *  - repositories[].options.versions в composer.json, skeleton/composer.json и
 *    benchmarks/composer.json (все renesans/* равны полной версии из тега без v);
 *  - внутренние зависимости renesans/* в require/require-dev корневого,
 *    skeleton, benchmarks и всех packages/<pkg>/composer.json (constraint
 *    ^<version> или точное значение <version>);
 *  - баннеры `git-тег монорепозитория \`v<version>\`` в packages/<pkg>/README.md;
 *  - наличие раздела `## [<version>]` в CHANGELOG.md.
 *
 * Использование:
 *   php scripts/check-release-version.php --tag=v0.1.0
 *   php scripts/check-release-version.php --tag=v0.1.0 --write
 *   php scripts/check-release-version.php --set=0.2.0
 *   php scripts/check-release-version.php --help
 *
 * Код выхода: 0 — нарушений нет, 1 — найдены нарушения или ошибка.
 */

// Строгий SemVer 2.0: без ведущих нулей в core/pre-release и пустых идентификаторов.
const RELEASE_SEMVER_CORE = '(?:0|[1-9]\d*)\.(?:0|[1-9]\d*)\.(?:0|[1-9]\d*)';
const RELEASE_SEMVER_PRERELEASE_ID = '(?:0|[1-9]\d*|[0-9A-Za-z-]*[A-Za-z-][0-9A-Za-z-]*)';
const RELEASE_SEMVER_BUILD_ID = '[0-9A-Za-z-]+';
const RELEASE_SEMVER_SUFFIX = '(?:-' . RELEASE_SEMVER_PRERELEASE_ID . '(?:\.' . RELEASE_SEMVER_PRERELEASE_ID . ')*)?(?:\+' . RELEASE_SEMVER_BUILD_ID . '(?:\.' . RELEASE_SEMVER_BUILD_ID . ')*)?';
const RELEASE_TAG_PATTERN = '/^v(?<version>' . RELEASE_SEMVER_CORE . RELEASE_SEMVER_SUFFIX . ')$/';
const RELEASE_VERSION_PATTERN = '/^' . RELEASE_SEMVER_CORE . RELEASE_SEMVER_SUFFIX . '$/';
const RELEASE_INTERNAL_PREFIX = 'renesans/';

/**
 * Манифесты с repositories[].options.versions; значение — должны ли они
 * перечислять все пакеты из packages/*.
 *
 * @var array<string, bool>
 */
const RELEASE_VERSION_MANIFESTS = [
    'composer.json' => true,
    'skeleton/composer.json' => true,
    'benchmarks/composer.json' => false,
];

final class ReleaseVersionCheckException extends RuntimeException
{
}

/**
 * @param array<int, mixed> $argv
 * @return array{tag:?string, version:string, write:bool, help:bool}
 */
function parseReleaseVersionOptions(array $argv): array
{
    $tag = null;
    $set = null;
    $write = false;
    $help = false;

    foreach (array_slice($argv, 1) as $argument) {
        if (!is_string($argument)) {
            throw new ReleaseVersionCheckException('Аргументы должны быть строками');
        }

        if ($argument === '--help' || $argument === '-h') {
            $help = true;
            continue;
        }

        if ($argument === '--write') {
            $write = true;
            continue;
        }

        if (str_starts_with($argument, '--tag=')) {
            $value = substr($argument, 6);

            if ($value === '') {
                throw new ReleaseVersionCheckException('Пустое значение --tag');
            }

            if ($tag !== null) {
                throw new ReleaseVersionCheckException('Опция --tag указана несколько раз');
            }

            $tag = $value;
            continue;
        }

        if (str_starts_with($argument, '--set=')) {
            $value = substr($argument, 6);

            if ($value === '') {
                throw new ReleaseVersionCheckException('Пустое значение --set');
            }

            if ($set !== null) {
                throw new ReleaseVersionCheckException('Опция --set указана несколько раз');
            }

            $set = $value;
            continue;
        }

        throw new ReleaseVersionCheckException('Неизвестная опция: ' . $argument);
    }

    if ($help) {
        return ['tag' => null, 'version' => '', 'write' => false, 'help' => true];
    }

    if ($tag !== null && $set !== null) {
        throw new ReleaseVersionCheckException('Нельзя одновременно указывать --tag и --set');
    }

    if ($tag === null && $set === null) {
        throw new ReleaseVersionCheckException(
            'Укажите --tag=vX.Y.Z[-pre][+build] для проверки/синхронизации релиза '
            . 'или --set=X.Y.Z[-pre][+build] для бампа версии',
        );
    }

    if ($tag !== null) {
        if (preg_match(RELEASE_TAG_PATTERN, $tag, $matches) !== 1) {
            throw new ReleaseVersionCheckException(
                'Тег должен иметь формат SemVer 2.0 vX.Y.Z с опциональными pre-release/build: ' . $tag,
            );
        }

        $version = $matches['version'];

        return ['tag' => $tag, 'version' => $version, 'write' => $write, 'help' => false];
    }

    $setValue = $set;

    if (str_starts_with($setValue, 'v')) {
        $setValue = substr($setValue, 1);
    }

    if (preg_match(RELEASE_VERSION_PATTERN, $setValue) !== 1) {
        throw new ReleaseVersionCheckException(
            'Версия в --set должна иметь формат SemVer 2.0 X.Y.Z с опциональными pre-release/build: ' . $set,
        );
    }

    // --set задаёт бамп и по умолчанию включает запись (эквивалент --write).
    return ['tag' => null, 'version' => $setValue, 'write' => true, 'help' => false];
}

function printReleaseVersionHelp(): void
{
    echo <<<'TXT'
Использование:
  php scripts/check-release-version.php --tag=vX.Y.Z[-pre][+build] [--write]
  php scripts/check-release-version.php --set=X.Y.Z[-pre][+build] [--write]
  php scripts/check-release-version.php --help

Опции:
  --tag=TAG    Git-тег SemVer 2.0 с префиксом v: v0.1.0, v0.1.0-rc.1,
               v0.1.0+build.5, v0.1.0-rc.1+build.5. Без --write выполняется
               только read-only проверка состояния репозитория.
  --set=VER    Версия SemVer 2.0 без префикса v (префикс v допускается и
               отбрасывается), например --set=0.2.0. Включает режим записи
               (эквивалент --write) и после обновления запускает проверку.
  --write      Разрешить запись при использовании --tag: обновить манифесты
               и баннеры packages/*/README.md под версию из тега.
  --help, -h   Показать эту справку.

Проверки (версия = тег без ведущего v, включая pre-release/build):
  - repositories[].options.versions в composer.json, skeleton/composer.json и
    benchmarks/composer.json: все renesans/* равны версии (например, для тега
    v0.1.0-rc.1 — 0.1.0-rc.1); root и skeleton перечисляют все пакеты
    packages/*, а внутренние зависимости benchmarks имеют запись в versions.
  - Внутренние зависимости renesans/* в require/require-dev root, skeleton,
    benchmarks и всех packages/*/composer.json: constraint равен ^<version>
    или точно <version> (для v0.1.0-rc.1 допустимы ^0.1.0-rc.1 и 0.1.0-rc.1).
  - packages/*/README.md: баннер `git-тег монорепозитория `v<version>``
    (если баннера нет — хотя бы отдельная строка с v<version>).
  - CHANGELOG.md: есть раздел `## [<version>]`.
  - --write обновляет options.versions, внутренние constraint'ы (сохраняя
    ^ или точное закрепление) и баннеры README, но не создаёт раздел
    CHANGELOG.md; итоговая проверка всё равно выполняется, поэтому без
    раздела CHANGELOG.md код выхода останется 1.

Код выхода: 0 — проверки пройдены, 1 — нарушения или ошибка.
TXT;
}

/**
 * @return array<string, string> имя пакета => относительный путь к composer.json
 */
function discoverReleasePackages(string $root): array
{
    $manifestPaths = glob($root . '/packages/*/composer.json');

    if ($manifestPaths === false) {
        $manifestPaths = [];
    }

    sort($manifestPaths);

    if ($manifestPaths === []) {
        throw new ReleaseVersionCheckException('Не найдены packages/*/composer.json');
    }

    $packages = [];

    foreach ($manifestPaths as $manifestPath) {
        $relativePath = relativePath($root, $manifestPath);
        $manifest = loadJsonManifest($manifestPath, $relativePath);
        $name = $manifest->name ?? null;

        if (!is_string($name) || !str_starts_with($name, RELEASE_INTERNAL_PREFIX)) {
            throw new ReleaseVersionCheckException(
                sprintf('%s: поле name должно начинаться с %s', $relativePath, RELEASE_INTERNAL_PREFIX),
            );
        }

        if (isset($packages[$name])) {
            throw new ReleaseVersionCheckException(
                sprintf('%s: пакет %s уже объявлен в %s', $relativePath, $name, $packages[$name]),
            );
        }

        $packages[$name] = $relativePath;
    }

    ksort($packages);

    return $packages;
}

function relativePath(string $root, string $path): string
{
    $normalizedRoot = rtrim(str_replace('\\', '/', $root), '/');
    $normalizedPath = str_replace('\\', '/', $path);

    if (str_starts_with($normalizedPath, $normalizedRoot . '/')) {
        return substr($normalizedPath, strlen($normalizedRoot) + 1);
    }

    return $normalizedPath;
}

function loadJsonManifest(string $path, string $relativePath): stdClass
{
    $raw = file_get_contents($path);

    if ($raw === false) {
        throw new ReleaseVersionCheckException(sprintf('%s: не удалось прочитать файл', $relativePath));
    }

    return decodeJsonManifest($raw, $relativePath);
}

function decodeJsonManifest(string $raw, string $relativePath): stdClass
{
    try {
        $data = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        throw new ReleaseVersionCheckException(
            sprintf('%s: некорректный JSON: %s', $relativePath, $exception->getMessage()),
        );
    }

    if (!$data instanceof stdClass) {
        throw new ReleaseVersionCheckException(sprintf('%s: ожидается JSON-объект', $relativePath));
    }

    return $data;
}

function encodeJsonManifest(stdClass $manifest): string
{
    $encoded = json_encode(
        $manifest,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
    );

    return $encoded . "\n";
}

function describeValue(mixed $value): string
{
    if (is_string($value)) {
        return $value;
    }

    $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    return $encoded === false ? get_debug_type($value) : $encoded;
}

/**
 * @param array<string, string> $packages
 * @param list<string> $errors
 * @return array<string, mixed> карта name => value из repositories[].options.versions
 */
function validateVersionsManifest(
    stdClass $manifest,
    string $relativePath,
    string $version,
    array $packages,
    bool $requireAllPackages,
    array &$errors,
): array {
    $versionsMap = [];
    $wrongVersions = [];
    $unknownPackages = [];
    $foundVersionsBlock = false;
    $repositories = $manifest->repositories ?? null;

    if (is_array($repositories)) {
        foreach ($repositories as $repository) {
            if (!$repository instanceof stdClass) {
                continue;
            }

            $options = $repository->options ?? null;

            if (!$options instanceof stdClass || !property_exists($options, 'versions') || !$options->versions instanceof stdClass) {
                continue;
            }

            $foundVersionsBlock = true;

            foreach (get_object_vars($options->versions) as $name => $value) {
                if (!str_starts_with($name, RELEASE_INTERNAL_PREFIX)) {
                    continue;
                }

                $versionsMap[$name] = $value;

                if (!is_string($value) || $value !== $version) {
                    $wrongVersions[$name] = $value;
                }

                if (!array_key_exists($name, $packages)) {
                    $unknownPackages[] = $name;
                }
            }
        }
    }

    if (!$foundVersionsBlock || $versionsMap === []) {
        $errors[] = sprintf('%s: не найдены renesans/* в repositories[].options.versions', $relativePath);

        return [];
    }

    if ($wrongVersions !== []) {
        $examples = [];

        foreach (array_slice($wrongVersions, 0, 3, true) as $name => $value) {
            $examples[] = $name . '=' . describeValue($value);
        }

        $errors[] = sprintf(
            '%s: repositories[].options.versions не совпадает с %s: %d записей (например: %s; ожидается %s)',
            $relativePath,
            $version,
            count($wrongVersions),
            implode(', ', $examples),
            $version,
        );
    }

    if ($unknownPackages !== []) {
        $errors[] = sprintf(
            '%s: repositories[].options.versions содержит неизвестные пакеты (нет packages/*/composer.json): %s',
            $relativePath,
            implode(', ', array_unique($unknownPackages)),
        );
    }

    if ($requireAllPackages) {
        $missingPackages = array_keys(array_diff_key($packages, $versionsMap));

        if ($missingPackages !== []) {
            $errors[] = sprintf(
                '%s: repositories[].options.versions не содержит пакеты: %s',
                $relativePath,
                implode(', ', $missingPackages),
            );
        }
    }

    return $versionsMap;
}

/**
 * @param array<string, mixed>|null $versionsMap
 * @param list<string> $errors
 */
function validateInternalDependencies(
    stdClass $manifest,
    string $relativePath,
    string $version,
    ?array $versionsMap,
    array &$errors,
): void {
    $caretConstraint = '^' . $version;
    $wrongDependencies = [];
    $missingVersions = [];

    foreach (['require', 'require-dev'] as $section) {
        if (!property_exists($manifest, $section)) {
            continue;
        }

        $sectionValue = $manifest->{$section};

        if (!$sectionValue instanceof stdClass) {
            $errors[] = sprintf('%s: секция %s должна быть JSON-объектом', $relativePath, $section);
            continue;
        }

        foreach (get_object_vars($sectionValue) as $name => $constraint) {
            if (!str_starts_with($name, RELEASE_INTERNAL_PREFIX)) {
                continue;
            }

            if (!is_string($constraint) || ($constraint !== $caretConstraint && $constraint !== $version)) {
                $wrongDependencies[] = $section . '.' . $name . '=' . describeValue($constraint);
            }

            if ($versionsMap !== null && $versionsMap !== [] && !array_key_exists($name, $versionsMap)) {
                $missingVersions[] = $name;
            }
        }
    }

    if ($wrongDependencies !== []) {
        $errors[] = sprintf(
            '%s: внутренние зависимости renesans/* должны иметь constraint ^%s или точный %s: %d нарушений (например: %s)',
            $relativePath,
            $version,
            $version,
            count($wrongDependencies),
            implode(', ', array_slice($wrongDependencies, 0, 3)),
        );
    }

    if ($missingVersions !== []) {
        $errors[] = sprintf(
            '%s: для внутренних зависимостей нет записей в repositories[].options.versions: %s',
            $relativePath,
            implode(', ', array_unique($missingVersions)),
        );
    }
}

/**
 * @param array<string, string> $packages
 * @param list<string> $errors
 */
function validatePackageReadmes(string $root, array $packages, string $version, array &$errors): void
{
    foreach ($packages as $relativeManifest) {
        $readmeRelative = str_replace('/composer.json', '/README.md', $relativeManifest);
        $readmePath = $root . '/' . $readmeRelative;

        if (!is_file($readmePath)) {
            $errors[] = sprintf('%s: файл не найден', $readmeRelative);
            continue;
        }

        $contents = file_get_contents($readmePath);

        if ($contents === false) {
            $errors[] = sprintf('%s: не удалось прочитать файл', $readmeRelative);
            continue;
        }

        $bannerMatches = preg_match_all('/(?:git-тег монорепозитория `)v([^`]*)`/u', $contents, $matches);

        if ($bannerMatches === false) {
            $errors[] = sprintf('%s: ошибка разбора баннера версии', $readmeRelative);
            continue;
        }

        if ($bannerMatches > 0) {
            $wrongVersions = [];

            foreach ($matches[1] as $foundVersion) {
                if ($foundVersion !== $version) {
                    $wrongVersions[] = 'v' . $foundVersion;
                }
            }

            if ($wrongVersions !== []) {
                $errors[] = sprintf(
                    '%s: баннер git-тег монорепозитория указывает %s, ожидается v%s',
                    $readmeRelative,
                    implode(', ', array_unique($wrongVersions)),
                    $version,
                );
            }

            continue;
        }

        $tokenPattern = '/(?<![0-9A-Za-z.])v' . preg_quote($version, '/') . '(?![0-9A-Za-z.+-])/u';

        if (preg_match($tokenPattern, $contents) !== 1) {
            $errors[] = sprintf(
                '%s: нет баннера `git-тег монорепозитория `v%s`` и строки с v%s',
                $readmeRelative,
                $version,
                $version,
            );
        }
    }
}

/**
 * @param list<string> $errors
 */
function validateChangelog(string $root, string $version, array &$errors): void
{
    $changelogPath = $root . '/CHANGELOG.md';

    if (!is_file($changelogPath)) {
        $errors[] = 'CHANGELOG.md: файл не найден';

        return;
    }

    $contents = file_get_contents($changelogPath);

    if ($contents === false) {
        $errors[] = 'CHANGELOG.md: не удалось прочитать файл';

        return;
    }

    $headingPattern = '/^## \[' . preg_quote($version, '/') . '\](?:\s|$)/m';

    if (preg_match($headingPattern, $contents) !== 1) {
        $errors[] = sprintf('CHANGELOG.md: нет раздела ## [%s]', $version);
    }
}

/**
 * @param array<string, string> $packages
 * @return list<string>
 */
function validateReleaseTree(string $root, string $version, array $packages): array
{
    $errors = [];

    foreach (RELEASE_VERSION_MANIFESTS as $relativePath => $requireAllPackages) {
        $path = $root . '/' . $relativePath;

        if (!is_file($path)) {
            $errors[] = sprintf('%s: файл не найден', $relativePath);
            continue;
        }

        $manifest = loadJsonManifest($path, $relativePath);
        $versionsMap = validateVersionsManifest(
            $manifest,
            $relativePath,
            $version,
            $packages,
            $requireAllPackages,
            $errors,
        );
        validateInternalDependencies($manifest, $relativePath, $version, $versionsMap, $errors);
    }

    foreach ($packages as $relativePath) {
        $path = $root . '/' . $relativePath;

        if (!is_file($path)) {
            $errors[] = sprintf('%s: файл не найден', $relativePath);
            continue;
        }

        $manifest = loadJsonManifest($path, $relativePath);
        validateInternalDependencies($manifest, $relativePath, $version, null, $errors);
    }

    validatePackageReadmes($root, $packages, $version, $errors);
    validateChangelog($root, $version, $errors);

    return $errors;
}

function updateManifestVersions(stdClass $manifest, string $version, bool &$modified): void
{
    $repositories = $manifest->repositories ?? null;

    if (!is_array($repositories)) {
        return;
    }

    foreach ($repositories as $repository) {
        if (!$repository instanceof stdClass) {
            continue;
        }

        $options = $repository->options ?? null;

        if (!$options instanceof stdClass || !property_exists($options, 'versions') || !$options->versions instanceof stdClass) {
            continue;
        }

        foreach (get_object_vars($options->versions) as $name => $value) {
            if (!str_starts_with($name, RELEASE_INTERNAL_PREFIX)) {
                continue;
            }

            if ($value !== $version) {
                $options->versions->{$name} = $version;
                $modified = true;
            }
        }
    }
}

function internalConstraintForVersion(mixed $constraint, string $version): string
{
    if (is_string($constraint) && str_starts_with($constraint, '^')) {
        return '^' . $version;
    }

    if (is_string($constraint) && preg_match(RELEASE_VERSION_PATTERN, $constraint) === 1) {
        return $version;
    }

    return '^' . $version;
}

function updateInternalDependencies(stdClass $manifest, string $version, bool &$modified): void
{
    foreach (['require', 'require-dev'] as $section) {
        if (!property_exists($manifest, $section)) {
            continue;
        }

        $sectionValue = $manifest->{$section};

        if (!$sectionValue instanceof stdClass) {
            continue;
        }

        foreach (get_object_vars($sectionValue) as $name => $constraint) {
            if (!str_starts_with($name, RELEASE_INTERNAL_PREFIX)) {
                continue;
            }

            $newConstraint = internalConstraintForVersion($constraint, $version);

            if ($newConstraint !== $constraint) {
                $sectionValue->{$name} = $newConstraint;
                $modified = true;
            }
        }
    }
}

/**
 * @param array<string, string> $packages
 * @return list<string> относительные пути изменённых файлов
 */
function synchronizeReleaseTree(string $root, string $version, array $packages): array
{
    $changed = [];
    $jsonManifests = array_merge(array_keys(RELEASE_VERSION_MANIFESTS), array_values($packages));

    foreach ($jsonManifests as $relativePath) {
        $path = $root . '/' . $relativePath;

        if (!is_file($path)) {
            continue;
        }

        $raw = file_get_contents($path);

        if ($raw === false) {
            throw new ReleaseVersionCheckException(sprintf('%s: не удалось прочитать файл', $relativePath));
        }

        $manifest = decodeJsonManifest($raw, $relativePath);
        $modified = false;

        if (array_key_exists($relativePath, RELEASE_VERSION_MANIFESTS)) {
            updateManifestVersions($manifest, $version, $modified);
        }

        updateInternalDependencies($manifest, $version, $modified);

        if (!$modified) {
            continue;
        }

        $encoded = encodeJsonManifest($manifest);

        if ($encoded === $raw) {
            continue;
        }

        if (file_put_contents($path, $encoded) === false) {
            throw new ReleaseVersionCheckException(sprintf('%s: не удалось записать файл', $relativePath));
        }

        $changed[] = $relativePath;
    }

    foreach ($packages as $relativeManifest) {
        $readmeRelative = str_replace('/composer.json', '/README.md', $relativeManifest);
        $readmePath = $root . '/' . $readmeRelative;

        if (!is_file($readmePath)) {
            continue;
        }

        $contents = file_get_contents($readmePath);

        if ($contents === false) {
            throw new ReleaseVersionCheckException(sprintf('%s: не удалось прочитать файл', $readmeRelative));
        }

        $updated = preg_replace_callback(
            '/(git-тег монорепозитория `)v[^`]*(`)/u',
            static fn (array $matches): string => $matches[1] . 'v' . $version . $matches[2],
            $contents,
        );

        if ($updated === null) {
            throw new ReleaseVersionCheckException(sprintf('%s: ошибка обновления баннера версии', $readmeRelative));
        }

        if ($updated === $contents) {
            continue;
        }

        if (file_put_contents($readmePath, $updated) === false) {
            throw new ReleaseVersionCheckException(sprintf('%s: не удалось записать файл', $readmeRelative));
        }

        $changed[] = $readmeRelative;
    }

    return $changed;
}

/**
 * @param array<int, mixed> $argv
 */
function runReleaseVersionCheck(array $argv): int
{
    $options = parseReleaseVersionOptions($argv);

    if ($options['help']) {
        printReleaseVersionHelp();

        return 0;
    }

    $root = dirname(__DIR__);
    $version = $options['version'];
    $packages = discoverReleasePackages($root);

    if ($options['write']) {
        $changed = synchronizeReleaseTree($root, $version, $packages);
        echo sprintf("Обновлено файлов: %d%s", count($changed), PHP_EOL);

        foreach ($changed as $file) {
            echo '  - ' . $file . PHP_EOL;
        }
    }

    $errors = validateReleaseTree($root, $version, $packages);

    if ($errors !== []) {
        foreach ($errors as $error) {
            fwrite(STDERR, 'FAIL: ' . $error . PHP_EOL);
        }

        fwrite(STDERR, sprintf('Найдено нарушений: %d%s', count($errors), PHP_EOL));

        return 1;
    }

    echo sprintf(
        'Release OK: версия %s подтверждена (%d манифеста с options.versions, %d пакетов, %d README, CHANGELOG.md)%s',
        $version,
        count(RELEASE_VERSION_MANIFESTS),
        count($packages),
        count($packages),
        PHP_EOL,
    );

    return 0;
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try {
        $argv = $_SERVER['argv'] ?? [];
        exit(runReleaseVersionCheck(is_array($argv) ? $argv : []));
    } catch (ReleaseVersionCheckException $exception) {
        fwrite(STDERR, 'Ошибка: ' . $exception->getMessage() . PHP_EOL);
        exit(1);
    }
}
