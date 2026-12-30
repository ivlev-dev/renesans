# renesans/testing-phpunit

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

PHPUnit-хелперы для [`renesans/testing`](../testing/README.md): `ResponseAssertions`, `MailerTester`, `FakeMailer` и `FakeHttpClient`. Вынесены в отдельный пакет, чтобы базовый `renesans/testing` не требовал `phpunit/phpunit` в runtime-зависимостях.

## Установка

```bash
composer require --dev renesans/testing-phpunit
```

Требования: PHP `^8.6`, `phpunit/phpunit` `^12.0 || ^13.0`, `psr/http-client`, `psr/http-message`, `renesans/http-message`, `renesans/mailer`, `renesans/testing`.

## Публичные классы

Классы доступны как в новом namespace, так и по прежним именам (BC-алиасы через `src/aliases.php`):

| Прежнее имя (BC-алиас) | Основной класс |
|---|---|
| `Renesans\Testing\ResponseAssertions` | `Renesans\Testing\PhpUnit\ResponseAssertions` |
| `Renesans\Testing\MailerTester` | `Renesans\Testing\PhpUnit\MailerTester` |
| `Renesans\Testing\FakeMailer` | `Renesans\Testing\PhpUnit\FakeMailer` |
| `Renesans\Testing\FakeHttpClient` | `Renesans\Testing\PhpUnit\FakeHttpClient` |

`FakeHttpClientException` остаётся в `renesans/testing` (`Renesans\Testing\FakeHttpClientException`).

## Использование

```php
use Renesans\Testing\PhpUnit\FakeHttpClient;
use Renesans\Testing\PhpUnit\ResponseAssertions;

$response = $client->get('/health');
ResponseAssertions::assertOk($response);
```

Без установки этого пакета `renesans/testing` работает без PHPUnit: доступны `TestClient`, `TestResponse`, `RequestBuilder`, `AuthTestKit`, `SessionTestHelper`, `Factory` и остальные хелперы.
