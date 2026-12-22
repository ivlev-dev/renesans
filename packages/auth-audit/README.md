# renesans/auth-audit

Аудит аутентификации Renesans: события `AuditEvent`, действия/исходы `AuditAction`/`AuditOutcome`, `AuditTrail`, журналы `InMemoryAuditLog`/`CallableAuditLog`/`NullAuditLog`/`PsrAuditLogger`, запросы `AuditQuery` и `SensitiveDataMasker`. Вынесен из `renesans/auth`, чтобы аудит можно было переиспользовать без зависимости от остального auth-пакета.

## Установка

```bash
composer require renesans/auth-audit
```

Требует `psr/log` и `psr/http-message`. `renesans/auth` подключает пакет транзитивно.

## Классы

Namespace `Renesans\Auth\Audit` (сохранён для полной обратной совместимости, миграция не требуется).
