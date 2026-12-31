# renesans/testing-phpunit

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

PHPUnit-хелперы для [`renesans/testing`](../testing/README.md): `ResponseAssertions`, `MailerTester`, `FakeMailer` и `FakeHttpClient`. Вынесены в отдельный пакет, чтобы базовый `renesans/testing` не требовал `phpunit/phpunit` в runtime-зависимостях.

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/testing-phpunit":"0.1.0"}}}'
composer require --dev renesans/testing-phpunit:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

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
