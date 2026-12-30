# renesans/mailer

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

Пакет для формирования MIME-писем, шаблонов писем (inline и PHP-файлы), уведомлений с каналами `mail`/`memory`/`database` и опциональной очередью, асинхронной отправки через SMTP (с TLS и AUTH), DKIM-подписи и тестовых транспортов.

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

Опциональные интеграции (в `packages/mailer/composer.json` не объявлены):

- `renesans/application-bindings` — для `MailerServiceProvider` (`Renesans\Bindings\Mailer\MailerServiceProvider`), вынесенного в интеграционный пакет;
- `renesans/queue` — для фоновой доставки уведомлений через `Queue`/`Worker`; пакет mailer зависит только от абстракций `NotificationQueueInterface`/`CallbackNotificationQueue`, поэтому зависимость нужна приложению, которое передаёт queue-адаптер.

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
- `LogTransport`: PSR-3 `LoggerInterface`. Конструктор: `(LoggerInterface $logger, ?MessageRenderer $renderer = null, ?callable $context = null, string $level = LogLevel::INFO, ?int $maxBodyBytes = null, bool $includeBody = false)`. Логирует `from`, `to`, `cc`, `subject`, `message_id`, `mime_bytes`; тело письма (`body`) по умолчанию **не логируется**, чтобы не раскрывать токены сброса пароля/подтверждения в логах. Явное `includeBody: true` включает `body` (текст или HTML) и `body_bytes`; `maxBodyBytes` ограничивает `body` в байтах с сохранением валидного UTF-8. `bcc` в контекст не попадает. `context` — callback `(Message $message, string $mime): array`, результат добавляется в контекст. Уровень можно передать явно (`LogLevel::DEBUG`, `LogLevel::INFO` и т.д.).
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
    allowInsecureAuth: false,
));
```

`SmtpOptions` (readonly):

- `host` (обязателен), `port` (по умолчанию `25`, допустимо `1..65535`);
- `encryption`: `SmtpEncryption::None` (обычный TCP), `SmtpEncryption::StartTls` (`STARTTLS` после `EHLO`, повторный `EHLO`), `SmtpEncryption::Tls` (implicit TLS: TLS-рукопожатие сразу после TCP-подключения);
- `username` / `password` — опциональны; если `username` задан и метод не `None`, пароль обязателен;
- `authMethod`: `Auto` (PLAIN, затем LOGIN из возможностей сервера), `Plain`, `Login`, `None`. При `None` или без `username` аутентификация не выполняется. Если `username` задан, но сервер не рекламирует `AUTH`, выбрасывается `SmtpException` на этапе `AUTH`;
- `allowInsecureAuth`: по умолчанию `false`; `AUTH` (`PLAIN`/`LOGIN`) по незашифрованному соединению (`encryption: SmtpEncryption::None`) по умолчанию запрещён с `SmtpException` на этапе `AUTH`. Явное `true` разрешает передачу учётных данных без TLS (не рекомендуется). С `SmtpEncryption::StartTls` и `SmtpEncryption::Tls` опция не требуется;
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
- `AUTH PLAIN` (с initial response и обработкой `334`) и `AUTH LOGIN` отправляются только после установления TLS (`StartTls`/`Tls`) либо при явном `allowInsecureAuth: true`; иначе до подключения выбрасывается `SmtpException` на этапе `AUTH`. Пароль и base64-данные аутентификации никогда не попадают в текст исключений;
- `MAIL FROM` использует `sender`, если он задан, иначе `from`; `RCPT TO` отправляется для всех `to` + `cc` + `bcc`; `Bcc` отсутствует в MIME-заголовках;
- `DATA`: нормализация переводов строк к CRLF, dot-stuffing (каждая строка, начинающаяся с `.`, удваивается), завершение `\r\n.\r\n`, проверка `250`;
- после успешной отправки отправляется `QUIT`; ошибки `QUIT` игнорируются, сокет в любом случае закрывается в `finally`.

### Обработка ошибок SMTP

- `TransportException` — сетевые ошибки, таймауты, отказ подключения, ошибки TLS-рукопожатия, превышение лимита размера. Свойство/метод `getStage()`: `connect`, `tls`, `greeting`, `EHLO`, `HELO`, `STARTTLS`, `AUTH`, `MAIL FROM`, `RCPT TO`, `DATA`, `QUIT`, `send`.
- Запрещённый `AUTH` без TLS (без `allowInsecureAuth: true`) — `SmtpException` с `getStage() === 'AUTH'`, `getResponseCode() === null`.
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

## Шаблоны писем

Контракт рендерера:

```php
use Renesans\Mailer\Template\TemplateRendererInterface;

interface TemplateRendererInterface
{
    /**
     * @param array<string, mixed> $data
     */
    public function render(string $template, array $data = [], bool $escape = true): string;
}
```

### Строковые шаблоны

`Renesans\Mailer\Template\StringTemplateRenderer` подставляет `{{ path.to.value }}`:

- путь — вложенные ключи массива, публичные свойства объекта, `ArrayAccess` (`user.profile.name`, `items.0.title`);
- по умолчанию значения экранируются для HTML: `htmlspecialchars(..., ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8')`;
- `{{ value | raw }}` выводит значение без экранирования; `{{ value | e }}` / `escape` включает экранирование явно;
- `render($template, $data, escape: false)` отключает экранирование для всего шаблона;
- `null`, `false` -> пустая строка, `true` -> `1`, числа и `Stringable` приводятся к строке;
- отсутствующая переменная, незакрытый `{{`, некорректное выражение, неизвестный фильтр и непреобразуемое значение (массив/объект) выбрасывают `TemplateRenderException extends MailerException` с понятным сообщением.

```php
use Renesans\Mailer\Template\StringTemplateRenderer;

$renderer = new StringTemplateRenderer();
$renderer->render(
    '<p>Привет, {{ user.name }}!</p>{{ banner | raw }}',
    ['user' => ['name' => '<Иван & Co>'], 'banner' => '<hr>'],
);
// <p>Привет, &lt;Иван &amp; Co&gt;!</p><hr>
```

### PHP-файловые шаблоны

`Renesans\Mailer\Template\PhpFileTemplateRenderer(string $baseDirectory, ?string $layout = null)`:

- `$template` — относительный путь к `.php`-файлу внутри `$baseDirectory` (например, `emails/welcome.php`);
- запрещены абсолютные пути, `..`, `.`/пустые сегменты, `\`, null-байты, не-`.php` расширение и symlink-выход за пределы каталога (проверка через `realpath`);
- шаблон выполняется в изолированном замыкании: доступны `$data` (массив), извлечённые ключи данных (через `extract(..., EXTR_SKIP)`), хелпер `$esc($value)` для HTML-экранирования; можно как `echo`, так и `return` строки;
- опциональный `$layout`: дочерний шаблон рендерится первым и передаётся в layout как `$content` (данные тоже доступны), например:
  `layout.php`: `<html><body><?= $content ?></body></html>`;
- если строка не похожа на путь (нет `/`, `\`, не начинается с `.` и не заканчивается на `.php`), она рендерится как inline-шаблон через `StringTemplateRenderer` — это позволяет использовать `subjectTemplate('Заказ {{ order.id }}')` вместе с файловыми HTML/text-шаблонами. Inline-шаблоны layout не оборачивает.

PHP-шаблоны — доверенный код приложения; пользовательские данные передавайте через `$esc()` или `{{ ... }}`, а не вставляйте в PHP-код.

### MailMessage и отправка шаблонов

`Renesans\Mailer\MailMessage` — fluent-описание письма: `from()`, `sender()`, `to()`, `cc()`, `bcc()`, `replyTo()`, `subjectTemplate()`, `htmlTemplate()`, `textTemplate()`, `data(array)`, `with(key, value)`, `attach()`, `attachFile()`, `attachData()`, `header()`, `messageId()`, `date()`, `withMailer()`, `hasRecipients()`.

```php
use Renesans\Mailer\Address;
use Renesans\Mailer\Mailer;
use Renesans\Mailer\Transport\MemoryTransport;

$transport = new MemoryTransport();
$mailer = new Mailer(
    $transport,
    new Address('no-reply@example.com', 'Renesans'),
);

// Без отправки: MailMessage -> Message
$message = $mailer->renderMessage(
    $mailer->template()
        ->to('user@example.com', 'Пользователь')
        ->subjectTemplate('Заказ №{{ order.id }}')
        ->htmlTemplate('<p>Здравствуйте, {{ user.name }}!</p>{{ details | raw }}')
        ->textTemplate('Здравствуйте, {{ user.name }}!')
        ->data([
            'order' => ['id' => 42],
            'user' => ['name' => '<Иван>'],
            'details' => '<p>Детали заказа</p>',
        ])
        ->attachData('PDF', 'invoice.pdf', 'application/pdf'),
);

// Рендер + отправка; возвращает итоговый Message
$sent = $mailer->sendTemplate(
    (new \Renesans\Mailer\MailMessage())
        ->to('user@example.com')
        ->htmlTemplate('emails/welcome.php')
        ->textTemplate('Здравствуйте, {{ user.name }}')
        ->with('user', ['name' => 'Иван']),
);

// Альтернативно через mailer
$mailer->newMailMessage()
    ->to('user@example.com')
    ->htmlTemplate('emails/welcome.php')
    ->with('user', ['name' => 'Иван'])
    ->withMailer($mailer)
    ->send();
```

Правила рендеринга в `MailMessage`:

- `htmlTemplate` рендерится с включённым HTML-экранированием (`escape: true`);
- `textTemplate` и `subjectTemplate` — без HTML-экранирования (raw-текст);
- обязательны `from` (или `from` у `Mailer`) и хотя бы один из `textTemplate`/`htmlTemplate`;
- при наличии обоих формируется `multipart/alternative` (вместе с вложениями — `multipart/mixed`), MIME-сборка остаётся в `MessageRenderer`;
- ошибка рендера оборачивается в `TemplateRenderException extends MailerException` с контекстом поля: `Failed to render HTML template: Template variable "user.email" is missing`;
- `Mailer::getTemplateRenderer()` возвращает используемый рендерер (по умолчанию `StringTemplateRenderer`), его можно передать в конструктор `Mailer(..., templateRenderer: $renderer)`.

## Уведомления

Минимальный контракт уведомления:

```php
use Renesans\Mailer\MailMessage;
use Renesans\Mailer\Notification\Notification;

final class OrderShipped extends Notification
{
    public function __construct(private readonly int $orderId)
    {
    }

    /** @return list<string> каналы доставки */
    public function via(object $notifiable): array
    {
        return ['mail', 'database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return MailMessage::make()
            ->subjectTemplate('Заказ №{{ id }} отправлен')
            ->htmlTemplate('<p>Заказ №{{ id }} в пути</p>')
            ->textTemplate('Заказ №{{ id }} в пути')
            ->with('id', $this->orderId);
        // адресата MailChannel возьмёт из routeNotificationFor('mail'), если to не задан
    }

    /** @return array<string, mixed> payload для БД/логов/тестов */
    public function toArray(object $notifiable): array
    {
        return ['type' => 'order_shipped', 'order_id' => $this->orderId];
    }
}
```

`NotificationInterface` содержит `via(object $notifiable): array`, `toMail(object $notifiable): MailMessage`, `toArray(object $notifiable): array`. Базовый абстрактный `Notification` даёт `via() => ['mail']`, пустой `toArray()`, `maxAttempts() => 3` и `toMail()`, бросающий `NotificationException`, если не переопределён.

Маршрутизация получателя:

- `NotifiableInterface::routeNotificationFor(string $channel, ?NotificationInterface $notification = null): mixed`;
- trait `Notifiable` с `routeNotificationForMail()` / `notificationRoute()`;
- `AnonymousNotifiable` для разовых отправок: `(new AnonymousNotifiable())->route('mail', 'user@example.com')`;
- `MailChannel` использует заданных в `MailMessage` получателей, иначе спрашивает `routeNotificationFor('mail')`, затем `routeNotificationFor('email')` (строка, `Address`, список строк/`Address`). Без получателей — `NotificationException`.

`NotificationManager`:

```php
use Renesans\Mailer\Notification\Channel\DatabaseChannel;
use Renesans\Mailer\Notification\Channel\MailChannel;
use Renesans\Mailer\Notification\Channel\MemoryChannel;
use Renesans\Mailer\Notification\NotificationManager;

$memory = new MemoryChannel();
$database = new DatabaseChannel(function (object $notifiable, $notification, array $data): void {
    // сохранить $data в своей таблице/БД; жёсткой зависимости от БД нет
});

$manager = new NotificationManager(
    channels: [
        'mail' => new MailChannel($mailer),
        'memory' => $memory,
        'database' => $database,
    ],
    queueAdapter: $queueAdapter,   // см. ниже, опционально
    logger: $logger,               // PSR-3, опционально
);

$manager->send($notifiable, new OrderShipped(42));        // синхронно (или в очередь при ShouldQueue)
$manager->send($notifiable, $notification, queue: true);  // принудительно в очередь
$manager->sendNow($notifiable, $notification);            // синхронно, игнорируя ShouldQueue
$manager->sendLater($notifiable, $notification, delay: 60); // в очередь с задержкой
$manager->queue($notifiable, $notification, delay: 60);   // синоним sendLater
```

Каналы: `MailChannel` (рендерит `MailMessage` и отправляет через `Mailer`), `MemoryChannel` и его алиас `ArrayChannel` (in-memory записи `{notifiable, notification, data}` для тестов/логов), `DatabaseChannel(NotificationStoreInterface|callable)` (заготовка без БД-зависимости; `store(object $notifiable, NotificationInterface $notification, array $data)` для `NotificationStoreInterface`, либо callable с той же сигнатурой). Регистрация: `registerChannel($name, $channel)`, `hasChannel()`, `channel()`, `channels()`, `queueAdapter()`.

Контракт ошибок каналов:

- менеджер вызывает **все** каналы из `via()`, даже если предыдущий упал;
- ошибка или незарегистрированное имя канала логируются (`Notification channel failed`, контекст: `channel`, `notification`, `exception`, `message`; персональные данные и notifiable в лог не попадают) и собираются;
- после обработки всех каналов бросается один `NotificationException` с сообщением по каналам; все ошибки доступны через `failures(): array<string, Throwable>`, первая — в `getPrevious()`;
- если все каналы успешны, исключения нет; ошибки queue-адаптера пробрасываются как есть.

### Очередь и ретраи

Пакет не зависит от `renesans/queue` жёстко. Адаптер очереди — `NotificationQueueInterface::enqueue(object $notifiable, NotificationInterface $notification, ?int $delay = null, int $maxAttempts = 3): void`. Есть готовый `CallbackNotificationQueue(callable $callback)`; в приложении с `renesans/queue` достаточно передать колбэк, который кладёт job в `Queue`:

```php
use Renesans\Mailer\Notification\CallbackNotificationQueue;
use Renesans\Mailer\Notification\NotificationManager;

$queueAdapter = new CallbackNotificationQueue(
    function (object $notifiable, $notification, ?int $delay, int $maxAttempts) use ($queue): void {
        // job должен уметь сериализовать/восстановить $notifiable и $notification;
        // в handle() он вызывает $manager->sendNow($notifiable, $notification)
        $queue->push(
            new SendNotificationJob($notifiable, $notification),
            delaySeconds: $delay ?? 0,
            maxAttempts: $maxAttempts,
        );
    },
);
```

Для интеграции с `renesans/queue` приложению нужна зависимость `renesans/queue` (в `packages/mailer/composer.json` она не объявлена намеренно). Повторные попытки выполняет существующий `Worker`: `sendLater()`/`queue()` передаёт `$delay` и `$maxAttempts` (из `Notification::maxAttempts()`, по умолчанию 3), а job в `handle()` вызывает `sendNow()`; менеджер сам не делает retry и не держит блокировки.

Маркер очереди: `Renesans\Mailer\Notification\ShouldQueue` либо любой реализованный интерфейс с коротким именем `ShouldQueue` (включая `Renesans\Queue\ShouldQueue`) — определяется без ссылки на классы queue-пакета. `send()` с таким уведомлением идёт в `sendLater()`, `sendNow()` доставляет синхронно.

## Исключения

Все исключения наследуются от `Renesans\Mailer\Exception\MailerException extends RuntimeException`:

- `InvalidMessageException` — некорректное письмо/заголовки/вложение;
- `InvalidAddressException extends InvalidMessageException` — некорректный email или имя;
- `TemplateRenderException` — ошибка рендеринга шаблона (переменная не найдена, некорректное выражение, путь вне каталога, ошибка PHP-шаблона);
- `NotificationException` — ошибка канала/маршрута/конфигурации уведомлений, очередь недоступна и т.п.; `failures()` возвращает ошибки каналов;
- `TransportException` — транспортные ошибки, есть `getStage()`;
- `SmtpException extends TransportException` — ошибки SMTP, есть `getResponseCode()` и `getStage()`;
- `DkimException` — ошибки DKIM.

## Ограничения

- Нет SMTP pipelining, DSN, CHUNKING/BDAT, SMTPUTF8; используется классический `DATA`.
- Вложения читаются в память (в base64), потоковые вложения без `seekable` повторно не перечитываются.
- Текстовая/HTML-часть не проверяется на допустимость байтов UTF-8; кодируется как есть (quoted-printable/base64).
- Нет проверки подписи DKIM (только подпись) и нет автоматического обновления DNS-записей.
- Автоматического повторного подключения/retry при 4xx нет — исключение возвращается вызывающему коду.
- `LogTransport` не логирует `bcc`, полный MIME и тело письма по умолчанию (только при явном `includeBody: true`).
- Шаблоны: строковый рендерер поддерживает только подстановку `{{ path | raw|e }}` без циклов/условий/наследования; Markdown-шаблонов нет; PHP-шаблоны — доверенный код (экранируйте данные через `$esc()`); layout поддерживается только в `PhpFileTemplateRenderer`, секций нет.
- Уведомления: нет собственного транспорта/БД-хранилища — `DatabaseChannel` работает через `NotificationStoreInterface`/callable, файловый/Redis-лог и т.п. подключаются своими каналами; очередь только через `NotificationQueueInterface` (пакет `renesans/queue` опционален, retry/задержки выполняет его worker); ошибки каналов изолируются и агрегируются, но синхронная доставка не повторяется автоматически.
- `MailChannel` не имеет шаблонов уведомлений по умолчанию и не добавляет вложения автоматически — всё задаётся в `Notification::toMail()`.

## Сервис-провайдер (Application)

[`MailerServiceProvider`](../application-bindings/src/Mailer/MailerServiceProvider.php) собирает `Mailer`, транспорт,
`MessageRenderer` и опциональный `DkimSigner` из секции `mailer` (для совместимости со старым
`config/mail.php` поддерживается также секция `mail`, если секции `mailer` нет):

```php
<?php

declare(strict_types=1);

use Renesans\Application\Application;
use Renesans\Config\Config;
use Renesans\Config\Env;
use Renesans\Mailer\Mailer;
use Renesans\Bindings\Mailer\MailerServiceProvider;

$app = new Application(__DIR__, new Config([
    'mailer' => [
        'driver' => 'smtp', // smtp | log | memory | array | null
        'from' => [
            'address' => 'no-reply@example.com',
            'name' => 'My App',
        ],
        'smtp' => [
            'host' => 'smtp.example.com',
            'port' => 587,
            'encryption' => 'starttls', // none | starttls | tls
            'auth_method' => 'auto',    // auto | plain | login | none
            'username' => 'smtp-user',
            'password' => 'smtp-password',
            'timeout' => 10.0,
            'helo_domain' => 'example.com',
            'max_response_line_bytes' => 4096,
            'max_message_bytes' => null,
            'tls' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'ca_file' => null,
                'peer_name' => null,
                'allow_self_signed' => false,
            ],
        ],
        'log' => [
            'level' => 'info',
            'max_body_bytes' => null,
            'include_body' => false,
            // 'logger' => LoggerInterface instance or service id,
        ],
        'dkim' => [
            'domain' => 'example.com',
            'selector' => 'mail',
            'private_key' => '/run/secrets/dkim-private.pem', // PEM-строка, путь или RSA-ключ
            'headers' => ['From', 'To', 'Subject', 'Date', 'Message-ID', 'MIME-Version', 'Content-Type'],
            'header_canonicalization' => 'relaxed', // simple | relaxed
            'body_canonicalization' => 'relaxed',
            'body_length' => false,
            'timestamp' => null,
            'expiration' => null,
        ],
        'templates' => [
            'driver' => 'string', // string (inline) | php (file templates)
            // 'path' => 'templates', // для php: каталог относительно basePath или абсолютный
            // 'layout' => 'layout.php', // опциональный layout для php-шаблонов
        ],
        'notifications' => [
            'mail' => true,   // канал mail (по умолчанию true); false отключает, можно ChannelInterface/id
            'memory' => true, // MemoryChannel 'memory'
            'array' => true,  // ArrayChannel 'array'
            'database' => [
                'enabled' => true,
                // store: NotificationStoreInterface | callable | id сервиса
                'store' => 'app.notification_store',
            ],
            'channels' => [
                // 'sms' => SmsChannel instance or service id,
            ],
            // 'queue' => NotificationQueueInterface instance | callable | service id,
            // 'logger' => LoggerInterface instance | service id,
        ],
    ],
]), new Env());

$app->register(new MailerServiceProvider());
$app->boot();

$mailer = $app->get(Mailer::class);
$mailer->message()->to('user@example.com')->subject('Hi')->text('Body')->send();
```

- `driver` (также `default` или строковый `mailer`) — `smtp`, `log`, `memory`/`array` (оба создают
  `MemoryTransport`), `null`; по умолчанию `log`. Для `log` без зарегистрированного
  `LoggerInterface` используется `NullLogger`.
- `transport` — готовый `TransportInterface` или id сервиса в контейнере; имеет приоритет над
  `driver`. Транспорт также можно переопределить, заранее зарегистрировав
  `TransportInterface::class` в DI (как и `Mailer`, `MessageRenderer`, `MemoryTransport`,
  `DkimSigner`). Предварительно зарегистрированный `DkimSigner` подключается автоматически, если
  `dkim` не задан; `dkim: false` отключает подпись.
- `from` — массив `address`/`name`, строка или `Address`; по умолчанию `no-reply@example.com`.
- `smtp` — опции `SmtpOptions`; TLS-опции можно задавать как `smtp.tls.verify_peer` или плоско
  `smtp.verify_peer` (аналогично `verify_peer_name`, `ca_file`, `peer_name`, `allow_self_signed`).
- `log` — `level`, `max_body_bytes` (`null` без лимита), `include_body` (по умолчанию `false`),
  `logger` (инстанс или id сервиса; иначе `LoggerInterface` из контейнера/`NullLogger`).
- `dkim` — опции `DkimOptions`; также принимает `DkimSigner`-инстанс или `false`.
- `templates` — `driver` `string`/`inline` (по умолчанию `StringTemplateRenderer`) или
  `php`/`file`/`files` (`PhpFileTemplateRenderer`; обязателен `path`, опционально `layout`);
  также принимает готовый `TemplateRendererInterface`. Регистрируется как
  `TemplateRendererInterface::class` и передаётся в `Mailer`; заранее зарегистрированный сервис не
  перезаписывается.
- `notifications` — конфигурация `NotificationManager` (регистрируется всегда, по умолчанию с
  каналом `mail`): `mail` (`true`/`false`/`ChannelInterface`/id сервиса), `memory` и `array`
  (булевы флаги включения), `database` (`true` + `NotificationStoreInterface` в контейнере, либо
  `ChannelInterface`, `NotificationStoreInterface`, либо массив `enabled`/`store` где `store` —
  `NotificationStoreInterface`, callable или id сервиса), `channels` (map имя => `ChannelInterface`
  или id сервиса), `queue` (`NotificationQueueInterface`, callable или id сервиса — callable
  оборачивается в `CallbackNotificationQueue`), `logger` (`LoggerInterface`/id сервиса; иначе
  `LoggerInterface` из контейнера или `NullLogger`). Заранее зарегистрированный
  `NotificationManager::class` не перезаписывается.

Провайдер ленивый, не создаёт транспорт до первого разрешения `TransportInterface`/`Mailer` и
бросает `Renesans\Mailer\Exception\MailerException` при некорректной конфигурации. Для
самостоятельного подключения пакету нужна зависимость `renesans/application`; интеграция с
`renesans/queue` опциональна (адаптер `NotificationQueueInterface`/`CallbackNotificationQueue`,
сам пакет queue в `require` не входит).

## Тесты

```bash
docker compose exec -T php ./vendor/bin/phpunit --testsuite Mailer
docker compose exec -T php ./vendor/bin/phpstan analyse --memory-limit=1G packages/mailer
```

SMTP-тесты поднимают локальный тестовый SMTP-сервер (`tests/Fixtures/smtp_server.php`) отдельным PHP-процессом на `127.0.0.1:0`, поддерживают AUTH PLAIN/LOGIN, STARTTLS, implicit TLS, многострочные ответы, сценарные ошибки 4xx/5xx, таймауты и обрыв соединения. Для TLS используются самоподписанные сертификаты, генерируемые в temp-каталоге.
