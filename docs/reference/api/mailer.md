# Пакет `renesans/mailer`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\Mailer`, `Renesans\Mailer\Dkim`, `Renesans\Mailer\Exception`, `Renesans\Mailer\Notification`, `Renesans\Mailer\Notification\Channel`, `Renesans\Mailer\Template`, `Renesans\Mailer\Transport`. Публичных типов: 45.

## `Renesans\Mailer\Address`

**final readonly class** · namespace `Renesans\Mailer`

- Реализует: `Stringable`

**Properties**

- `public readonly ?string $name`
- `public readonly string $email`

**Methods**

- `public function __construct(string $email, ?string $name = null)`
- `public function __toString(): string`
- `public function equals(Renesans\Mailer\Address $other): bool`
- `public function format(): string`
- `public static function fromString(string $address): Renesans\Mailer\Address`
- `public function toString(): string`

## `Renesans\Mailer\Attachment`

**final readonly class** · namespace `Renesans\Mailer`

**Properties**

- `public readonly ?string $contentId`
- `public readonly Psr\Http\Message\StreamInterface|string $data`
- `public readonly string $contentType`
- `public readonly string $disposition`
- `public readonly string $filename`

**Methods**

- `public function __construct(string $filename, string $contentType, Psr\Http\Message\StreamInterface|string $data, string $disposition = 'attachment', ?string $contentId = null)`
- `public function content(): string`
- `public static function fromFile(string $path, ?string $filename = null, ?string $contentType = null, string $disposition = 'attachment', ?string $contentId = null): Renesans\Mailer\Attachment`
- `public static function fromStream(Psr\Http\Message\StreamInterface $stream, string $filename, ?string $contentType = null, string $disposition = 'attachment', ?string $contentId = null): Renesans\Mailer\Attachment`
- `public static function fromString(string $data, string $filename, ?string $contentType = null, string $disposition = 'attachment', ?string $contentId = null): Renesans\Mailer\Attachment`
- `public function size(): int`

## `Renesans\Mailer\Dkim\DkimCanonicalization`

**final enum** · namespace `Renesans\Mailer\Dkim`

- Реализует: `BackedEnum`, `UnitEnum`

**Properties**

- `public readonly string $name`
- `public readonly string $value`

**Methods**

- `public static function cases(): array`
- `public static function from(string|int $value): static`
- `public static function tryFrom(string|int $value): ?static`

## `Renesans\Mailer\Dkim\DkimOptions`

**final readonly class** · namespace `Renesans\Mailer\Dkim`

**Cases / Constants**

- `public const DEFAULT_HEADERS = [0 => 'From', 1 => 'To', 2 => 'Subject', 3 => 'Date', 4 => 'Message-ID', 5 => 'MIME-Version', 6 => 'Content-Type']`

**Properties**

- `public readonly ?int $expiration`
- `public readonly ?int $timestamp`
- `public readonly Renesans\Mailer\Dkim\DkimCanonicalization $bodyCanonicalization`
- `public readonly Renesans\Mailer\Dkim\DkimCanonicalization $headerCanonicalization`
- `public readonly array $headers`
- `public readonly int|false $bodyLength`
- `public readonly string $domain`
- `public readonly string $privateKey`
- `public readonly string $selector`

**Methods**

- `public function __construct(string $domain, string $selector, OpenSSLAsymmetricKey|string $privateKey, array $headers = self::DEFAULT_HEADERS, Renesans\Mailer\Dkim\DkimCanonicalization $headerCanonicalization = Renesans\Mailer\Dkim\DkimCanonicalization::Relaxed, Renesans\Mailer\Dkim\DkimCanonicalization $bodyCanonicalization = Renesans\Mailer\Dkim\DkimCanonicalization::Relaxed, int|false $bodyLength = false, ?int $timestamp = null, ?int $expiration = null)`

## `Renesans\Mailer\Dkim\DkimSigner`

**final class** · namespace `Renesans\Mailer\Dkim`

**Methods**

- `public function __construct(Renesans\Mailer\Dkim\DkimOptions $options)`
- `public function getOptions(): Renesans\Mailer\Dkim\DkimOptions`
- `public function sign(string $mime): string`

## `Renesans\Mailer\Exception\DkimException`

**final class** · namespace `Renesans\Mailer\Exception`

- Наследует: `Renesans\Mailer\Exception\MailerException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Mailer\Exception\InvalidAddressException`

**final class** · namespace `Renesans\Mailer\Exception`

- Наследует: `Renesans\Mailer\Exception\InvalidMessageException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Mailer\Exception\InvalidMessageException`

**class** · namespace `Renesans\Mailer\Exception`

- Наследует: `Renesans\Mailer\Exception\MailerException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Mailer\Exception\MailerException`

**class** · namespace `Renesans\Mailer\Exception`

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Mailer\Exception\NotificationException`

**class** · namespace `Renesans\Mailer\Exception`

- Наследует: `Renesans\Mailer\Exception\MailerException`
- Реализует: `Stringable`, `Throwable`

**Methods**

- `public function __construct(string $message, array $failures = [], ?Throwable $previous = null)`
- `public function failures(): array` — Channel failures collected while dispatching a notification.

## `Renesans\Mailer\Exception\SmtpException`

**final class** · namespace `Renesans\Mailer\Exception`

- Наследует: `Renesans\Mailer\Exception\TransportException`
- Реализует: `Stringable`, `Throwable`

**Properties**

- `public readonly ?int $responseCode`

**Methods**

- `public function __construct(string $message, ?int $responseCode = null, ?string $stage = null)`
- `public function getResponseCode(): ?int`

## `Renesans\Mailer\Exception\TemplateRenderException`

**class** · namespace `Renesans\Mailer\Exception`

- Наследует: `Renesans\Mailer\Exception\MailerException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Mailer\Exception\TransportException`

**class** · namespace `Renesans\Mailer\Exception`

- Наследует: `Renesans\Mailer\Exception\MailerException`
- Реализует: `Stringable`, `Throwable`

**Properties**

- `public readonly ?string $stage`

**Methods**

- `public function __construct(string $message, ?string $stage = null, ?Throwable $previous = null)`
- `public function getStage(): ?string`

## `Renesans\Mailer\MailMessage`

**final class** · namespace `Renesans\Mailer`

Fluent message definition whose subject and bodies are rendered from templates (inline string templates or PHP files depending on the configured renderer). HTML templates are escaped by default (\`{{ user.name }}\`); use \`{{ value \| raw }}\` for trusted HTML. Text and subject templates are rendered without HTML escaping.

**Methods**

- `public function __construct(?Renesans\Mailer\Address $defaultFrom = null, ?Renesans\Mailer\Mailer $mailer = null)`
- `public function attach(Renesans\Mailer\Attachment $attachment): Renesans\Mailer\MailMessage`
- `public function attachData(string $data, string $filename, ?string $contentType = null, string $disposition = 'attachment', ?string $contentId = null): Renesans\Mailer\MailMessage`
- `public function attachFile(string $path, ?string $filename = null, ?string $contentType = null, string $disposition = 'attachment', ?string $contentId = null): Renesans\Mailer\MailMessage`
- `public function bcc(Renesans\Mailer\Address|string $address, ?string $name = null): Renesans\Mailer\MailMessage`
- `public function cc(Renesans\Mailer\Address|string $address, ?string $name = null): Renesans\Mailer\MailMessage`
- `public function data(array $data): Renesans\Mailer\MailMessage`
- `public function date(?DateTimeImmutable $date): Renesans\Mailer\MailMessage`
- `public function from(Renesans\Mailer\Address|string $address, ?string $name = null): Renesans\Mailer\MailMessage`
- `public function hasRecipients(): bool`
- `public function header(string $name, string $value): Renesans\Mailer\MailMessage`
- `public function htmlTemplate(string $template): Renesans\Mailer\MailMessage`
- `public static function make(?Renesans\Mailer\Address $defaultFrom = null, ?Renesans\Mailer\Mailer $mailer = null): Renesans\Mailer\MailMessage`
- `public function messageId(?string $messageId): Renesans\Mailer\MailMessage`
- `public function replyTo(Renesans\Mailer\Address|string $address, ?string $name = null): Renesans\Mailer\MailMessage`
- `public function send(?Renesans\Mailer\Mailer $mailer = null): Renesans\Mailer\Message`
- `public function sender(Renesans\Mailer\Address|string $address, ?string $name = null): Renesans\Mailer\MailMessage`
- `public function subjectTemplate(string $template): Renesans\Mailer\MailMessage`
- `public function textTemplate(string $template): Renesans\Mailer\MailMessage`
- `public function to(Renesans\Mailer\Address|string $address, ?string $name = null): Renesans\Mailer\MailMessage`
- `public function toMessage(Renesans\Mailer\Template\TemplateRendererInterface $renderer, ?Renesans\Mailer\Address $defaultFrom = null): Renesans\Mailer\Message`
- `public function with(string $key, mixed $value): Renesans\Mailer\MailMessage`
- `public function withMailer(Renesans\Mailer\Mailer $mailer): Renesans\Mailer\MailMessage`

## `Renesans\Mailer\Mailer`

**final class** · namespace `Renesans\Mailer`

**Methods**

- `public function __construct(Renesans\Mailer\Transport\TransportInterface $transport, ?Renesans\Mailer\Address $defaultFrom = null, ?Renesans\Mailer\Dkim\DkimSigner $signer = null, ?Renesans\Mailer\MessageRenderer $renderer = null, ?Renesans\Mailer\Template\TemplateRendererInterface $templateRenderer = null)`
- `public function getDefaultFrom(): ?Renesans\Mailer\Address`
- `public function getRenderer(): Renesans\Mailer\MessageRenderer`
- `public function getSigner(): ?Renesans\Mailer\Dkim\DkimSigner`
- `public function getTemplateRenderer(): Renesans\Mailer\Template\TemplateRendererInterface`
- `public function message(): Renesans\Mailer\MessageBuilder`
- `public function newMailMessage(): Renesans\Mailer\MailMessage`
- `public function newMessage(): Renesans\Mailer\MessageBuilder`
- `public function render(Renesans\Mailer\Message $message): string`
- `public function renderMessage(Renesans\Mailer\MailMessage $message): Renesans\Mailer\Message` — Render a template-based message into an immutable Message without sending it.
- `public function send(Renesans\Mailer\Message|Renesans\Mailer\MessageBuilder $message): void`
- `public function sendTemplate(Renesans\Mailer\MailMessage $message): Renesans\Mailer\Message` — Render a template-based message, send it through the transport and return the rendered Message.
- `public function template(): Renesans\Mailer\MailMessage`
- `public function transport(): Renesans\Mailer\Transport\TransportInterface`

## `Renesans\Mailer\MailerServiceProvider`

**final class** · namespace `Renesans\Mailer`

- Реализует: `Renesans\Application\ServiceProviderInterface`

**Methods**

- `public function boot(Renesans\Application\Application $app): void`
- `public function register(Renesans\Application\Application $app): void`

## `Renesans\Mailer\Message`

**final readonly class** · namespace `Renesans\Mailer`

**Properties**

- `public readonly ?DateTimeImmutable $date`
- `public readonly ?Renesans\Mailer\Address $sender`
- `public readonly ?string $htmlBody`
- `public readonly ?string $messageId`
- `public readonly ?string $textBody`
- `public readonly Renesans\Mailer\Address $from`
- `public readonly array $attachments`
- `public readonly array $bcc`
- `public readonly array $cc`
- `public readonly array $headers`
- `public readonly array $replyTo`
- `public readonly array $to`
- `public readonly string $subject`

**Methods**

- `public function __construct(Renesans\Mailer\Address $from, array $to, string $subject = '', ?string $textBody = null, ?string $htmlBody = null, array $cc = [], array $bcc = [], array $replyTo = [], ?Renesans\Mailer\Address $sender = null, array $attachments = [], array $headers = [], ?string $messageId = null, ?DateTimeImmutable $date = null)`
- `public static function builder(?Renesans\Mailer\Address $defaultFrom = null): Renesans\Mailer\MessageBuilder`
- `public function withAttachment(Renesans\Mailer\Attachment $attachment): Renesans\Mailer\Message`
- `public function withAttachments(array $attachments): Renesans\Mailer\Message`
- `public function withBcc(array $bcc): Renesans\Mailer\Message`
- `public function withCc(array $cc): Renesans\Mailer\Message`
- `public function withDate(?DateTimeImmutable $date): Renesans\Mailer\Message`
- `public function withFrom(Renesans\Mailer\Address $from): Renesans\Mailer\Message`
- `public function withHeader(string $name, string $value): Renesans\Mailer\Message`
- `public function withHeaders(array $headers): Renesans\Mailer\Message`
- `public function withHtml(?string $htmlBody): Renesans\Mailer\Message`
- `public function withMessageId(?string $messageId): Renesans\Mailer\Message`
- `public function withReplyTo(array $replyTo): Renesans\Mailer\Message`
- `public function withSender(?Renesans\Mailer\Address $sender): Renesans\Mailer\Message`
- `public function withSubject(string $subject): Renesans\Mailer\Message`
- `public function withText(?string $textBody): Renesans\Mailer\Message`
- `public function withTo(array $to): Renesans\Mailer\Message`

## `Renesans\Mailer\MessageBuilder`

**final class** · namespace `Renesans\Mailer`

**Methods**

- `public function __construct(?Renesans\Mailer\Address $defaultFrom = null, ?Renesans\Mailer\Mailer $mailer = null)`
- `public function attach(Renesans\Mailer\Attachment $attachment): Renesans\Mailer\MessageBuilder`
- `public function attachData(string $data, string $filename, ?string $contentType = null, string $disposition = 'attachment', ?string $contentId = null): Renesans\Mailer\MessageBuilder`
- `public function attachFile(string $path, ?string $filename = null, ?string $contentType = null, string $disposition = 'attachment', ?string $contentId = null): Renesans\Mailer\MessageBuilder`
- `public function bcc(Renesans\Mailer\Address|string $address, ?string $name = null): Renesans\Mailer\MessageBuilder`
- `public function build(?Renesans\Mailer\Address $defaultFrom = null): Renesans\Mailer\Message`
- `public function cc(Renesans\Mailer\Address|string $address, ?string $name = null): Renesans\Mailer\MessageBuilder`
- `public function date(?DateTimeImmutable $date): Renesans\Mailer\MessageBuilder`
- `public function from(Renesans\Mailer\Address|string $address, ?string $name = null): Renesans\Mailer\MessageBuilder`
- `public function header(string $name, string $value): Renesans\Mailer\MessageBuilder`
- `public function html(string $html): Renesans\Mailer\MessageBuilder`
- `public function messageId(?string $messageId): Renesans\Mailer\MessageBuilder`
- `public function replyTo(Renesans\Mailer\Address|string $address, ?string $name = null): Renesans\Mailer\MessageBuilder`
- `public function send(?Renesans\Mailer\Mailer $mailer = null): void`
- `public function sender(Renesans\Mailer\Address|string $address, ?string $name = null): Renesans\Mailer\MessageBuilder`
- `public function subject(string $subject): Renesans\Mailer\MessageBuilder`
- `public function text(string $text): Renesans\Mailer\MessageBuilder`
- `public function to(Renesans\Mailer\Address|string $address, ?string $name = null): Renesans\Mailer\MessageBuilder`
- `public function withMailer(Renesans\Mailer\Mailer $mailer): Renesans\Mailer\MessageBuilder`

## `Renesans\Mailer\MessageRenderer`

**class** · namespace `Renesans\Mailer`

**Methods**

- `public function render(Renesans\Mailer\Message $message): string`

## `Renesans\Mailer\Notification\AnonymousNotifiable`

**final class** · namespace `Renesans\Mailer\Notification`

Ad-hoc notifiable with explicit routes, useful for one-off notifications: $manager-&gt;send((new AnonymousNotifiable())-&gt;route('mail', 'user@example.com'), $notification);

- Реализует: `Renesans\Mailer\Notification\NotifiableInterface`

**Methods**

- `public function route(string $channel, mixed $route): Renesans\Mailer\Notification\AnonymousNotifiable`
- `public function routeNotificationFor(string $channel, ?Renesans\Mailer\Notification\NotificationInterface $notification = null): mixed`
- `public function routeNotificationForMail(?Renesans\Mailer\Notification\NotificationInterface $notification = null): array|string|null`

## `Renesans\Mailer\Notification\CallbackNotificationQueue`

**final class** · namespace `Renesans\Mailer\Notification`

Queue adapter backed by a callable: \`function (object $notifiable, NotificationInterface $notification, ?int $delay, int $maxAttempts): void\`.

- Реализует: `Renesans\Mailer\Notification\NotificationQueueInterface`

**Methods**

- `public function __construct(callable $callback)`
- `public function enqueue(object $notifiable, Renesans\Mailer\Notification\NotificationInterface $notification, ?int $delay = null, int $maxAttempts = 3): void`

## `Renesans\Mailer\Notification\ChannelInterface`

**interface** · namespace `Renesans\Mailer\Notification`

**Methods**

- `public function send(object $notifiable, Renesans\Mailer\Notification\NotificationInterface $notification): void`

## `Renesans\Mailer\Notification\Channel\ArrayChannel`

**final class** · namespace `Renesans\Mailer\Notification\Channel`

Alias of MemoryChannel for configurations that refer to the \`array\` channel.

- Наследует: `Renesans\Mailer\Notification\Channel\MemoryChannel`
- Реализует: `Renesans\Mailer\Notification\ChannelInterface`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Mailer\Notification\Channel\DatabaseChannel`

**final class** · namespace `Renesans\Mailer\Notification\Channel`

Stores notification payloads through a NotificationStoreInterface or a callable sink \`(object $notifiable, NotificationInterface $notification, array $data): void\`.

- Реализует: `Renesans\Mailer\Notification\ChannelInterface`

**Methods**

- `public function __construct(Renesans\Mailer\Notification\NotificationStoreInterface|callable $store)`
- `public function send(object $notifiable, Renesans\Mailer\Notification\NotificationInterface $notification): void`

## `Renesans\Mailer\Notification\Channel\MailChannel`

**final class** · namespace `Renesans\Mailer\Notification\Channel`

- Реализует: `Renesans\Mailer\Notification\ChannelInterface`

**Methods**

- `public function __construct(Renesans\Mailer\Mailer $mailer)`
- `public function send(object $notifiable, Renesans\Mailer\Notification\NotificationInterface $notification): void`

## `Renesans\Mailer\Notification\Channel\MemoryChannel`

**class** · namespace `Renesans\Mailer\Notification\Channel`

In-memory channel for tests and local inspection. Stores the notifiable, the notification and its \`toArray()\` snapshot.

- Реализует: `Renesans\Mailer\Notification\ChannelInterface`

**Methods**

- `public function clear(): void`
- `public function count(): int`
- `public function last(): ?array`
- `public function notifications(): array`
- `public function records(): array`
- `public function send(object $notifiable, Renesans\Mailer\Notification\NotificationInterface $notification): void`

## `Renesans\Mailer\Notification\Notifiable`

**trait** · namespace `Renesans\Mailer\Notification`

Minimal routing helper. Use it in a class implementing NotifiableInterface and override \`routeNotificationForMail()\` or \`notificationRoute()\`.

**Methods**

- `public function routeNotificationFor(string $channel, ?Renesans\Mailer\Notification\NotificationInterface $notification = null): mixed`
- `public function routeNotificationForMail(?Renesans\Mailer\Notification\NotificationInterface $notification = null): array|string|null`

## `Renesans\Mailer\Notification\NotifiableInterface`

**interface** · namespace `Renesans\Mailer\Notification`

**Methods**

- `public function routeNotificationFor(string $channel, ?Renesans\Mailer\Notification\NotificationInterface $notification = null): mixed` — Resolve routing information for a channel (e.g. email address for \`mail\`).

## `Renesans\Mailer\Notification\Notification`

**abstract class** · namespace `Renesans\Mailer\Notification`

Base notification implementation. Defaults to the \`mail\` channel and 3 attempts when queued. Override \`toMail()\`, \`toArray()\` and (optionally) \`via()\` and \`maxAttempts()\`.

- Реализует: `Renesans\Mailer\Notification\NotificationInterface`

**Methods**

- `public function maxAttempts(): int` — Maximum delivery attempts passed to the queue adapter.
- `public function toArray(object $notifiable): array`
- `public function toMail(object $notifiable): Renesans\Mailer\MailMessage`
- `public function via(object $notifiable): array`

## `Renesans\Mailer\Notification\NotificationInterface`

**interface** · namespace `Renesans\Mailer\Notification`

**Methods**

- `public function toArray(object $notifiable): array` — Array representation used by database/log channels.
- `public function toMail(object $notifiable): Renesans\Mailer\MailMessage` — Build the mail representation of the notification.
- `public function via(object $notifiable): array` — Channels that should deliver this notification (e.g. \`mail\`, \`memory\`, \`database\`).

## `Renesans\Mailer\Notification\NotificationManager`

**final class** · namespace `Renesans\Mailer\Notification`

Dispatches notifications through registered channels. Error contract: all channels returned by \`via()\` are attempted independently. A failing (or unknown) channel is logged and collected; after all channels have been processed a single NotificationException is thrown with all failures available through \`failures()\`. Queue adapter errors are propagated as-is.

**Methods**

- `public function __construct(array $channels = [], ?Renesans\Mailer\Notification\NotificationQueueInterface $queueAdapter = null, ?Psr\Log\LoggerInterface $logger = null)`
- `public function channel(string $name): Renesans\Mailer\Notification\ChannelInterface`
- `public function channels(): array`
- `public function hasChannel(string $name): bool`
- `public function queue(object $notifiable, Renesans\Mailer\Notification\NotificationInterface $notification, ?int $delay = null, ?int $maxAttempts = null): void`
- `public function queueAdapter(): ?Renesans\Mailer\Notification\NotificationQueueInterface`
- `public function registerChannel(string $name, Renesans\Mailer\Notification\ChannelInterface $channel): void`
- `public function send(object $notifiable, Renesans\Mailer\Notification\NotificationInterface $notification, bool $queue = false): void` — Send the notification now, or enqueue it when ShouldQueue marker is used or \`$queue\` is true.
- `public function sendLater(object $notifiable, Renesans\Mailer\Notification\NotificationInterface $notification, ?int $delay = null, ?int $maxAttempts = null): void` — Enqueue delivery through the configured NotificationQueueInterface adapter. Retries are handled by the queue worker using \`$maxAttempts\`.
- `public function sendNow(object $notifiable, Renesans\Mailer\Notification\NotificationInterface $notification): void` — Deliver the notification synchronously regardless of ShouldQueue marker.
- `public static function shouldQueue(Renesans\Mailer\Notification\NotificationInterface $notification): bool`

## `Renesans\Mailer\Notification\NotificationQueueInterface`

**interface** · namespace `Renesans\Mailer\Notification`

Optional adapter used to defer notification delivery to a queue. Integrate with \`renesans/queue\` by pushing a job that calls \`NotificationManager::sendNow($notifiable, $notification)\` in its handler, passing \`$maxAttempts\` to \`Queue::push(..., maxAttempts: $maxAttempts)\` and \`$delay\` as \`delaySeconds\`.

**Methods**

- `public function enqueue(object $notifiable, Renesans\Mailer\Notification\NotificationInterface $notification, ?int $delay = null, int $maxAttempts = 3): void`

## `Renesans\Mailer\Notification\NotificationStoreInterface`

**interface** · namespace `Renesans\Mailer\Notification`

Persistence sink for DatabaseChannel. Implement it with a database or any other storage without coupling the mailer package to a database driver.

**Methods**

- `public function store(object $notifiable, Renesans\Mailer\Notification\NotificationInterface $notification, array $data): void`

## `Renesans\Mailer\Notification\ShouldQueue`

**interface** · namespace `Renesans\Mailer\Notification`

Marker for notifications that must be queued via NotificationManager::send() instead of being delivered synchronously. Notifications implementing \`Renesans\\Queue\\ShouldQueue\` (any interface named \`ShouldQueue\`) are detected as well without requiring the queue package.

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Mailer\Template\PhpFileTemplateRenderer`

**final class** · namespace `Renesans\Mailer\Template`

Renders PHP template files located under a fixed base directory. Templates are executed in an isolated scope with \`$data\` (array), extracted data keys, \`$esc\` (HTML escaping helper) and, when a layout is configured, the rendered child template available as \`$content\` inside the layout. Path traversal, absolute paths, null bytes and symlink escapes are rejected. Values that do not look like file paths (no slash/backslash, not starting with a dot and not ending with \`.php\`) are treated as inline string templates, so inline subjects work with file-based bodies. Inline templates are delegated to StringTemplateRenderer and do not receive a layout.

- Реализует: `Renesans\Mailer\Template\TemplateRendererInterface`

**Methods**

- `public function __construct(string $baseDirectory, ?string $layout = null)`
- `public function render(string $template, array $data = [], bool $escape = true): string`

## `Renesans\Mailer\Template\StringTemplateRenderer`

**final class** · namespace `Renesans\Mailer\Template`

Inline string templates with \`{{ path.to.value }}\` placeholders. Interpolated values are HTML-escaped by default. Use \`{{ value \| raw }}\` for unescaped output, \`{{ value \| e }}\` (or \`escape\`) to force escaping, or pass \`$escape = false\` to render() to disable escaping globally.

- Реализует: `Renesans\Mailer\Template\TemplateRendererInterface`

**Methods**

- `public function render(string $template, array $data = [], bool $escape = true): string`

## `Renesans\Mailer\Template\TemplateRendererInterface`

**interface** · namespace `Renesans\Mailer\Template`

**Methods**

- `public function render(string $template, array $data = [], bool $escape = true): string` — Render a template with the given data. For inline string templates \`$template\` is the template source; for file templates it is a path relative to the configured base directory. \`$escape\` controls HTML escaping of interpolated values where the renderer supports it (enabled by default).

## `Renesans\Mailer\Transport\LogTransport`

**final class** · namespace `Renesans\Mailer\Transport`

- Реализует: `Renesans\Mailer\Transport\TransportInterface`

**Methods**

- `public function __construct(Psr\Log\LoggerInterface $logger, ?Renesans\Mailer\MessageRenderer $renderer = null, ?callable $context = null, string $level = Psr\Log\LogLevel::INFO, ?int $maxBodyBytes = null, bool $includeBody = false)`
- `public function send(Renesans\Mailer\Message $message, ?string $mime = null): void`

## `Renesans\Mailer\Transport\MemoryTransport`

**final class** · namespace `Renesans\Mailer\Transport`

- Реализует: `Renesans\Mailer\Transport\TransportInterface`

**Methods**

- `public function __construct(?Renesans\Mailer\MessageRenderer $renderer = null)`
- `public function clear(): void`
- `public function count(): int`
- `public function last(): ?Renesans\Mailer\Message`
- `public function lastRendered(): ?string`
- `public function messages(): array`
- `public function rendered(): array`
- `public function send(Renesans\Mailer\Message $message, ?string $mime = null): void`

## `Renesans\Mailer\Transport\NullTransport`

**final class** · namespace `Renesans\Mailer\Transport`

- Реализует: `Renesans\Mailer\Transport\TransportInterface`

**Methods**

- `public function send(Renesans\Mailer\Message $message, ?string $mime = null): void`

## `Renesans\Mailer\Transport\SmtpAuthMethod`

**final enum** · namespace `Renesans\Mailer\Transport`

- Реализует: `BackedEnum`, `UnitEnum`

**Properties**

- `public readonly string $name`
- `public readonly string $value`

**Methods**

- `public static function cases(): array`
- `public static function from(string|int $value): static`
- `public static function tryFrom(string|int $value): ?static`

## `Renesans\Mailer\Transport\SmtpEncryption`

**final enum** · namespace `Renesans\Mailer\Transport`

- Реализует: `BackedEnum`, `UnitEnum`

**Properties**

- `public readonly string $name`
- `public readonly string $value`

**Methods**

- `public static function cases(): array`
- `public static function from(string|int $value): static`
- `public static function tryFrom(string|int $value): ?static`

## `Renesans\Mailer\Transport\SmtpOptions`

**final readonly class** · namespace `Renesans\Mailer\Transport`

**Properties**

- `public readonly ?int $maxMessageBytes`
- `public readonly ?string $caFile`
- `public readonly ?string $heloDomain`
- `public readonly ?string $password`
- `public readonly ?string $peerName`
- `public readonly ?string $username`
- `public readonly Renesans\Mailer\Transport\SmtpAuthMethod $authMethod`
- `public readonly Renesans\Mailer\Transport\SmtpEncryption $encryption`
- `public readonly bool $allowSelfSigned`
- `public readonly bool $verifyPeer`
- `public readonly bool $verifyPeerName`
- `public readonly float $timeout`
- `public readonly int $maxResponseLineBytes`
- `public readonly int $port`
- `public readonly string $host`

**Methods**

- `public function __construct(string $host, int $port = 25, Renesans\Mailer\Transport\SmtpEncryption $encryption = Renesans\Mailer\Transport\SmtpEncryption::None, ?string $username = null, ?string $password = null, Renesans\Mailer\Transport\SmtpAuthMethod $authMethod = Renesans\Mailer\Transport\SmtpAuthMethod::Auto, float $timeout = 10.0, ?string $heloDomain = null, bool $verifyPeer = true, bool $verifyPeerName = true, ?string $caFile = null, ?string $peerName = null, bool $allowSelfSigned = false, int $maxResponseLineBytes = 4096, ?int $maxMessageBytes = null)`

## `Renesans\Mailer\Transport\SmtpTransport`

**final class** · namespace `Renesans\Mailer\Transport`

- Реализует: `Renesans\Mailer\Transport\TransportInterface`

**Methods**

- `public function __construct(Renesans\Mailer\Transport\SmtpOptions $options, ?Renesans\Mailer\MessageRenderer $renderer = null, ?Renesans\EventLoop\EventLoop $loop = null)`
- `public function getOptions(): Renesans\Mailer\Transport\SmtpOptions`
- `public function send(Renesans\Mailer\Message $message, ?string $mime = null): void`

## `Renesans\Mailer\Transport\TransportInterface`

**interface** · namespace `Renesans\Mailer\Transport`

**Methods**

- `public function send(Renesans\Mailer\Message $message, ?string $mime = null): void`

