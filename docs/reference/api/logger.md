# Пакет `renesans/logger`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\Logger`, `Renesans\Logger\Exception`. Публичных типов: 8.

## `Renesans\Logger\Exception\LoggerException`

**final class** · namespace `Renesans\Logger\Exception`

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Logger\FormatterInterface`

**interface** · namespace `Renesans\Logger`

**Methods**

- `public function format(Renesans\Logger\LogRecord $record): string`

## `Renesans\Logger\HandlerInterface`

**interface** · namespace `Renesans\Logger`

**Methods**

- `public function close(): void`
- `public function handle(Renesans\Logger\LogRecord $record): void`

## `Renesans\Logger\LineFormatter`

**final class** · namespace `Renesans\Logger`

- Реализует: `Renesans\Logger\FormatterInterface`

**Cases / Constants**

- `public const DEFAULT_FORMAT = '[{timestamp}] {channel}.{level}: {message}'`

**Methods**

- `public function __construct(string $format = self::DEFAULT_FORMAT)`
- `public function format(Renesans\Logger\LogRecord $record): string`
- `public function getFormat(): string`

## `Renesans\Logger\LogRecord`

**final class** · namespace `Renesans\Logger`

**Properties**

- `public readonly DateTimeImmutable $timestamp`
- `public readonly array $context`
- `public readonly string $channel`
- `public readonly string $level`
- `public readonly string $message`

**Methods**

- `public function __construct(string $channel, string $level, string $message, array $context = [], ?DateTimeImmutable $timestamp = null)`

## `Renesans\Logger\Logger`

**final class** · namespace `Renesans\Logger`

- Реализует: `Psr\Log\LoggerInterface`

**Methods**

- `public function __construct(string $channel = 'app', array $handlers = [])`
- `public function alert(Stringable|string $message, array $context = []): void`
- `public function critical(Stringable|string $message, array $context = []): void`
- `public function debug(Stringable|string $message, array $context = []): void`
- `public function emergency(Stringable|string $message, array $context = []): void`
- `public function error(Stringable|string $message, array $context = []): void`
- `public function getChannel(): string`
- `public function getHandlers(): array`
- `public function info(Stringable|string $message, array $context = []): void`
- `public function log(mixed $level, Stringable|string $message, array $context = []): void`
- `public function notice(Stringable|string $message, array $context = []): void`
- `public function warning(Stringable|string $message, array $context = []): void`
- `public function withChannel(string $channel): Renesans\Logger\Logger`

## `Renesans\Logger\LoggerServiceProvider`

**final class** · namespace `Renesans\Logger`

- Реализует: `Renesans\Application\ServiceProviderInterface`

**Methods**

- `public function boot(Renesans\Application\Application $app): void`
- `public function register(Renesans\Application\Application $app): void`

## `Renesans\Logger\StreamHandler`

**final class** · namespace `Renesans\Logger`

- Реализует: `Renesans\Logger\HandlerInterface`

**Methods**

- `public function __construct(mixed $stream, ?Renesans\Logger\FormatterInterface $formatter = null, string $minLevel = Psr\Log\LogLevel::DEBUG)`
- `public function close(): void`
- `public function getFormatter(): Renesans\Logger\FormatterInterface`
- `public function getMinLevel(): string`
- `public function handle(Renesans\Logger\LogRecord $record): void`

