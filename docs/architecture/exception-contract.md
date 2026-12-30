# ADR: контракт HTTP-исключений и маппинг ошибок

- **Статус:** принято; новый контракт — обязателен, allowlist FQCN и duck-typing — BC-fallback
  для существующих доменных исключений (принятый архитектурный риск).
- **Дата:** 2026-12-30.
- **Область:** `Renesans\Http\Message\HttpExceptionInterface`,
  `Renesans\Http\Error\ExceptionMapper`, новые доменные исключения.

## Контекст

Прикладной HTTP-слой (`renesans/http-core`) не должен зависеть от доменных пакетов
(`auth`, `validation`, `serializer`, `orm`, ...): это запрещено дисциплиной зависимостей и
создало бы циклы. Поэтому маппинг исключений в HTTP-ответы разделён на две части:

1. **Явный контракт** — `Renesans\Http\Message\HttpExceptionInterface`
   (`packages/http-message/src/HttpExceptionInterface.php`), который реализуют
   HTTP-исключения `http-core` (`Exception\HttpException`, `Internal\HttpException` и их
   наследники: `BadRequestException`, `NotFoundException`, `MethodNotAllowedException`,
   `NotAcceptableException`, `UnprocessableEntityException`, `UnsupportedMediaTypeException`,
   `MultipartLimitExceededException` и т.п.).
2. **BC-fallback по allowlist FQCN** — `ExceptionMapper::statusFromFrameworkException()`
   распознаёт через `is_a()` строковые имена классов из бизнес-пакетов, перечисленных в
   `suggest` пакета `renesans/http-core` и в allowlist
   `scripts/check-package-dependencies.php` (`optionalReferenceAllowlist`).

В дереве `packages/*/src` около 276 классов исключений (декларации `extends *Exception/*Error`
или реализация `Throwable`). Массовое добавление `HttpExceptionInterface` ко всем доменным
исключениям — BC-риск: меняется `instanceof`, а `ExceptionMapper` для интерфейса доверяет
сообщению и заголовкам исключения (см. ниже), поэтому для исключений с внутренними деталями
это привело бы к утечке сообщений/заголовков. Контракт и BC-fallback фиксируются документально;
код пакетов в рамках этого ADR не меняется.

## Формальный контракт `HttpExceptionInterface`

```php
interface HttpExceptionInterface extends Throwable
{
    public function getStatusCode(): int;

    /** @return array<string, string|list<string>> */
    public function getHeaders(): array;
}
```

Обязательные инварианты для реализации:

1. **Статус.** `getStatusCode()` возвращает целое в диапазоне **400–599** (клиентские 4xx —
   для ошибок запроса/доступа, серверные 5xx — только для внутренних/upstream-сбоев). Для
   базового `HttpException` диапазон проверяется в конструкторе; реализации интерфейса
   обязаны проверять его сами (или наследоваться от `HttpException`).
2. **Безопасное сообщение.** Ветка `HttpExceptionInterface` в `ExceptionMapper` возвращает
   `getMessage()` **как есть** (в том числе при `debug=false`). Сообщение должно быть
   клиенто-безопасным: без секретов, SQL/путей/трасс, персональных данных и внутренних
   идентификаторов. Если сообщение внутреннее — не реализуйте интерфейс напрямую: используйте
   allowlist-путь (сообщение скрывается до `debug=true`) или оборачивайте в `HttpException` с
   безопасным текстом.
3. **Безопасные заголовки.** `getHeaders()` возвращает только валидные HTTP-имена и значения
   (`string|list<string>`, без CR/LF и управляющих символов). Ветка интерфейса в маппере
   **не санитизирует** заголовки (в отличие от legacy-пути `headersFromError`), поэтому
   проверка и запрет пользовательских значений — ответственность реализации/конструктора.
   Допустимые примеры: `Allow`, `Retry-After`, `WWW-Authenticate`, `Content-Type`.
4. **Семантика.** `HttpExceptionInterface` — для исключений, которые являются HTTP-ошибкой по
   смыслу (невалидный запрос, отсутствующий ресурс, отказ авторизации, лимит multipart и т.п.),
   а не для бизнес-ошибок, требующих отдельного протокола ответа.
5. **Типизация и API.** PHPDoc-тип заголовков обязателен (`array<string, string|list<string>>`).
   Публичные реализации должны быть `final` либо осознанно расширяемыми; добавление метода в
   интерфейс — BC-ломающее изменение (требует мажорного релиза).

## Порядок маппинга в `ExceptionMapper`

Текущая реализация (`packages/http-core/src/Error/ExceptionMapper.php`) применяет правила
строго по порядку:

| # | Условие | Статус | Тело/заголовки |
|---|---------|--------|----------------|
| 1 | `instanceof HttpExceptionInterface` | `getStatusCode()` | Сообщение исключения **всегда** (см. п. 2 контракта); заголовки `getHeaders()` как есть |
| 2 | `is_a($error, Renesans\Validation\ValidationException)` | 422 | `getErrors()` → структурированные ошибки полей (если есть `getErrors()`/`getViolations()`); сообщение или `Validation failed` |
| 3 | Allowlist `statusFromFrameworkException()` (точные FQCN, `is_a`) | см. таблицу ниже | `ReasonPhrases::get(status)`; сообщение исключения только при `debug=true`; заголовки проходят фильтр `headersFromError()`; для 405 добавляется `Allow` из `getAllowedMethods()`/`getAllowed()` |
| 4 | Legacy duck-typing: `method_exists($error, 'getStatusCode')` | int 400–599 → статус; иначе 500 | `ReasonPhrases` (сообщение только при `debug=true`); заголовки **игнорируются** |
| 5 | Всё остальное | 500 | `Internal Server Error`; сообщение только при `debug=true` |

Allowlist `statusFromFrameworkException()` (BC-контракт существующих пакетов):

| FQCN | Статус | Пакет (в `suggest` `http-core`) |
|------|-------:|----------------------------------|
| `Renesans\Serializer\Exception\UnsupportedMediaTypeException` | 415 | `renesans/serializer` |
| `Renesans\Serializer\Exception\MalformedPayloadException` | 400 | `renesans/serializer` |
| `Renesans\Serializer\Exception\MappingException` | 400 | `renesans/serializer` |
| `Renesans\Auth\AuthenticationException` | 401 | `renesans/auth` |
| `Renesans\Auth\Contracts\AuthorizationException` | 403 | `renesans/auth-contracts` |
| `Renesans\Orm\Exception\EntityNotFoundException` | 404 | `renesans/orm` |

Детали санитайзинга:

- сообщения allowlist-исключений и legacy duck-typing не попадают в ответ без `debug=true`;
  `RouterSecurityTest` проверяет отсутствие секретов и имени класса в Problem Details;
- `ValidationException` отдаёт только структурированные `field => messages`, собранные из
  `getErrors()`; неожиданные типы приводятся к `string` без раскрытия предыдущих исключений;
- legacy duck-typing (`getStatusCode()` без интерфейса) оставлен только для BC: он игнорирует
  заголовки и не раскрывает сообщение; **новые исключения не должны полагаться на него**;
- все остальные доменные исключения (например, `StoreException`, RBAC-ошибки, ошибки
  OAuth2/WebAuthn) намеренно маппятся в 500 с сокрытием деталей, пока для них не введено
  явное правило.

## Политика allowlist и BC-fallback

1. Allowlist — **закрытый перечень точных FQCN**; wildcard, префиксы namespace и проверка по
   короткому имени класса запрещены (кроме `is_a`, который намеренно наследует маппинг
   подклассам; подкласс обязан сохранять семантику родителя).
2. Удаление или переименование существующей записи allowlist — BC-ломающее изменение: требует
   анализа потребителей, записи в `CHANGELOG.md` и выполняется не раньше мажорного релиза.
3. Добавление нового FQCN в allowlist допускается только одновременно с:
   - обоснованием в PR (почему интерфейс не подходит: нет зависимости/сообщение внутреннее);
   - записью в `suggest` пакета `renesans/http-core`
     (`ExceptionMapper распознаёт ... по FQCN (код)`);
   - записью в `optionalReferenceAllowlist['renesans/http-core']` в
     `scripts/check-package-dependencies.php` с обоснованием;
   - тестом в `packages/http/tests` (`HttpExceptionContractTest`/`RouterSecurityTest`) на
     статус, отсутствие утечки сообщения и заголовков.
4. `http-core` не добавляет runtime-зависимость на доменный пакет ради маппинга; проверка
   идёт через строку FQCN и `is_a()`.
5. Legacy `method_exists(getStatusCode)` не расширяется и не документируется как публичный
   способ: он покрывает только старые исключения с методом `getStatusCode()` и будет удалён
   после миграции/мажорного релиза. Новый код обязан либо реализовать
   `HttpExceptionInterface`, либо использовать allowlist, либо маппиться в 500.

## Правила добавления новых исключений и статусов

1. **Выбор механизма:**
   - HTTP-уровневое исключение внутри `http-core`/`http-server`/`http-message` — наследуйте
     `Renesans\Http\Exception\HttpException` (статус и заголовки уже соответствуют контракту);
   - доменное исключение, которому нужен HTTP-статус, и пакет уже может зависеть от
     `renesans/http-message` (без цикла и без нарушения слоёв) — реализуйте
     `HttpExceptionInterface` с безопасным сообщением/заголовками и добавьте зависимость в
     `require`; для наследников `HttpException` нужен `renesans/http-core` (проверьте слои);
   - иначе — не добавляйте зависимость ради маппинга: либо маппьте исключение в
     интеграционном слое (`application-bindings`/адаптер) в `HttpException`, либо добавьте
     FQCN в allowlist по правилам выше. На 500 по умолчанию ничего добавлять не нужно.
2. **Коды статусов:** использовать существующие стандартные коды (`ReasonPhrases`):
   400 (невалидный синтаксис/параметры), 401 (не аутентифицирован), 403 (нет прав),
   404 (ресурс не найден), 405 (метод не поддержан, с `Allow`), 409 (конфликт состояния),
   413 (превышен размер), 415 (неподдерживаемый media type), 422 (семантическая валидация),
   429 (превышен лимит, с `Retry-After`), 500/502/503/504 (внутренние/upstream). Не вводить
   1xx–3xx в исключениях и произвольные коды вне стандартных без RFC-обоснования.
3. **BC-миграция существующих исключений:** добавлять `HttpExceptionInterface` к старому
   классу можно только если (а) его сообщение клиенто-безопасно, (б) заголовки валидны,
   (в) статус фиксирован и проверяется, (г) есть тест на отсутствие утечки; иначе оставляйте
   allowlist. Массовая миграция выполняется поэтапно с обновлением этого ADR и не в рамках
   обычного PR.
4. **Проверки:** после изменения маппинга — `packages/http/tests/HttpExceptionContractTest.php`,
   `RouterSecurityTest` (санитайзинг), `php scripts/check-package-dependencies.php`,
   `scripts/generate-api-reference.php` (если меняется публичный API), `mkdocs build --strict`.
5. **Документация:** новый статус/исключение отражается в этом ADR (таблица allowlist),
   `docs/architecture/overview.md` и `docs/reference/api` (генерируется автоматически).

## Текущее состояние и проверка

- `HttpExceptionInterface` введён в `renesans/http-message`
  (`packages/http-message/src/HttpExceptionInterface.php:9`); `HttpException` и
  `Internal\HttpException` его реализуют; `ExceptionMapper` проверяет интерфейс первым.
- Allowlist FQCN соответствует `suggest` `renesans/http-core` и allowlist
  `scripts/check-package-dependencies.php`; поведение санитайзинга покрыто
  `packages/http/tests/RouterSecurityTest.php` и `HttpExceptionContractTest.php`.
- Изменение `packages/*/src` для этого ADR не требуется: политика и контракт зафиксированы
  документально, дальнейшие правки подчиняются правилам выше.
