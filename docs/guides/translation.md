# Переводы, каталоги и локализация

Пакет: [`renesans/translation`](https://github.com/ivlev-dev/renesans/blob/main/packages/translation/README.md). Пространство имён
`Renesans\Translation`.

## Быстрый старт

```php
<?php

declare(strict_types=1);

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
$translator->translate('nested.title');                 // Dashboard (fallback en)
$translator->has('nested.title');                       // true
$translator->getLocale();                               // ru
$translator->availableLocales();                        // ['en', 'ru']
```

Плейсхолдеры `:name` и `{name}` поддерживают `string`, `int`, `float`, `bool`, `Stringable` и `null`
(→ пустая строка). Неизвестный плейсхолдер остаётся как есть, неподдерживаемое значение бросает
`TranslationException`. Если ключ не найден даже в fallback, возвращается сам ключ. Ключи ищутся как
плоские (включая точки) и вложенные через dot-notation.

## Каталоги

Интерфейс `CatalogInterface`: `get(string $locale, string $key): ?string`, `has()`,
`locales(): list<string>`.

- `Catalogs\ArrayCatalog(array $catalogs)` — каталоги в памяти, `set(locale, messages)`.
- `Catalogs\JsonFileCatalog(string $root)` — ленивая загрузка `<root>/<locale>.json` с кешем,
  `clear()` сбрасывает кеш. Ошибки JSON/структуры — `InvalidCatalogException`.
- `Catalogs\PhpFileCatalog(string $root)` — `<root>/<locale>.php`, файл должен вернуть массив.

Значения каталога — только строки или вложенные массивы строк. Локаль соответствует
`[A-Za-z0-9_-]+`; отсутствующий файл локали — не ошибка (`null`).

## Склонения

```php
$translator->translateChoice('apples', 5, ['name' => 'Иван']); // 5 яблок
$translator->transChoice('items', 2, [], 'ru');                // 2 предмета
```

`translateChoice(string $key, int|float $number, array $replace = [], ?string $locale = null)`
автоматически подставляет `:count`/`{count}`. Поддерживаются два синтаксиса:

1. **Интервалы** — сегменты через `|` с префиксом `{N}`, `[a,b]`, `[a,*]`, `[*,b]`:
   `{0} Нет товаров|[1,4] :count товара|[5,*] :count товаров`. Берётся первое подходящее правило,
   иначе последний сегмент.
2. **Категории множественного числа** — `zero:`, `one:`, `two:`, `few:`, `many:`, `other:`.
   Категория выбирается `Pluralizer::category($locale, $number)`: `ru`/`uk`/`be` — one/few/many,
   `pl` — one/few/many, `fr` — one для `< 2` иначе other, `ja`/`zh`/`ko`/`th`/`vi`/`id`/`ms`/`tr` —
   всегда `other`, остальные — `one` при `abs(number) === 1.0`. При отсутствии категории берётся
   `other`, затем последний вариант.

## Согласование языка

```php
use Renesans\Translation\LocaleNegotiator;

$negotiator = new LocaleNegotiator();
$negotiator->negotiate('en;q=0.7, ru;q=0.9', ['en', 'ru']); // ru
$negotiator->negotiate('pt', ['en', 'pt-BR']);               // pt-BR
$negotiator->negotiate('es', ['en', 'ru'], 'ru');            // ru
$negotiator->negotiate('*', ['en', 'ru'], 'en');             // en
$negotiator->parse('en-US;q=0.8, ru;q=1.0');                 // ['ru' => 1.0, 'en-us' => 0.8]
```

Поддерживаются q-values 0..1, сортировка по убыванию, `q=0` игнорируется, точное совпадение и
совпадение по primary subtag (`pt` ↔ `pt-BR`), `*` и default. Для HTTP-запроса передайте значение
заголовка `Accept-Language` (атрибут/заголовок запроса).

## Применение в приложении

Типичный поток: middleware выбирает локаль через `LocaleNegotiator` и вызывает
`$translator->setLocale($locale)`, а контроллер/сервис возвращает переведённые строки. Для
файловых каталогов удобно размещать `lang/<locale>.json` или `lang/<locale>.php` в `basePath`.

## Ограничения

- Нет ICU/CLDR-правил и плюрализации `Intl`: используется собственный `Pluralizer` и ограниченный
  набор категорий; для сложных языков проверьте правила и/или добавьте свои каталоги.
- Плейсхолдеры не поддерживают форматирование чисел/дат и вложенные выражения — только подстановку
  значений.
- Каталоги не поддерживают вложенные массивы объектов и произвольные типы значений.
- Внутри корутины `setLocale()` сохраняет локаль в coroutine-local `WeakMap` и не меняет базовую
  локаль экземпляра (`getBaseLocale()`), поэтому параллельные запросы в одном воркере изолированы;
  вне корутин используется scoped-стек (`runWithLocale()`/`withLocale()`). Глобальная локаль
  (`setLocale()` вне корутины и scope) остаётся общей для процесса; `withLocale()` возвращает
  независимую копию переводчика.

## Тесты

```bash
docker compose exec -T php ./vendor/bin/phpunit packages/translation/tests
docker compose exec -T php ./vendor/bin/phpstan analyse --memory-limit=1G packages/translation
```

## Локализация запросов и изоляция корутин

- `Middleware\LocaleMiddleware` (`Renesans\Translation\Middleware`): выбирает локаль по
  приоритету `query` → `cookie` → `Accept-Language`, fallback/defaultLocale; добавляет атрибут
  запроса `locale` и (опционально) request-scoped клон переводчика в атрибут `translator`.
- **Безопасность в корутинах:** middleware больше не вызывает глобальный `setLocale()`.
  `Translator::setLocale()` внутри корутины тоже пишет только в coroutine-local scope;
  `Translator::runWithLocale($locale, $callback)`/`withLocale($locale)` используют coroutine-local
  scope (WeakMap по текущей корутине; вне корутин — стек вызовов) с восстановлением в `finally`,
  поэтому параллельные запросы в одном воркере не перетирают локаль, а базовые
  `getBaseLocale()`/`getLocale()` после запроса остаются прежними. Для дочерних корутин
  передайте request-scoped переводчик из атрибута `translator` или оберните вызов в
  `runWithLocale()`.
- `DatabaseCatalog`/`DatabaseCatalogInterface`: каталог переводов из БД/loader-функции с
  ленивой загрузкой, кешем и `clear()`; `validate`/нормализация через `CatalogHelper`.
- `ValidationTranslator`: адаптер для сообщений валидации с плюрализацией и fallback на
  английские ключи.

```php
use Renesans\Translation\Catalog\ArrayCatalog;
use Renesans\Translation\Middleware\LocaleMiddleware;
use Renesans\Translation\Translator;

$translator = new Translator(new ArrayCatalog([...]), defaultLocale: 'en');
$server->use(new LocaleMiddleware($translator, locales: ['en', 'ru']));
```
