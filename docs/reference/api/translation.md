# Пакет `renesans/translation`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\Translation`, `Renesans\Translation\Catalogs`, `Renesans\Translation\Middleware`. Публичных типов: 15.

## `Renesans\Translation\CatalogHelper`

**final class** · namespace `Renesans\Translation`

**Methods**

- `public static function assertLocale(string $locale): void`
- `public static function lookup(array $data, string $key): ?string`
- `public static function normalize(mixed $data, string $locale): array`

## `Renesans\Translation\CatalogInterface`

**interface** · namespace `Renesans\Translation`

**Methods**

- `public function get(string $locale, string $key): ?string`
- `public function has(string $locale, string $key): bool`
- `public function locales(): array`

## `Renesans\Translation\Catalogs\ArrayCatalog`

**final class** · namespace `Renesans\Translation\Catalogs`

- Реализует: `Renesans\Translation\CatalogInterface`

**Methods**

- `public function __construct(array $catalogs = [])`
- `public function get(string $locale, string $key): ?string`
- `public function has(string $locale, string $key): bool`
- `public function locales(): array`
- `public function set(string $locale, array $messages): void`

## `Renesans\Translation\Catalogs\DatabaseCatalog`

**final class** · namespace `Renesans\Translation\Catalogs`

- Реализует: `Renesans\Translation\CatalogInterface`

**Methods**

- `public function __construct(Renesans\Translation\DatabaseCatalogInterface|callable $source, array $locales = [])`
- `public function clear(): void`
- `public function get(string $locale, string $key): ?string`
- `public function has(string $locale, string $key): bool`
- `public function locales(): array`

## `Renesans\Translation\Catalogs\JsonFileCatalog`

**final class** · namespace `Renesans\Translation\Catalogs`

- Реализует: `Renesans\Translation\CatalogInterface`

**Methods**

- `public function __construct(string $root)`
- `public function clear(): void`
- `public function get(string $locale, string $key): ?string`
- `public function has(string $locale, string $key): bool`
- `public function locales(): array`

## `Renesans\Translation\Catalogs\PhpFileCatalog`

**final class** · namespace `Renesans\Translation\Catalogs`

- Реализует: `Renesans\Translation\CatalogInterface`

**Methods**

- `public function __construct(string $root)`
- `public function clear(): void`
- `public function get(string $locale, string $key): ?string`
- `public function has(string $locale, string $key): bool`
- `public function locales(): array`

## `Renesans\Translation\ChoiceSelector`

**final class** · namespace `Renesans\Translation`

**Methods**

- `public static function select(string $template, int|float $number, string $locale): string`

## `Renesans\Translation\DatabaseCatalogInterface`

**interface** · namespace `Renesans\Translation`

Optional source for database-backed translation catalogs. Implementations load a locale message tree from any storage without coupling this package to a database client. Tables can store flat dotted keys or nested arrays.

**Methods**

- `public function load(string $locale): ?array`
- `public function locales(): array`

## `Renesans\Translation\InvalidCatalogException`

**class** · namespace `Renesans\Translation`

- Наследует: `Renesans\Translation\TranslationException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Translation\LocaleNegotiator`

**final class** · namespace `Renesans\Translation`

**Methods**

- `public function negotiate(string $header, array $supported, ?string $default = null): ?string`
- `public function parse(string $header): array`

## `Renesans\Translation\Middleware\LocaleMiddleware`

**final class** · namespace `Renesans\Translation\Middleware`

PSR-15 middleware that negotiates the request locale. Priority: explicit query parameter, cookie, Accept-Language header. The negotiated locale is scoped to the current request/coroutine and restored after the handler finishes; it never mutates the shared Translator base locale. Request attributes receive the negotiated locale and, optionally, a cloned request-scoped Translator.

- Реализует: `Psr\Http\Server\MiddlewareInterface`

**Methods**

- `public function __construct(Renesans\Translation\Translator $translator, ?Renesans\Translation\LocaleNegotiator $negotiator = null, ?string $defaultLocale = null, string $attribute = 'locale', ?string $queryParameter = null, ?string $cookieName = null, ?string $translatorAttribute = 'translator')`
- `public function process(Psr\Http\Message\ServerRequestInterface $request, Psr\Http\Server\RequestHandlerInterface $handler): Psr\Http\Message\ResponseInterface`

## `Renesans\Translation\Pluralizer`

**final class** · namespace `Renesans\Translation`

**Methods**

- `public static function category(string $locale, int|float $number): string`

## `Renesans\Translation\TranslationException`

**class** · namespace `Renesans\Translation`

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Translation\Translator`

**final class** · namespace `Renesans\Translation`

**Methods**

- `public function __construct(Renesans\Translation\CatalogInterface $catalog, string $locale = 'en', ?string $fallbackLocale = null)`
- `public function availableLocales(): array`
- `public function getBaseLocale(): string` — Returns the globally configured base locale, ignoring request/coroutine scopes.
- `public function getFallbackLocale(): ?string`
- `public function getLocale(): string`
- `public function has(string $key, ?string $locale = null): bool`
- `public function runWithLocale(string $locale, callable $callback): mixed` — Runs a callback with an isolated locale override for the current request/coroutine. Inside a coroutine the override is keyed by the current Coroutine object (when renesans/coroutine is installed); otherwise a scoped stack is used. The previous locale is always restored, including when the callback throws.
- `public function setFallbackLocale(?string $fallbackLocale): void`
- `public function setLocale(string $locale): void`
- `public function transChoice(string $key, int|float $number, array $replace = [], ?string $locale = null): string`
- `public function translate(string $key, array $replace = [], ?string $locale = null): string`
- `public function translateChoice(string $key, int|float $number, array $replace = [], ?string $locale = null): string`
- `public function withLocale(string $locale): Renesans\Translation\Translator` — Returns an independent copy with a different base locale.

## `Renesans\Translation\ValidationTranslator`

**final readonly class** · namespace `Renesans\Translation`

Callable adapter for Renesans\\Validation\\Validator message localization. Keys passed by the validator already include the "validation." prefix, but short keys are accepted as well. Missing keys return null so validation can fall back to its built-in messages.

**Methods**

- `public function __construct(Renesans\Translation\Translator $translator, string $prefix = 'validation.')`
- `public function __invoke(string $key, array $replace = []): ?string`
- `public function translate(string $key, array $replace = []): ?string`
- `public function translateChoice(string $key, int|float $number, array $replace = []): ?string`

