# renesans/auth-storage

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

Базовый пакет SQL-хранилищ долгоживущих auth-сущностей поверх `renesans/database` (`ConnectionInterface`): схема таблиц (`AuthSchema`), `TableNames`, `Dialect` и `AbstractDatabaseStore`. Доменные адаптеры вынесены в отдельные пакеты `renesans/auth-storage-*`, поэтому установка ядра не тянет OAuth2/OIDC/WebAuthn/2FA/rate-limit/auth. Пакет не привязан к конкретному драйверу и работает с SQLite, PostgreSQL и MySQL; совместим с подключением `renesans/orm` (достаточно передать `ConnectionInterface`, включая `EntityManager::getConnection()` или `ConnectionPool`).

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/auth-storage":"0.1.0"}}}'
composer require renesans/auth-storage:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

Для работы нужен один из драйверов БД (`renesans/database-sqlite`, `renesans/database-postgres`, `renesans/database-mysql`) либо готовый `ConnectionInterface` из ORM/пула соединений.

Доменные адаптеры устанавливаются отдельно (все они требуют только `renesans/auth-storage` и свой доменный пакет):

| Пакет | Namespace | Классы |
| --- | --- | --- |
| `renesans/auth-storage-auth` | `Renesans\AuthStorage\Auth` | `DatabaseApiTokenStore`, `DatabaseRememberTokenStore`, `DatabasePasswordResetStore`, `DatabaseEmailVerificationStore` |
| `renesans/auth-storage-oauth2-server` | `Renesans\AuthStorage\OAuth2\Server` | `DatabaseClientStore`, `DatabaseAuthorizationCodeStore`, `DatabaseAccessTokenStore`, `DatabaseRefreshTokenStore` |
| `renesans/auth-storage-oauth2-client` | `Renesans\AuthStorage\OAuth2\Client` | `DatabaseAuthorizationStateStore`, `DatabaseTokenStore` |
| `renesans/auth-storage-oidc` | `Renesans\AuthStorage\Oidc` | `DatabaseOidcAuthorizationStateStore`, `DatabaseDiscoveryCache`, `DatabaseJwksCache` |
| `renesans/auth-storage-webauthn` | `Renesans\AuthStorage\WebAuthn` | `DatabaseChallengeStore`, `DatabaseCredentialStore` |
| `renesans/auth-storage-two-factor` | `Renesans\AuthStorage\TwoFactor` | `DatabaseTwoFactorStore`, `DatabaseRecoveryCodeStore`, `DatabaseTimeStepStore` |
| `renesans/auth-storage-rate-limit` | `Renesans\AuthStorage\RateLimit` | `DatabaseRateLimitStore` |

Для обратной совместимости каждый пакет-адаптер регистрирует алиасы старых FQCN `Renesans\AuthStorage\Database*` (см. `src/aliases.php` в соответствующем пакете). Старые имена работают, только если соответствующий пакет-адаптер установлен. `AuthSchema` в ядре по-прежнему создаёт все таблицы всех доменов одним вызовом.

## Схема и миграции

`AuthSchema` создаёт и удаляет таблицы идемпотентно (`CREATE TABLE IF NOT EXISTS`, `CREATE INDEX IF NOT EXISTS`; для MySQL индексы объявляются внутри `CREATE TABLE`). Поддерживаются SQLite, PostgreSQL (`pgsql`/`postgres`/`postgresql`) и MySQL (`mysql`/`mariadb`). `create()` создаёт отсутствующие таблицы/индексы и затем вызывает `upgrade()`; `upgrade()` можно вызывать отдельно на существующей БД.

```php
<?php

declare(strict_types=1);

use Renesans\AuthStorage\AuthSchema;
use Renesans\Database\ConnectionInterface;

$schema = new AuthSchema('app_'); // префикс необязателен, по умолчанию ''
$schema->create($connection);     // идемпотентно создаёт таблицы и индексы
$schema->upgrade($connection);    // идемпотентно добавляет новые таблицы/колонки/индексы в существующую БД
// $schema->drop($connection);    // идемпотентно удаляет таблицы

// SQL для миграций или ручного выполнения:
$sqliteStatements = $schema->toSql('sqlite');
$pgsqlStatements = $schema->statements('pgsql');
$migrationDown = $schema->dropSql('mysql');
```

### Upgrade существующей БД (BC/миграция)

Новые объекты схемы (`dpop_jkt` в authorization/access/refresh tokens, `require_pushed_authorization_requests`/`jwks` у клиентов, `email` у email verification, `validator_hash` у `auth_remember_token_consumed`, таблица `auth_remember_token_consumed`, уникальные индексы `auth_password_reset_tokens_user_id_uidx`/`auth_email_verification_tokens_user_id_uidx` и обычные индексы) создаются/добавляются только после `AuthSchema::create()` или `AuthSchema::upgrade()` на существующей БД. **До миграции** OAuth2-клиенты/коды/токены и email-токены читаются fail-closed (отсутствующая обязательная колонка даёт `null`/удаление строки или исключение store); после `upgrade()` legacy-строки читаются со значениями по умолчанию (`null`/`false`/`[]`).

Поведение `upgrade()` при дублях в уникальных индексах:

- по умолчанию (`$deduplicateUniqueIndexes = false`) данные **не удаляются**: при наличии дублей `(user_id)` уникальный индекс не создаётся, а в `onWarning` (или `error_log`) отправляется предупреждение с именем таблицы/индекса; повторите `upgrade()` после ручного разрешения дублей;
- явный opt-in `upgrade($connection, deduplicateUniqueIndexes: true, onWarning: fn (string $m) => $logger->warning($m))` удаляет старые дубли, оставляя по одной строке на значение (самая поздняя по `expires_at DESC, created_at DESC`), и создаёт уникальный индекс; количество удалённых строк сообщается в `onWarning`/`error_log`.
- `upgrade()` идемпотентен: повторный вызов не падает и не меняет уже созданные объекты; отсутствующие таблицы создаются как в `create()`.

Рекомендуемая миграция существующей БД:

```php
$schema = new AuthSchema('app_');
$schema->upgrade(
    $connection,
    deduplicateUniqueIndexes: false,
    onWarning: static function (string $message) use ($logger): void {
        $logger->warning($message);
    },
);
```

Правила префикса: пустая строка либо `[A-Za-z_][A-Za-z0-9_]*`, не длиннее 16 символов, чтобы имена индексов укладывались в лимиты PostgreSQL (63) и MySQL (64). Все store-классы принимают тот же `$tablePrefix` вторым аргументом конструктора и не смешивают данные разных префиксов.

Пример миграции `renesans/migrations`:

```php
<?php

declare(strict_types=1);

use Renesans\AuthStorage\AuthSchema;
use Renesans\Database\ConnectionInterface;
use Renesans\Migrations\AbstractMigration;

final class AuthStorageMigration extends AbstractMigration
{
    private AuthSchema $schema;

    public function __construct()
    {
        $this->schema = new AuthSchema('app_');
    }

    public function getDescription(): string
    {
        return 'Create auth storage tables';
    }

    public function up(ConnectionInterface $connection): void
    {
        $this->schema->create($connection);
        $this->schema->upgrade($connection);
    }

    public function down(ConnectionInterface $connection): void
    {
        $this->schema->drop($connection);
    }
}
```

### Таблицы

| Логическое имя (`TableNames`) | Назначение | Ключи/индексы |
| --- | --- | --- |
| `oauth2_clients` | OAuth2 клиенты | PK `client_id` |
| `oauth2_authorization_codes` | Коды авторизации | PK `code_hash`; индексы `client_id`, `expires_at` |
| `oauth2_access_tokens` | Access tokens | PK `token_hash`; индексы `client_id`, `user_id`, `family_id`, `expires_at` |
| `oauth2_refresh_tokens` | Refresh tokens и семейства | PK `token_hash`; индексы `client_id`, `user_id`, `family_id`, `parent_token_hash`, `expires_at` |
| — новые колонки | `oauth2_clients.require_pushed_authorization_requests` (nullable `SMALLINT`), `oauth2_clients.jwks` (nullable `TEXT`), `oauth2_authorization_codes/oauth2_access_tokens/oauth2_refresh_tokens.dpop_jkt` (nullable `VARCHAR(255)`) | добавляются через `upgrade()` |
| — новые/уникальные индексы | `auth_password_reset_tokens_user_id_uidx`, `auth_email_verification_tokens_user_id_uidx` (UNIQUE по `user_id`) | создаются через `upgrade()` с проверкой дублей |
| `webauthn_credentials` | Passkey/WebAuthn credentials | PK `credential_id`; индекс `user_id` |
| `webauthn_challenges` | WebAuthn challenges | PK `challenge_hash`; индексы `expires_at`, `user_id` |
| `two_factor_users` | 2FA секреты, pending-секреты/коды, флаг enabled | PK `user_id` |
| `two_factor_recovery_codes` | Хеши recovery-кодов | PK `user_id` |
| `two_factor_time_steps` | Зарезервированные TOTP/HOTP шаги | PK `(time_key, step)`; индекс `expires_at` |
| `two_factor_time_step_state` | Последний использованный шаг по ключу | PK `time_key` |
| `auth_remember_tokens` | Remember-me токены | PK `selector`; индексы `user_id`, `expires_at` |
| `auth_remember_token_consumed` | Tombstone использованных remember-me selector для reuse detection | PK `selector`; индексы `user_id`, `expires_at`; nullable `validator_hash` (`VARCHAR(255)`) |
| `auth_api_tokens` | API-токены | PK `id`; индексы `user_id`, `token_hash`, `expires_at` |
| `auth_password_reset_tokens` | Токены сброса пароля | PK `token_hash`; индексы `user_id`, `expires_at` |
| `auth_email_verification_tokens` | Токены подтверждения email | PK `token_hash`; индексы `user_id`, `expires_at`, nullable-колонка `email` (`VARCHAR(255)`), UNIQUE-индекс по `user_id` |
| `oauth2_client_states` | OAuth2 client authorization state | PK `state_hash` (SHA-256 состояния); индекс `expires_at` |
| `oauth2_client_tokens` | OAuth2 client tokens по ключу | PK `token_key`; индекс `expires_at` (nullable) |
| `oidc_client_states` | OIDC authorization state | PK `state_hash`; индекс `expires_at` |
| `oidc_discovery_cache` | Кеш ProviderMetadata | PK `issuer_hash` (SHA-256 issuer); индекс `expires_at` |
| `oidc_jwks_cache` | Кеш JWKS/KeySet | PK `jwks_uri_hash` (SHA-256 jwks_uri); индекс `expires_at` |
| `rate_limit_buckets` | Состояние fixed/sliding/token bucket | PK `storage_key_hash` (SHA-256 algorithm + key); индекс `expires_at` |

Типы колонок: строковые ключи — `VARCHAR(255)` (кроме согласованных длин; хеши ключей state/cache/rate-limit — `VARCHAR(64)`), JSON-поля (scopes, metadata, permissions, transports, коды, timestamps, payload) — `TEXT`, boolean — `SMALLINT` (`0`/`1`), timestamp — `BIGINT` (unix-секунды), счётчики/шаги — `INTEGER`/`BIGINT`, дробные токены token bucket — `REAL` (SQLite) / `DOUBLE PRECISION` (PostgreSQL) / `DOUBLE` (MySQL).

## Подключение

Все операции с реальными драйверами выполняются внутри корутины (`CoroutineRunner::run`). Каждый store принимает `ConnectionInterface`, префикс таблиц и опциональные часы `Closure(): int`:

```php
<?php

declare(strict_types=1);

use Renesans\AuthStorage\AuthSchema;
use Renesans\AuthStorage\Auth\DatabaseApiTokenStore;
use Renesans\AuthStorage\OAuth2\Server\DatabaseAccessTokenStore;
use Renesans\AuthStorage\OAuth2\Server\DatabaseClientStore;
use Renesans\Database\ConnectionInterface;
use Renesans\Database\CoroutineRunner;
use Renesans\Database\ConnectionOptions;
use Renesans\Database\Sqlite\SqliteDriver;
use Renesans\Orm\EntityManager;

$connection = (new SqliteDriver())->connect(new ConnectionOptions('sqlite', database: ':memory:'));
$schema = new AuthSchema('app_');

CoroutineRunner::run(static function () use ($connection, $schema): void {
    $schema->create($connection);

    $clients = new DatabaseClientStore($connection, 'app_');
    $accessTokens = new DatabaseAccessTokenStore($connection, 'app_');
    $apiTokens = new DatabaseApiTokenStore($connection, 'app_', static fn (): int => time());

    // Те же экземпляры можно строить из ORM:
    $em = new EntityManager($connection);
    $clientsFromOrm = new DatabaseClientStore($em->getConnection(), 'app_');
});
```

Пул соединений (`ConnectionPool`) и `EntityManager::getConnection()` реализуют `ConnectionInterface`, поэтому подходят без адаптеров.

## Stores

### OAuth2 server

Пространство имён исходных интерфейсов: `Renesans\OAuth2\Server\Store\*`.

- `DatabaseClientStore` — `ClientStoreInterface` + `save(Client)`, `addClient(Client)`, `find(string)`, `remove(string)`, `count()`. Хранит конфиденциальность, `secretHash`, redirect URIs, grant types, scopes и метод аутентификации.
- `DatabaseAuthorizationCodeStore` — `save`, `find`, `consume`, `delete`, `purge`, `count`. `consume` атомарно помечает код использованным (`used = 1` в транзакции с CAS), повторный вызов возвращает `null`; истёкшие коды не сохраняются и удаляются при чтении/`purge`.
- `DatabaseAccessTokenStore` — `save`, `findByHash`, `findByToken`, `revokeByHash`, `revokeByToken`, `revokeFamily`, `deleteByHash`, `purge`, `count`. `findByToken` хеширует токен через `TokenGenerator::hash`.
- `DatabaseRefreshTokenStore` — тот же контракт для refresh-токенов; поддерживает `familyId`, `parentTokenHash`, `revokeFamily` (отзыв всего семейства для reuse detection), ротацию через `save` нового токена с тем же `familyId`.

Отозванный, но не истёкший токен возвращается из `findByHash` с `isRevoked() === true` — это позволяет вызывать reuse detection. `purge()` удаляет истёкшие и повреждённые записи.

```php
$code = $codes->consume($codeHash); // null при повторе, истечении или отсутствии
if ($code === null) {
    // invalid_grant
}

$refresh = $refreshTokens->findByHash($tokenHash);
if ($refresh !== null && $refresh->isRevoked()) {
    $refreshTokens->revokeFamily($refresh->familyId);
    $accessTokens->revokeFamily($refresh->familyId);
}
```

### WebAuthn

- `DatabaseChallengeStore` — `ChallengeStoreInterface` + `count()`. Ключ challenge хранится как SHA-256, `store` пересчитывает `createdAt`/`expiresAt` от TTL, `consume` атомарно удаляет запись и возвращает `null` для повторного использования/истечения, `cleanup` удаляет истёкшие и повреждённые записи.
- `DatabaseCredentialStore` — `CredentialStoreInterface` + `count()`. `save` заменяет запись (включая смену владельца), `findByUserId` возвращает credentials пользователя, `updateSignCount` обновляет `signCount` и `updatedAt` (бросает `CredentialNotFoundException` для отсутствующей записи и `InvalidArgumentException` для отрицательного счётчика), `delete` идемпотентен.

### Two-factor

- `DatabaseTwoFactorStore` — `TwoFactorStoreInterface`: секрет, pending-секрет, pending recovery codes, `enable`/`disable`/`isEnabled`, `delete`. Активный и pending-секреты шифруются at rest через переданные в конструктор callbacks `encrypt(string $plaintext, string $aad): string` / `decrypt(string $ciphertext, string $aad): string` (например, методы `Renesans\Encryption\Encrypter`); AAD привязан к `userId` и полю (`secret`/`pending_secret`), ключ должен храниться вне БД. Без callbacks операции с секретами fail-closed (`TwoFactorException`), plaintext/base64 не записывается. Старые base64-строки не читаются автоматически — пользователей нужно перевести на новый секрет/re-enrollment. `enable` без сохранённого секрета бросает `TwoFactorException`.
- `DatabaseRecoveryCodeStore` — `RecoveryCodeStoreInterface` + `has()`. Конструктор: `(ConnectionInterface $connection, RecoveryCodeManager $manager, string $tablePrefix = '', ?Closure $clock = null)`. `consume` проверяет код через `RecoveryCodeManager` и атомарно обновляет/удаляет список (CAS по исходному значению с повтором при конфликте). `regenerate` генерирует и сохраняет новый набор.
- `DatabaseTimeStepStore` — `TimeStepStoreInterface` + `lastUsed(string)`, `clear()`. `reserve($key, $step, $expiresAt)` атомарно проверяет монотонность шага и отсутствие активной резервации, возвращает `false` для повтора/просроченного шага; `cleanup($now)` удаляет истёкшие резервации и возвращает их количество.

### OAuth2 client и OIDC

- `DatabaseAuthorizationStateStore` — `AuthorizationStateStoreInterface` + `count(?int $now = null)`. Конструктор: `(ConnectionInterface $connection, string $tablePrefix = '', ?Closure $clock = null, int $ttl = 600)`. `save` ограничивает срок `min(expiresAt, createdAt + ttl)` и не сохраняет истёкшее состояние; `consume($state, $now = null)` атомарно удаляет запись условным `DELETE ... WHERE state_hash = ? AND payload = ?` и возвращает состояние один раз (повторный вызов — `null`); `cleanup($now = null)` удаляет истёкшие и повреждённые записи.
- `DatabaseTokenStore` — `TokenStoreInterface` + `has(string $key = 'default')`, `cleanup(?int $now = null)`, `count()`. Требует callbacks `encrypt`/`decrypt` (иначе конструктор бросает `InvalidArgumentException`, fail-closed); plaintext допускается только при явном `allowPlaintext: true` для legacy/тестов. `save`/`get`/`clear` работают по произвольному ключу (по умолчанию `default`); токен с `refresh_token` сохраняется без срока жизни (`expires_at = NULL`) и переживает истечение access token, как в `RedisTokenStore`; токен без refresh с истёкшим `expiresAt` не сохраняется и удаляется при чтении. Повреждённый JSON удаляется и читается как `null`.
- `DatabaseOidcAuthorizationStateStore` — `OidcAuthorizationStateStoreInterface` + `count(?int $now = null)`. Атомарный одноразовый `consume` по `state_hash` с условным удалением по payload; `cleanup` удаляет истёкшие и повреждённые состояния; поддерживает `maxAge`.
- `DatabaseDiscoveryCache` — `DiscoveryCacheInterface` + `clear()`, `cleanup(?int $now = null)`, `count(?int $now = null)`. Конструктор: `(ConnectionInterface $connection, string $tablePrefix = '', ?Closure $clock = null, int $ttlSeconds = 3600)`. Ключ — SHA-256 нормализованного issuer (без завершающего `/`), payload восстанавливается через `ProviderMetadata::fromArray`; истёкшие/повреждённые записи удаляются при чтении и `cleanup`.
- `DatabaseJwksCache` — `JwksCacheInterface` + `cleanup(?int $now = null)`, `count(?int $now = null)`. Конструктор аналогичен discovery cache. Ключи сериализуются через `JwkExporter::exportKeys` (`JwkSet`/`KeySet`), восстанавливаются через `JwkSet::fromArray(...)->toKeySet()`; `delete`/`clear` очищают кеш, `JwksFetcher` с `forceRefresh` и сменой `kid` работает через стандартный интерфейс.

```php
$stateStore = new DatabaseAuthorizationStateStore($connection, 'app_', null, 600);
$encrypter = Encrypter::fromSecret($appKey, 'default');
$tokenStore = new DatabaseTokenStore(
    $connection,
    'app_',
    null,
    static fn (string $plaintext, string $aad): string => $encrypter->encrypt($plaintext, $aad),
    static fn (string $ciphertext, string $aad): string => $encrypter->decrypt($ciphertext, $aad),
);
$oidcStates = new DatabaseOidcAuthorizationStateStore($connection, 'app_');
$discoveryCache = new DatabaseDiscoveryCache($connection, 'app_', null, 3600);
$jwksCache = new DatabaseJwksCache($connection, 'app_', null, 3600);
```

### Rate limit

- `DatabaseRateLimitStore` — `RateLimitStoreInterface` + `cleanup(?int $now = null)`, `count(?int $now = null)`. Конструктор: `(ConnectionInterface $connection, string $tablePrefix = '', ?Closure $clock = null)`. Поддерживает `FixedWindow`, `SlidingWindow` и `TokenBucket` с полной совместимостью семантики `InMemoryRateLimitStore`/`RedisRateLimitStore`: `cost`, дробное пополнение токенов, `remaining`/`used`/`resetAt`/`retryAfter`, `peek` без расхода, `clear($key)` по всем алгоритмам, `cleanup` по `expires_at`.
- Атомарность обеспечивается оптимистичной блокировкой: чтение строки, расчёт нового состояния и `UPDATE ... WHERE storage_key_hash = ? AND version = ?` с повтором CAS-цикла при конфликте; вставка новой строки защищена PK и повтором при `UniqueConstraintViolationException`, SQLite `DeadlockException` также повторяется. Это одинаково работает на SQLite, PostgreSQL и MySQL без `SELECT ... FOR UPDATE` и блокировок транзакций.
- В `rate_limit_buckets` хранятся `algorithm`, `window_start`/`used` (fixed), JSON-список `timestamps` (sliding, вычисляется в PHP под CAS), `tokens`/`last_refill` (token bucket), `version` и `expires_at`; `storage_key_hash` — SHA-256 от `algorithm + "\0" + key`, поэтому `clear($key)` удаляет три строки без сканирования таблицы.
- Повреждённая строка (невалидный JSON, несовпадение алгоритма, отрицательные значения) приводит к `RateLimitStoreException`; ошибки драйвера также оборачиваются в `RateLimitStoreException`, неверный ключ/отрицательный `$now` — в `InvalidRateLimitException`.

```php
$rateLimits = new DatabaseRateLimitStore($connection, 'app_');
$limiter = new RateLimiter($rateLimits);
$result = $limiter->attempt('login', maxAttempts: 5, decaySeconds: 60);
$result = $limiter->attempt('api', maxAttempts: 10, decaySeconds: 60, algorithm: RateLimitAlgorithm::SlidingWindow, cost: 2);
```

### Auth

- `DatabaseRememberTokenStore` — `RememberTokenStoreInterface` + `count()`: `find` удаляет истёкшие/повреждённые записи и возвращает `null`; `consume` в транзакции проверяет срок и `validator_hash`, условно удаляет токен (`DELETE ... WHERE selector = ? AND validator_hash = ?`) и пишет tombstone в `auth_remember_token_consumed`, повторное предъявление selector возвращает `reused($userId)`; `deleteForUser` очищает токены и tombstones пользователя; `gc($now)` удаляет истёкшие/повреждённые токены и истёкшие tombstones.
- `DatabaseApiTokenStore` — `ApiTokenStoreInterface` + `count()`: `findBySelector`/`findById`, `listForUser`, `revoke` (идемпотентно, уже отозванный токен возвращается без изменения `revokedAt`), `revokeAllForUser`, `touchLastUsed`, `gc`. `save` не сохраняет уже истёкший токен; `find`/`list` считают истёкшие отсутствующими.
- `DatabasePasswordResetStore` — `PasswordResetStoreInterface` + `count()`: `save` заменяет все токены пользователя, `findByTokenHash` не удаляет истёкшие (проверка на стороне менеджера), `consume` атомарно удаляет токен и возвращает его только если он не истёк.
- `DatabaseEmailVerificationStore` — `EmailVerificationStoreInterface` + `count()`, семантика аналогична password reset.

## Отличия от Redis-хранилищ

- Данные хранятся в SQL-таблицах и живут дольше рестартов, без TTL на уровне ключа: истёкшие записи удаляются `find`/`consume`/`purge`/`gc`/`cleanup` или могут быть вычищены периодическим вызовом соответствующего метода. Время задаётся через `clock` или явный `$now`.
- Атомарные операции (consume кода/токена, отзыв семейства, CAS-consume recovery-кода, резервация timestep, ротация) выполняются в SQL-транзакциях `ConnectionInterface::transaction()` с условными `UPDATE`/удалениями вместо Lua-скриптов.
- JSON-поля кодируются в `TEXT` с `JSON_THROW_ON_ERROR`; повреждённые строки обрабатываются так же, как в Redis: OAuth2/remember/API/reset/email считают запись отсутствующей и удаляют её, WebAuthn challenge/credential и two-factor бросают доменные исключения.
- Ошибки драйвера (`DatabaseException`) оборачиваются в доменное исключение store: `StoreException`, `ChallengeException`/`WebAuthnException`, `TwoFactorException`/`RecoveryCodeException`, `AuthException`/`PasswordResetException`/`EmailVerificationException`, `OAuth2ClientException`, `OidcException`/`DiscoveryException`/`JwksException`, `RateLimitStoreException`.
- Префикс таблиц заменяет префикс Redis-ключей. TTL в SQL не удаляет ключи сам: `consume`/`get`/`cleanup`/`gc` удаляют истёкшие записи, поэтому для очистки стоит периодически вызывать `cleanup()`/`gc()`. Повреждённые записи OAuth2 client/OIDC считаются отсутствующими и удаляются при чтении/очистке, а повреждённые rate-limit bucket-ы явно сигнализируют `RateLimitStoreException`.
- Атомарный consume OAuth2/OIDC state использует условное удаление `WHERE state_hash = ? AND payload = ?` (для PostgreSQL/MySQL/SQLite), поэтому два конкурентных потребителя получают состояние только один раз.

## Тесты

Тесты прогоняются на SQLite, PostgreSQL и MySQL (уникальный префикс таблиц на тест, схема удаляется в `tearDown`): схемы и миграционные statements, OAuth2 client state/token, OIDC state/discovery/JWKS кеши, интеграция с `OAuth2Client`, `DiscoveryClient`, `JwksFetcher` и `RateLimiter`, TTL/cleanup/повреждённый JSON/изоляция префиксов, а также конкурентные consume и rate-limit всех трёх алгоритмов через несколько соединений. При недоступности сервера PostgreSQL/MySQL соответствующие тесты пропускаются.

```bash
docker compose exec -T php ./vendor/bin/phpunit --testsuite AuthStorage
docker compose exec -T php ./vendor/bin/phpunit packages/auth-storage/tests
docker compose exec -T php ./vendor/bin/phpstan analyse --memory-limit=1G packages/auth-storage
```
