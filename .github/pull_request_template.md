## Что изменено

<!-- Краткое описание изменения и затронутых пакетов/модулей. -->

## Зачем

<!-- Мотивация, ссылка на issue. -->

## Как проверено

- [ ] `composer validate --strict` (root, skeleton, packages/*, benchmarks)
- [ ] `composer audit --locked`
- [ ] `php -l` / линтер
- [ ] `./vendor/bin/phpunit --colors=never`
- [ ] `./vendor/bin/phpunit -c skeleton/phpunit.xml --colors=never`
- [ ] `./vendor/bin/phpstan analyse --memory-limit=1G --no-progress`
- [ ] `composer cs` (или проверены изменённые файлы)
- [ ] При изменении производительности: quick-бенчмарки и `check-thresholds.php --quick`

Вывод команд:

```text
<!-- Приложите ключевой вывод раннеров. -->
```

## Обратная совместимость и риски

<!-- Breaking changes, миграции, security-влияние, ограничения. -->

## Чек-лист

- [ ] Добавлены/обновлены тесты
- [ ] Обновлены документация и `CHANGELOG.md` (если нужно)
- [ ] Нет секретов, отладочного кода и заглушек
- [ ] Изменение соответствует рамкам: API-only, собственный runtime
- [ ] Для security-исправлений использован приватный процесс из `SECURITY.md`
