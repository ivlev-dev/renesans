# Renesans Translation

Переводы с каталогами, fallback-локалью, плейсхолдерами, склонениями и согласованием `Accept-Language`.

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

## Каталоги

`CatalogInterface`: `get(string $locale, string $key): ?string`, `has()`, `locales(): list<string>`.

- `Catalogs\ArrayCatalog(array $catalogs)` — каталоги в памяти; `set(string $locale, array $messages)`.
- `Catalogs\JsonFileCatalog(string $root)` — ленивая загрузка `<root>/<locale>.json` с кешем; `clear()` сбрасывает кеш. Некорректный JSON или структура → `InvalidCatalogException`.
- `Catalogs\PhpFileCatalog(string $root)` — ленивая загрузка `<root>/<locale>.php` (файл должен вернуть массив); `clear()`.

Значения каталога — только строки или вложенные массивы строк. Локаль должна соответствовать `[A-Za-z0-9_-]+`. Отсутствующий файл локали — не ошибка (`null`).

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

## Исключения

`TranslationException` (базовое), `InvalidCatalogException`.
