# renesans/mailer

Пакет для формирования MIME-писем, асинхронной отправки через SMTP (с TLS и AUTH), DKIM-подписи и тестовых транспортов.

## Установка

Пакет входит в монорепозиторий Renesans. Требования:

- PHP `^8.6`
- `ext-openssl`
- `psr/http-message ^2.0` (`StreamInterface` для вложений-потоков)
- `psr/log ^3.0`
- `renesans/coroutine ^0.1.0`
- `renesans/event-loop ^0.1.0`

PSR-4: `Renesans\Mailer\` -> `packages/mailer/src/`, тесты `Renesans\Mailer\Tests\` -> `packages/mailer/tests/`.

Пакет не использует `mb_*`, поэтому работает и без `ext-mbstring`.

## Быстрый старт

```php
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

Явное создание письма:

```php
use Renesans\Mailer\Address;
use Renesans\Mailer\Message;

$message = new Message(
    from: new Address('noreply@example.com'),
    to: [new Address('user@example.com')],
    subject: 'Тема',
    textBody: 'Текст письма',
    htmlBody: '<p>Текст письма</p>',
    messageId: '<id@example.com>',
);
```

`Message` неизменяем: методы `withSubject()`, `withText()`, `withHtml()`, `withTo()`, `withCc()`, `withBcc()`, `withReplyTo()`, `withSender()`, `withFrom()`, `withAttachments()`, `withAttachment()`, `withHeaders()`, `withHeader()`, `withMessageId()`, `withDate()` возвращают новый экземпляр.

## Адреса, сообщения, вложения

`Address` (`readonly`) принимает `email` и опциональный `name`:

- email проверяется через `filter_var(..., FILTER_VALIDATE_EMAIL)`;
- запрещены управляющие символы, CR/LF, `,`, `<`, `>` в email и имени;
- домен email нормализуется к нижнему регистру, локальная часть сохраняется;
- `format()` / `toString()` формируют `Name <email>`; ASCII-имя с безопасными символами выводится как есть, имя со спецсимволами — в quoted-string с экранированием, не-ASCII имя — в RFC 2047 base64 encoded-words (`=?UTF-8?B?...?=`) с разбиением на слова длиной не более 75 символов;
- `equals()` сравнивает email без учёта регистра и имя строго.

`Message`:

- `from` обязателен, `to` содержит минимум один адрес, поддерживаются `cc`, `bcc`, `replyTo`, `sender`;
- обязателен хотя бы один из `textBody` / `htmlBody` (пустая строка допустима);
- запрещены CR/LF и управляющие символы в `subject`, значениях и именах заголовков, а также инъекции в адресах;
- зарезервированные пользовательские заголовки: `From`, `Sender`, `To`, `Cc`, `Bcc`, `Reply-To`, `Subject`, `Date`, `Message-ID`, `MIME-Version`, `Content-*`, `Return-Path`, `Received`, `DKIM-Signature`, `Authentication-Results` (регистр не важен); попытка переопределить их выбрасывает `InvalidMessageException`;
- `messageId` нормализуется к виду `<...@...>`.

`Attachment` (`readonly`): `fromString()`, `fromStream(StreamInterface)`, `fromFile()`; поддерживает `disposition` (`attachment` или `inline`) и `contentId` для inline-картинок. Имя файла проверяется на пустоту, `.`/`..`, CR/LF/управляющие символы и разделители путей. `content()` читает строку или поток, `size()` возвращает размер.

## MIME-рендеринг

`MessageRenderer::render(Message): string` собирает полное RFC 5322/MIME письмо:

- заголовки `Date`, `Message-ID` (генерируются при отсутствии), `From`, `Sender`, `To`, `Cc`, `Reply-To`, `Subject`, пользовательские заголовки, `MIME-Version: 1.0`;
- `Subject` и display names кодируются в RFC 2047 `UTF-8` base64 при не-ASCII;
- заголовки переносятся (folding) по пробелам с ограничением длины строки;
- текст и HTML: `text/plain; charset=UTF-8` / `text/html; charset=UTF-8`, при наличии обоих — `multipart/alternative`;
- вложения — `multipart/mixed`, для каждого вложения `Content-Type`, `Content-Disposition` (`filename` или RFC 2231 `filename*=UTF-8''...`), опционально `Content-ID`, `Content-Transfer-Encoding: base64`;
- текст кодируется как `7bit`, если это безопасный ASCII с корректными переводами строк и длиной строк не более 998 байт, иначе `quoted-printable`;
- base64-строки — по 76 символов, все переводы строк — CRLF;
- `Bcc` никогда не попадает в заголовки MIME, но используется SMTP-транспортом для конверта;
- dot-stuffing выполняется не рендерером, а SMTP-транспортом.

`MessageRenderer` не является `final` и может быть заменён наследником (например, в тестах).

## Транспорты

Интерфейс:

```php
interface TransportInterface
{
    public function send(Message $message, ?string $mime = null): void;
}
```

Второй параметр — опциональное уже отрендеренное (и, например, DKIM-подписанное) MIME-письмо. `Mailer` всегда передаёт отрендеренный MIME, поэтому DKIM-подпись, созданная в `Mailer`, реально уходит в SMTP и сохраняется в `MemoryTransport`. Если `mime` не передан (прямой вызов транспорта), транспорт рендерит письмо сам.

- `MemoryTransport`: хранит письма и MIME. API: `messages(): list<Message>`, `rendered(): list<string>`, `last(): ?Message`, `lastRendered(): ?string`, `count()`, `clear()`.
- `NullTransport`: ничего не делает.
- `LogTransport`: PSR-3 `LoggerInterface`. Конструктор: `(LoggerInterface $logger, ?MessageRenderer $renderer = null, ?callable $context = null, string $level = LogLevel::INFO, ?int $maxBodyBytes = null)`. Логирует `from`, `to`, `cc`, `subject`, `message_id`, `body` (текст или HTML), `mime_bytes`; `bcc` в контекст не попадает. `maxBodyBytes` ограничивает тело в байтах с сохранением валидного UTF-8. `context` — callback `(Message $message, string $mime): array`, результат добавляется в контекст. Уровень можно передать явно (`LogLevel::DEBUG`, `LogLevel::INFO` и т.д.).
- `SmtpTransport`: асинхронный корутиновый SMTP-клиент (см. ниже).

### SMTP

```php
use Renesans\Mailer\Transport\SmtpAuthMethod;
use Renesans\Mailer\Transport\SmtpEncryption;
use Renesans\Mailer\Transport\SmtpOptions;
use Renesans\Mailer\Transport\SmtpTransport;

$transport = new SmtpTransport(new SmtpOptions(
    host: 'smtp.example.com',
    port: 587,
    encryption: SmtpEncryption::StartTls,
    username: 'user@example.com',
    password: 'secret',
    authMethod: SmtpAuthMethod::Auto,
    timeout: 10.0,
    heloDomain: 'example.com',
    verifyPeer: true,
    verifyPeerName: true,
    caFile: null,
    peerName: null,
    allowSelfSigned: false,
    maxResponseLineBytes: 4096,
    maxMessageBytes: null,
));
```

`SmtpOptions` (readonly):

- `host` (обязателен), `port` (по умолчанию `25`, допустимо `1..65535`);
- `encryption`: `SmtpEncryption::None` (обычный TCP), `SmtpEncryption::StartTls` (`STARTTLS` после `EHLO`, повторный `EHLO`), `SmtpEncryption::Tls` (implicit TLS: TLS-рукопожатие сразу после TCP-подключения);
- `username` / `password` — опциональны; если `username` задан и метод не `None`, пароль обязателен;
- `authMethod`: `Auto` (PLAIN, затем LOGIN из возможностей сервера), `Plain`, `Login`, `None`. При `None` или без `username` аутентификация не выполняется. Если `username` задан, но сервер не рекламирует `AUTH`, выбрасывается `SmtpException` на этапе `AUTH`;
- `timeout` — таймаут в секундах на подключение, TLS-рукопожатие, чтение ответа и запись (по умолчанию `10.0`); должен быть положительным конечным числом;
- `heloDomain` — имя для `EHLO`/`HELO` (по умолчанию `gethostname()` или `localhost`);
- TLS: `verifyPeer` (по умолчанию `true`), `verifyPeerName` (по умолчанию `true`), `caFile`, `peerName` (по умолчанию `host`), `allowSelfSigned` (по умолчанию `false`);
- `maxResponseLineBytes` — лимит длины строки ответа (по умолчанию `4096`);
- `maxMessageBytes` — локальный лимит размера MIME-письма (по умолчанию без лимита). Дополнительно учитывается `SIZE` из возможностей сервера.

Поведение `SmtpTransport`:

- работает внутри корутины (событийный цикл текущей корутины). Вне корутины, если событийный цикл не запущен, выполняется синхронный режим через собственный прогон локального `EventLoop` (удобно для CLI и тестов); если цикл уже запущен вне корутины — `LogicException`;
- подключение неблокирующим `stream_socket_client` с асинхронным ожиданием готовности и таймаутом;
- чтение многострочных ответов `250-...` / `250 ...`, проверка кодов, лимит длины строки и количества строк, обработка EOF/обрыва соединения;
- `EHLO` с разбором возможностей; при ответе `500`/`502`/`504` — fallback на `HELO`;
- `STARTTLS`: требует рекламации `STARTTLS`, проверяет `220`, включает TLS с контекстом проверки сертификата и повторяет `EHLO`;
- `AUTH PLAIN` (с initial response и обработкой `334`) и `AUTH LOGIN`; пароль и base64-данные аутентификации никогда не попадают в текст исключений;
- `MAIL FROM` использует `sender`, если он задан, иначе `from`; `RCPT TO` отправляется для всех `to` + `cc` + `bcc`; `Bcc` отсутствует в MIME-заголовках;
- `DATA`: нормализация переводов строк к CRLF, dot-stuffing (каждая строка, начинающаяся с `.`, удваивается), завершение `\r\n.\r\n`, проверка `250`;
- после успешной отправки отправляется `QUIT`; ошибки `QUIT` игнорируются, сокет в любом случае закрывается в `finally`.

### Обработка ошибок SMTP

- `TransportException` — сетевые ошибки, таймауты, отказ подключения, ошибки TLS-рукопожатия, превышение лимита размера. Свойство/метод `getStage()`: `connect`, `tls`, `greeting`, `EHLO`, `HELO`, `STARTTLS`, `AUTH`, `MAIL FROM`, `RCPT TO`, `DATA`, `QUIT`, `send`.
- `SmtpException extends TransportException` — ошибки SMTP-протокола и неожиданные коды ответов. Дополнительно `getResponseCode(): ?int` (например, `535`, `550`, `450`) и `getStage(): ?string`.

## DKIM

```php
use Renesans\Mailer\Dkim\DkimCanonicalization;
use Renesans\Mailer\Dkim\DkimOptions;
use Renesans\Mailer\Dkim\DkimSigner;
use Renesans\Mailer\Mailer;

$signer = new DkimSigner(new DkimOptions(
    domain: 'example.com',
    selector: 'mail',
    privateKey: '/path/to/dkim-private.pem',
    headers: ['From', 'To', 'Subject', 'Date', 'Message-ID', 'MIME-Version', 'Content-Type'],
    headerCanonicalization: DkimCanonicalization::Relaxed,
    bodyCanonicalization: DkimCanonicalization::Relaxed,
    bodyLength: false,
    timestamp: time(),
    expiration: time() + 86400,
));

$mailer = new Mailer($transport, new Address('noreply@example.com'), $signer);
```

`DkimOptions` (readonly):

- `domain`, `selector` — валидируются;
- `privateKey` — PEM-строка, путь к PEM-файлу или `OpenSSLAsymmetricKey`; ключ проверяется через `openssl_pkey_get_private()` и должен быть RSA;
- `headers` — список подписываемых заголовков (по умолчанию `From`, `To`, `Subject`, `Date`, `Message-ID`, `MIME-Version`, `Content-Type`); отсутствующие в письме заголовки пропускаются; в `h=` попадают реально подписанные имена в нижнем регистре;
- `headerCanonicalization`: `Simple` или `Relaxed`;
- `bodyCanonicalization`: `Simple` или `Relaxed`; поддержаны все 4 комбинации;
- `bodyLength`: `false` (по умолчанию) или неотрицательное число — добавляет тег `l=` и хэширует только первые `l` байт канонизированного тела;
- `timestamp` / `expiration` — опциональные положительные целые, добавляют `t=` / `x=`; `expiration` должен быть больше `timestamp`.

`DkimSigner::sign(string $mime): string`:

- канонизирует выбранные заголовки и тело по RFC 6376 (relaxed: нижний регистр имени, развёртка и схлопывание WSP, удаление хвостовых пробелов; simple: точное сохранение; тело: нормализация CRLF, удаление пустых строк в конце, пустое тело -> один CRLF);
- вычисляет `bh=` (SHA-256 base64), собирает `DKIM-Signature` с `v=1; a=rsa-sha256; c=...; d=...; s=...; q=dns/txt; h=...; [t=; x=; l=] bh=...; b=`, переносит строки;
- подписывает `openssl_sign(..., OPENSSL_ALGO_SHA256)` и добавляет готовый заголовок в начало MIME;
- ошибки ключа, конфигурации и подписи — `DkimException`.

Чтобы отправить подписанное письмо, передайте `DkimSigner` в `Mailer`; `Mailer::render()` вернёт подписанный MIME, который попадёт в транспорт.

## Исключения

Все исключения наследуются от `Renesans\Mailer\Exception\MailerException extends RuntimeException`:

- `InvalidMessageException` — некорректное письмо/заголовки/вложение;
- `InvalidAddressException extends InvalidMessageException` — некорректный email или имя;
- `TransportException` — транспортные ошибки, есть `getStage()`;
- `SmtpException extends TransportException` — ошибки SMTP, есть `getResponseCode()` и `getStage()`;
- `DkimException` — ошибки DKIM.

## Ограничения

- Нет SMTP pipelining, DSN, CHUNKING/BDAT, SMTPUTF8; используется классический `DATA`.
- Вложения читаются в память (в base64), потоковые вложения без `seekable` повторно не перечитываются.
- Текстовая/HTML-часть не проверяется на допустимость байтов UTF-8; кодируется как есть (quoted-printable/base64).
- Нет проверки подписи DKIM (только подпись) и нет автоматического обновления DNS-записей.
- Автоматического повторного подключения/retry при 4xx нет — исключение возвращается вызывающему коду.
- `LogTransport` не логирует `bcc` и полный MIME по умолчанию.

## Тесты

```bash
docker compose exec -T php ./vendor/bin/phpunit --testsuite Mailer
docker compose exec -T php ./vendor/bin/phpstan analyse --memory-limit=1G packages/mailer
```

SMTP-тесты поднимают локальный тестовый SMTP-сервер (`tests/Fixtures/smtp_server.php`) отдельным PHP-процессом на `127.0.0.1:0`, поддерживают AUTH PLAIN/LOGIN, STARTTLS, implicit TLS, многострочные ответы, сценарные ошибки 4xx/5xx, таймауты и обрыв соединения. Для TLS используются самоподписанные сертификаты, генерируемые в temp-каталоге.
