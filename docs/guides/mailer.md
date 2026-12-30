# Почта: MIME, SMTP, DKIM и тестовые транспорты

Пакет: [`renesans/mailer`](https://github.com/ivlev-dev/renesans/blob/main/packages/mailer/README.md). Пространство имён `Renesans\Mailer`.

## Быстрый старт

```php
<?php

declare(strict_types=1);

use Renesans\Mailer\Address;
use Renesans\Mailer\Mailer;
use Renesans\Mailer\Transport\MemoryTransport;

$transport = new MemoryTransport();
$mailer = new Mailer($transport, new Address('noreply@example.com', 'Renesans'));

$mailer->message()
    ->to('user@example.com', 'Пользователь')
    ->subject('Добро пожаловать')
    ->text('Здравствуйте!')
    ->html('<p>Здравствуйте!</p>')
    ->send();

$message = $transport->last();
$mime = $transport->lastRendered();
```

`Message` неизменяем: `withSubject()`, `withText()`, `withHtml()`, `withTo()`, `withCc()`,
`withBcc()`, `withReplyTo()`, `withSender()`, `withFrom()`, `withAttachments()`,
`withAttachment()`, `withHeaders()`, `withHeader()`, `withMessageId()`, `withDate()`. Нужен хотя бы
один из `textBody`/`htmlBody`; `from` обязателен, `to` — минимум один адрес. Заголовки `From`,
`To`, `Subject`, `Date`, `Message-ID`, `MIME-Version`, `Content-*`, `DKIM-Signature` и др.
зарезервированы — переопределение через `withHeader()` даёт `InvalidMessageException`.

`Address` проверяет email через `filter_var`, запрещает CR/LF/управляющие символы и спецсимволы
заголовков, нормализует домен к нижнему регистру, кодирует не-ASCII имена в RFC 2047.
`Attachment::fromFile()`, `fromString()`, `fromStream()` поддерживают `disposition` (`attachment`
/`inline`) и `contentId`. `MessageRenderer` собирает MIME: `multipart/alternative` для text+html,
`multipart/mixed` с base64-вложениями (RFC 2231 `filename*=`), quoted-printable/7bit, CRLF,
`Bcc` не попадает в MIME-заголовки.

## SMTP

```php
use Renesans\Mailer\Transport\SmtpAuthMethod;
use Renesans\Mailer\Transport\SmtpEncryption;
use Renesans\Mailer\Transport\SmtpOptions;
use Renesans\Mailer\Transport\SmtpTransport;

$transport = new SmtpTransport(new SmtpOptions(
    host: 'smtp.example.com',
    port: 587,
    encryption: SmtpEncryption::StartTls,       // None | StartTls | Tls (implicit)
    username: 'user@example.com',
    password: $_ENV['MAIL_PASSWORD'],
    authMethod: SmtpAuthMethod::Auto,           // Auto | Plain | Login | None
    timeout: 10.0,
    heloDomain: 'example.com',
    verifyPeer: true,
    verifyPeerName: true,
    caFile: null,
    peerName: null,
    allowSelfSigned: false,
    allowInsecureAuth: false,
    maxResponseLineBytes: 4096,
    maxMessageBytes: null,
));

$mailer = new Mailer($transport, new Address('noreply@example.com'));
```

`SmtpTransport` — корутиновый неблокирующий клиент: `EHLO` с разбором возможностей (fallback на
`HELO`), `STARTTLS` + повторный `EHLO`, `AUTH PLAIN`/`LOGIN` (только после установления TLS
`StartTls`/`Tls` либо при явном opt-in `allowInsecureAuth: true`; иначе до подключения бросается
`SmtpException` на этапе `AUTH`), `MAIL FROM` (`sender` или `from`),
`RCPT TO` для `to`+`cc`+`bcc`, `DATA` с dot-stuffing и нормализацией CRLF, `QUIT`. Вне корутины с
незапущенным loop выполняется синхронный прогон; если loop уже запущен вне корутины —
`LogicException`. Пароль и base64-данные AUTH не попадают в текст исключений.

Ошибки: `TransportException` (сеть, таймаут, TLS, лимит размера) и `SmtpException` (ответ SMTP) с
`getStage()` (`connect`, `tls`, `greeting`, `EHLO`, `HELO`, `STARTTLS`, `AUTH`, `MAIL FROM`,
`RCPT TO`, `DATA`, `QUIT`, `send`) и `getResponseCode()`. Запрещённый `AUTH` без TLS (без
`allowInsecureAuth: true`) — `SmtpException` с `getStage() === 'AUTH'` и `getResponseCode() === null`.
Автоматического retry на 4xx нет.

## DKIM

```php
use Renesans\Mailer\Dkim\DkimCanonicalization;
use Renesans\Mailer\Dkim\DkimOptions;
use Renesans\Mailer\Dkim\DkimSigner;
use Renesans\Mailer\Mailer;

$dkim = new DkimSigner(new DkimOptions(
    domain: 'example.com',
    selector: 'mail',
    privateKey: '/run/secrets/dkim-private.pem', // PEM-строка, путь или OpenSSL-ключ (RSA)
    headers: ['From', 'To', 'Subject', 'Date', 'Message-ID', 'MIME-Version', 'Content-Type'],
    headerCanonicalization: DkimCanonicalization::Relaxed,
    bodyCanonicalization: DkimCanonicalization::Relaxed,
    bodyLength: false,
    timestamp: time(),
    expiration: time() + 86400,
));

$mailer = new Mailer($transport, new Address('noreply@example.com'), $dkim);
```

`DkimSigner::sign($mime)` канонизирует заголовки/тело по RFC 6376 (simple/relaxed), считает
`bh=`, подписывает RSA-SHA256 и добавляет `DKIM-Signature` в начало MIME. Ключ проверяется
`openssl_pkey_get_private()` и должен быть RSA; ошибки — `DkimException`.

## Транспорты и приложение

- `MemoryTransport` — `messages()`, `rendered()`, `last()`, `lastRendered()`, `count()`, `clear()`;
- `NullTransport` — письма отбрасываются;
- `LogTransport` — PSR-3 логгер; пишет `from`, `to`, `cc`, `subject`, `message_id`, `mime_bytes`;
  тело (`body`) по умолчанию **не логируется** (чтобы не раскрывать токены), включается только
  явным `includeBody: true`; `bcc` не попадает в контекст;
- `SmtpTransport` — см. выше.

В `skeleton` транспорт выбирается `MAIL_MAILER`: `smtp` в production, `memory` в остальных
окружениях по умолчанию; также доступны `null` и `log` (только локальная отладка — логирует
письмо с токеном). Для тестов используйте `MemoryTransport` или `FakeMailer`/`MailerTester` из
`renesans/testing`.

## Ограничения

- Нет SMTP pipelining, DSN, CHUNKING/BDAT и SMTPUTF8 — используется классический `DATA`.
- Вложения читаются в память (base64); не-seekable потоковые вложения повторно не перечитываются.
- Нет автоматического retry/очереди при 4xx — повторяйте через `renesans/queue` или свой обработчик.
- Нет проверки входящих DKIM-подписей и автоматического обновления DNS-записей.
- Текст/HTML не валидируются на UTF-8-корректность; кодируются как есть.
- `LogTransport` не пишет тело по умолчанию, но при `includeBody: true` может раскрыть токены —
  не включайте его в production.
- Не поддерживаются S/MIME и PGP-шифрование писем.

## Тесты

```bash
docker compose exec -T php ./vendor/bin/phpunit --testsuite Mailer
docker compose exec -T php ./vendor/bin/phpstan analyse --memory-limit=1G packages/mailer
```

## Шаблоны писем

- `TemplateRendererInterface::render(string $template, array $data = [], bool $escape = true): string`.
- `StringTemplateRenderer` — подстановка `{{ path.to.value }}` (вложенные массивы, публичные
  свойства, `ArrayAccess`), HTML-экранирование по умолчанию
  (`ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5`), фильтры `| raw`, `| e`/`escape`; отсутствующий
  ключ/незакрытый `{{`/неизвестный фильтр → `TemplateRenderException`.
- `PhpFileTemplateRenderer(string $baseDirectory, ?string $layout = null)` — PHP-файл
  относительно base-каталога; запрещены `..`, абсолютные пути, `\`, null-байты, не-`.php`,
  symlink-выход (проверка `realpath`); шаблон выполняется в изолированном замыкании (доступны
  `$data`, извлечённые ключи и `$esc($value)`); layout получает `$content`; строки без признаков
  пути рендерятся как inline-шаблоны.
- `MailMessage` — fluent-билдер письма: `from/sender/to/cc/bcc/replyTo/subjectTemplate/
  htmlTemplate/textTemplate/data/with/attach/attachFile/attachData/header/messageId/date/
  withMailer`; `toMessage()`, `send()`. `Mailer`: `renderMessage()`, `sendTemplate()`,
  `template()`, `newMailMessage()`, опциональный `TemplateRendererInterface`.
- Правила: HTML-шаблон экранируется (`escape: true`), text/subject — без HTML-экранирования;
  нужен `from` (или у `Mailer`) и хотя бы один из text/html; оба → `multipart/alternative`
  (+ вложения → `multipart/mixed`).

```php
$sent = $mailer->sendTemplate(
    (new \Renesans\Mailer\MailMessage())
        ->to('user@example.com')
        ->subjectTemplate('Заказ №{{ order.id }}')
        ->htmlTemplate('emails/order.php')
        ->textTemplate('Заказ №{{ order.id }} отправлен')
        ->with('order', ['id' => 42])
);
```

## Уведомления и каналы

- `NotificationInterface`/`Notification`, `NotifiableInterface`/trait `Notifiable`,
  `AnonymousNotifiable`: `via(object $notifiable): array`, `toMail()`, `toArray()`, `maxAttempts()`.
- Каналы: `MailChannel` (маршрутизация `routeNotificationFor('mail'|'email')`),
  `MemoryChannel`/`ArrayChannel`, `DatabaseChannel` (через `NotificationStoreInterface` или
  callable; без жёсткой зависимости от БД), свои каналы — `ChannelInterface`.
- `NotificationManager`: `send()` (учитывает `ShouldQueue`), `sendNow()` (синхронно),
  `sendLater($notifiable, $notification, ?int $delay = null)`, `queue()`, `registerChannel()`,
  `channel()`. Ошибки всех каналов логируются без PII и агрегируются в
  `NotificationException::failures()`; каналы всё равно пытаются выполниться.
- Очередь: `NotificationQueueInterface` + `CallbackNotificationQueue(callable)`; в приложении с
  `renesans/queue` колбэк кладёт job, который в `handle()` вызывает `sendNow()`. Маркер
  `ShouldQueue` (`Renesans\Mailer\Notification\ShouldQueue` или любой интерфейс с коротким
  именем `ShouldQueue`, включая очереди пакета) включает фоновую отправку; `maxAttempts()`
  передаётся в job/очередь.
- `Renesans\Bindings\Mailer\MailerServiceProvider` (из `renesans/application-bindings`): регистрирует `TemplateRendererInterface`, `NotificationManager`,
  `MailChannel` и каналы из `mailer.notifications`/`mail.notifications`, шаблоны из
  `mailer.templates`; существующие сервисы в контейнере не перезаписываются.
- Ограничения: строковые шаблоны без условий/циклов, layout только у PHP-рендерера; фоновые
  ретраи обеспечивает очередь (`Worker`), сам менеджер их не выполняет.
