# Changelog

Все заметные изменения проекта Renesans документируются в этом файле.

Формат основан на [Keep a Changelog](https://keepachangelog.com/ru/1.1.0/),
проект следует [Semantic Versioning](https://semver.org/lang/ru/).

## [Unreleased]

### Added

- Публичная MIT-лицензия, `SECURITY.md`, `CONTRIBUTING.md`,
  `CODE_OF_CONDUCT.md`, шаблоны issue и pull request.
- Проверка `composer validate --strict` для всех манифестов, `composer audit`,
  линт `php -l`, покрытие кода через PCOV в CI.
- Свежие quick-бенчмарки и проверка порогов `check-thresholds.php --quick`
  в job `thresholds-check` на каждый push/pull request.

### Fixed

- В `skeleton/composer.json` добавлены используемые пакеты auth-стека:
  `auth`, `auth-storage`, `cookie`, `csrf`, `mailer`, `password`,
  `rate-limit`, `session`, `two-factor`, `webauthn`.
- В корневой `autoload-dev` добавлены PSR-4 mappings тестов 14 пакетов.
- Синхронизированы требования к PHP в документации (CLI NTS, образ
  `php:8.6-cli`) и закреплены теги образов Qdrant/Manticore.

## [0.1.0] - 2026-12-19

Первый публичный релиз монорепозитория Renesans.

### Added

- Event loop на нативном Polling API PHP 8.6, Fiber-корутины, DI-контейнер,
  reflection-кэш, конфигурация и окружение.
- HTTP/1.1, HTTP/2, WebSocket, TLS, TCP-серверы и HTTP-клиент, DNS-клиент,
  собственный production runtime (`renesans/runtime`) без FPM/RoadRunner.
- Собственный PSR-3 логгер, консоль, PSR-6/PSR-16 кэш (memory/file/Redis),
  Redis-клиент, wire-протоколы PostgreSQL/MySQL, SQLite-драйвер, ORM,
  миграции, MongoDB/ODM, Qdrant, Manticore, WebDAV, filesystem и S3.
- Auth-стек: аутентификация и guard'ы, сессии, cookie, CSRF, JWT, пароли,
  rate limit, двухфакторная аутентификация (TOTP/HOTP), WebAuthn/passkeys,
  OAuth2 server/client, OIDC, SQL/ORM-хранилища (`auth-storage`), OpenAPI,
  валидация, сериализация, шифрование, почта, очереди, планировщик, события,
  observability, testing-хелперы, security headers и translation.
- Каркас приложения `skeleton` (API-only, без шаблонизатора) с консолью,
  миграциями SQLite, ORM-сущностью и JSON API аутентификации.
- Бенчмарки и пороговые проверки производительности (`benchmarks/thresholds.json`,
  `benchmarks/bin/check-thresholds.php`).

[Unreleased]: https://github.com/renesans/framework/compare/v0.1.0...HEAD
[0.1.0]: https://github.com/renesans/framework/releases/tag/v0.1.0
