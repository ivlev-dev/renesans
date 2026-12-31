# renesans/network-policy

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

Общая SSRF-политика IP-адресов для пакетов монорепозитория (`renesans/quic`, `renesans/oidc`, `renesans/webhooks`).

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/network-policy":"0.1.0"}}}'
composer require renesans/network-policy:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

## `IpAddressPolicy`

`Renesans\NetworkPolicy\IpAddressPolicy` — статический класс без зависимостей кроме PHP:

- `isBlocked(string $ip): bool` — `true`, если адрес невалиден либо попадает в blocked-диапазоны (fail-closed);
- `isPublicUnicast(string $ip): bool` — `!isBlocked($ip)`;
- `isLoopback(string $ip): bool` — только `127.0.0.0/8` и `::1` (IPv4-mapped `::ffff:127.0.0.1` не считается loopback);
- `blockedRange(string $ip): ?string` — совпавший blocked-диапазон либо `null` для публичного unicast-адреса.

По умолчанию разрешены только публичные unicast-адреса. Блокируются:

- IPv4: `0.0.0.0/8`, `10.0.0.0/8`, `100.64.0.0/10`, `127.0.0.0/8`, `169.254.0.0/16`,
  `172.16.0.0/12`, `192.0.0.0/24`, `192.0.2.0/24`, `192.31.196.0/24`, `192.88.99.0/24`,
  `192.168.0.0/16`, `192.175.48.0/24`, `198.18.0.0/15`, `198.51.100.0/24`, `203.0.113.0/24`,
  `224.0.0.0/4`, `240.0.0.0/4`, `255.255.255.255/32`;
- IPv6: всё вне `2000::/3` (включая `::/96`, IPv4-mapped `::ffff:0:0/96`, IPv4-translated
  `::ffff:0:0:0/96`, NAT64 `64:ff9b::/96` и `64:ff9b:1::/48`, `100::/64`, `fc00::/7`,
  `fe80::/10`, `fec0::/10`, `ff00::/8`), а также внутри `2000::/3`: `2001::/23` (Teredo,
  benchmarking, ORCHID/ORCHIDv2, IETF protocol assignments), `2001:db8::/32`, `2002::/16`
  (6to4), `2620:4f:8000::/48`, `3fff::/20`, `5f00::/16`.

## Тесты

```bash
docker compose exec -T php ./vendor/bin/phpunit packages/network-policy/tests
```
