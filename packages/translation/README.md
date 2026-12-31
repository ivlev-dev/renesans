# Renesans Translation

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

Переводы с каталогами (в памяти, JSON/PHP-файлы, БД через адаптер), fallback-локалью, плейсхолдерами, склонениями, согласованием `Accept-Language`, PSR-15 middleware выбора локали и адаптером для сообщений валидации.

Пространство имён: `Renesans\Translation`.

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/translation":"0.1.0"}}}'
composer require renesans/translation:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

Для `Middleware\LocaleMiddleware` (PSR-15) и работы с PSR-7 запросами/ответами добавьте публичные зависимости из Packagist:

```bash
composer require psr/http-message psr/http-server-middleware psr/http-server-handler
```

Для корутинно-изолированной локали рекомендуется подключить `renesans/coroutine` из того же path-репозитория (версия `0.1.0`); пакет использует его опционально (если класс `Renesans\Coroutine\Coroutine` доступен), а без него применяет стек областей для последовательных запросов.

## Быстрый старт

```php
use Renesans\Translation\Catalogs\ArrayCatalog;
use Renesans\Translation\Translator;

$translator = new Translator(
    new ArrayCatalog([
        'en' => [
            'greeting' => 'Hello, :name!',
            'nested' => ['title' => 'Dashboard'],
            'apples' => 'one: :count apple|other: :count apples',
        ],
        'ru' => [
            'greeting' => 'Привет, {name}!',
            'apples' => 'one: :count яблоко|few: :count яблока|many: :count яблок|other: :count яблока',
        ],
    ]),
    locale: 'en',
    fallbackLocale: 'en',
);

$translator->setLocale('ru');
$translator->translate('greeting', ['name' => 'Иван']); // Привет, Иван!
$translator->translate('nested.title');                   // Dashboard (fallback en)
$translator->has('nested.title');                         // true
$translator->getLocale();                                 // ru
$translator->setFallbackLocale(null);
$translator->getFallbackLocale();                         // null
$translator->availableLocales();                          // ['en', 'ru']
```

Плейсхолдеры: `:name` и `{name}` (имена `[A-Za-z_][A-Za-z0-9_.-]*` для `{}`, `[A-Za-z_][A-Za-z0-9_]*` для `:`). Поддерживаются `string`, `int`, `float`, `bool` (`true` → `1`, `false` → `''`), `Stringable`, `null` (→ пустая строка). Неизвестный плейсхолдер остаётся как есть; неподдерживаемое значение бросает `TranslationException`.

Если ключ не найден ни в текущей локали, ни в fallback — возвращается сам ключ. Ключи ищутся напрямую (flat key, включая точки) и вложенно через dot notation.

## Локаль в запросе и корутине

`Translator` поддерживает изолированные области локали, не меняя глобальную базовую локаль:

```php
$scoped = $translator->withLocale('ru'); // независимая копия Translator
$translator->getBaseLocale();            // базовая локаль, игнорируя scope
$translator->getLocale();                // активная локаль с учётом scope

$result = $translator->runWithLocale('ru', static function () use ($translator): string {
    // внутри callback/запроса/корутины активна ru
    return $translator->translate('greeting', ['name' => 'Иван']);
});

// после callback (в том числе при исключении) предыдущая локаль восстановлена
```

- `withLocale(string $locale): self` возвращает копию с другой базовой локалью; исходный экземпляр не меняется.
- `runWithLocale(string $locale, callable $callback): mixed` устанавливает локаль только на время callback и всегда восстанавливает предыдущее значение (включая `finally` при исключении). Вложенные вызовы поддерживаются.
- Внутри корутины (если установлен `renesans/coroutine`) override хранится в `WeakMap` по текущему объекту `Coroutine`, поэтому параллельные корутины с одним общим `Translator` видят каждая свою локаль. Вне корутин используется стек областей (безопасно для последовательных запросов и вложенных вызовов).
- Внутри корутины `setLocale()` всегда сохраняет локаль в coroutine-local `WeakMap` (не меняя базовую `getBaseLocale()`), в том числе без активного `runWithLocale()`; вне корутин `setLocale()` вне scope меняет базовую локаль (совместимость API), а внутри активного scope — только локаль текущего запроса/стека.
- Если обработчик порождает отдельные дочерние корутины, передавайте им request-scoped экземпляр `$request->getAttribute('translator')` или явно оборачивайте работу в `runWithLocale()`.

## Каталоги

`CatalogInterface`: `get(string $locale, string $key): ?string`, `has()`, `locales(): list<string>`.

- `Catalogs\ArrayCatalog(array $catalogs)` — каталоги в памяти; `set(string $locale, array $messages)`.
- `Catalogs\JsonFileCatalog(string $root)` — ленивая загрузка `<root>/<locale>.json` с кешем; `clear()` сбрасывает кеш. Некорректный JSON или структура → `InvalidCatalogException`.
- `Catalogs\PhpFileCatalog(string $root)` — ленивая загрузка `<root>/<locale>.php` (файл должен вернуть массив); `clear()`.
- `Catalogs\DatabaseCatalog(DatabaseCatalogInterface|callable $source, array $locales = [])` — ленивая загрузка из произвольного источника (БД, API) через интерфейс или callable; `clear()`.

Значения каталога — только строки или вложенные массивы строк. Локаль должна соответствовать `[A-Za-z0-9_-]+`. Отсутствующий файл локали — не ошибка (`null`).

### DatabaseCatalog без зависимости от БД

[`DatabaseCatalogInterface`](src/DatabaseCatalogInterface.php) описывает источник:

```php
namespace Renesans\Translation;

interface DatabaseCatalogInterface
{
    /** @return array<string, mixed>|null */
    public function load(string $locale): ?array;

    /** @return list<string> */
    public function locales(): array;
}
```

Пример адаптера на PDO (таблица `translations(locale, key, value)`, ключи могут быть плоскими `validation.required`):

```php
use PDO;
use Renesans\Translation\Catalogs\DatabaseCatalog;
use Renesans\Translation\CatalogHelper;
use Renesans\Translation\DatabaseCatalogInterface;
use Renesans\Translation\Translator;

final class PdoDatabaseCatalog implements DatabaseCatalogInterface
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function load(string $locale): ?array
    {
        $stmt = $this->pdo->prepare('SELECT "key", "value" FROM translations WHERE locale = :locale');
        $stmt->execute(['locale' => $locale]);
        $rows = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);

        return $rows === [] ? null : CatalogHelper::normalize($rows, $locale);
    }

    public function locales(): array
    {
        return $this->pdo->query('SELECT DISTINCT locale FROM translations ORDER BY locale')
            ->fetchAll(PDO::FETCH_COLUMN);
    }
}

$catalog = new DatabaseCatalog(new PdoDatabaseCatalog($pdo));
$translator = new Translator($catalog, 'en', 'en');
```

Callable-вариант и явный список локалей:

```php
$catalog = new DatabaseCatalog(
    static function (string $locale): ?array {
        return match ($locale) {
            'en' => ['greeting' => 'Hello'],
            'ru' => ['greeting' => 'Привет'],
            default => null,
        };
    },
    ['en', 'ru'],
);
```

`DatabaseCatalog` кеширует загруженные локали в памяти (`clear()` сбрасывает), проверяет локаль и структуру через `CatalogHelper::normalize()`. Callable должен вернуть массив или `null`, иначе — `InvalidCatalogException`. Ошибки БД в адаптере можно обернуть в `InvalidCatalogException`/`TranslationException`.

## Склонения и выбор вариантов

`translateChoice(string $key, int|float $number, array $replace = [], ?string $locale = null)` (алиас `transChoice`). Автоматически подставляет `:count`/`{count}` (явная замена `count` перезаписывается числом).

Поддерживаются два синтаксиса:

### 1. Явные интервалы

Сегменты через `|`, каждый начинается с `{...}` или `[...]`:

- `{N}` — точное число;
- `[a,b]` — включительный интервал;
- `[a,*]` / `[*,b]` — открытая верхняя/нижняя граница;
- число может быть отрицательным и дробным (`-1`, `1.5`).

```
{0} Нет товаров|[1,4] :count товара|[5,*] :count товаров
```

Правила проверяются по порядку; берётся первое подходящее. Если ничего не подошло — последний сегмент.

### 2. Категории множественного числа

Все сегменты имеют вид `категория: текст`, категории: `zero`, `one`, `two`, `few`, `many`, `other`.

```
one: :count apple|other: :count apples
```

Категория выбирается `Pluralizer::category($locale, $number)`:

- `ru`, `uk`, `be`: `one` (`1, 21, ...`), `few` (`2-4, 22-24, ...`), `many` (`0, 5-20, 25-30, ...`), для дробных — `other`;
- `pl`: `one`, `few`, `many`, дробные — `other`;
- `fr`: `one` для `< 2`, иначе `other`;
- `ja`, `zh`, `ko`, `th`, `vi`, `id`, `ms`, `tr`: всегда `other`;
- остальные (включая `en`, `de`): `one` при `abs($number) === 1.0`, иначе `other`.

Если выбранной категории нет — берётся `other`, затем последний вариант. Шаблон без распознанных правил возвращается как есть (после замены плейсхолдеров).

## LocaleNegotiator

```php
use Renesans\Translation\LocaleNegotiator;

$negotiator = new LocaleNegotiator();
$negotiator->negotiate('en;q=0.7, ru;q=0.9', ['en', 'ru']); // ru
$negotiator->negotiate('pt', ['en', 'pt-BR']);               // pt-BR
$negotiator->negotiate('es', ['en', 'ru'], 'ru');            // ru (default)
$negotiator->negotiate('*', ['en', 'ru'], 'en');             // en
$negotiator->parse('en-US;q=0.8, ru;q=1.0');                 // ['ru' => 1.0, 'en-us' => 0.8]
```

Поддерживаются q-values (0..1, сортировка по убыванию, `q=0` игнорируется), регистронезависимое точное совпадение, совпадение по primary subtag (`pt` ↔ `pt-BR`), `*` и default. Если совпадений нет и default не задан — возвращается первый поддерживаемый или `null` для пустого списка.

## PSR-15 middleware выбора локали

[`Middleware\LocaleMiddleware`](src/Middleware/LocaleMiddleware.php) реализует `Psr\Http\Server\MiddlewareInterface`:

```php
use Renesans\Translation\Middleware\LocaleMiddleware;

$middleware = new LocaleMiddleware(
    translator: $translator,
    defaultLocale: 'en',          // иначе используется текущая локаль Translator
    attribute: 'locale',          // имя атрибута запроса с выбранной локалью
    queryParameter: '_locale',    // опционально: явный выбор через query
    cookieName: 'locale',         // опционально: явный выбор через cookie
    translatorAttribute: 'translator', // опционально: request-scoped клон Translator; null отключает
);

// в PSR-15 pipeline:
$response = $middleware->process($request, $handler);
```

Порядок выбора:

1. query-параметр (если `queryParameter` задан);
2. cookie (если `cookieName` задан);
3. заголовок `Accept-Language`, разбираемый `LocaleNegotiator`.

Поддерживаемые локали берутся из `$translator->availableLocales()`. Явный query/cookie, не совпавший с поддерживаемой локалью, игнорируется и выбор переходит к следующему источнику. Если ничего не подошло — используется `defaultLocale` или текущая локаль `Translator`.

Middleware **не мутирует глобальную локаль** общего `Translator`: negotiated-локаль передаётся в `$translator->runWithLocale($locale, ...)` на время обработки запроса и восстанавливается после ответа/исключения. Дополнительно в запрос кладутся атрибуты:

```php
$locale = $request->getAttribute('locale', 'en');
$requestTranslator = $request->getAttribute('translator'); // Translator::withLocale($locale)

// В контроллере/валидации/сервисах, использующих общий Translator:
$translator->translate('greeting'); // уже с локалью текущего запроса/корутины
```

Параллельные корутины/запросы с разными `Accept-Language` используют один `Translator`, но получают независимые локальные значения (через `WeakMap` по текущей корутине или стек областей вне корутин). После завершения запроса `getLocale()` и `getBaseLocale()` возвращаются к исходным значениям. Для корутинной изоляции рекомендуется установить `renesans/coroutine` (пакет `renesans/translation` использует его опционально, если класс доступен).

## Перевод сообщений валидации

`Renesans\Validation\Validator` принимает `MessageTranslatorInterface` или callable. Адаптер [`ValidationTranslator`](src/ValidationTranslator.php) превращает `Translator` в callable и ищет ключи под префиксом `validation.`:

```php
use Renesans\Translation\Catalogs\ArrayCatalog;
use Renesans\Translation\Translator;
use Renesans\Translation\ValidationTranslator;
use Renesans\Validation\Validator;

$translator = new Translator(new ArrayCatalog([
    'en' => [
        'validation' => [
            'required' => 'The :field field is required.',
            'email' => 'The :field field must be a valid email address.',
            'items' => 'one: :count item for :field|other: :count items for :field',
        ],
    ],
    'ru' => [
        'validation' => [
            'required' => 'Поле :field обязательно.',
            'email' => 'Поле :field должно быть корректным email.',
            'length' => 'Поле :field: длина от :min до :max (сейчас :length).',
            'unique' => 'Значение :field уже занято в :resource.:column.',
        ],
    ],
]), 'ru', 'en');

$validationTranslator = new ValidationTranslator($translator);

$validator = new Validator(
    translator: $validationTranslator,
    presenceChecker: $checker, // для Exists/Unique
);
```

Возможности адаптера:

- `__invoke(string $key, array $replace = []): ?string` — callable для `Validator`; принимает ключ с префиксом (`validation.required`) и без (`required`);
- `translate(string $key, array $replace = []): ?string`;
- `translateChoice(string $key, int|float $number, array $replace = []): ?string` — для сообщений с множественным числом (`validation.items` и т.п.);
- если ключ не найден (с учётом fallback-локали) — возвращает `null`, и валидатор подставляет встроенное английское сообщение;
- кастомные `message` в атрибутах валидации не переводятся.

Поддерживаемые ключи и параметры (`field`, `value`, `min`, `max`, `length`, `count`, `choices`, `pattern`, `format`, `resource`, `column`, `otherField`, `otherValue`, `confirmedField`, `maxSize`, `maxBytes`, `size`, `filename`, `mimes`, `allowZero` и др.) описаны в `packages/validation/README.md`. Каталог валидации можно хранить и в БД через `DatabaseCatalog`.

Пакеты не создают жёсткого цикла зависимостей: `renesans/translation` не требует `renesans/validation`, а `renesans/validation` не требует `renesans/translation` — интеграция выполняется через callable/интерфейс `MessageTranslatorInterface`. Пакет валидации в приложении подключает `ValidationTranslator` (или собственный `MessageTranslatorInterface`/callable).

## Исключения

`TranslationException` (базовое), `InvalidCatalogException`.
