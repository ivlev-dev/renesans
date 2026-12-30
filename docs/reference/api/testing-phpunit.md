# Пакет `renesans/testing-phpunit`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\Testing\PhpUnit`. Публичных типов: 4.

## `Renesans\Testing\PhpUnit\FakeHttpClient`

**final class** · namespace `Renesans\Testing\PhpUnit`

- Реализует: `Psr\Http\Client\ClientInterface`, `Renesans\Webhooks\SafeWebhookHttpClientInterface`

**Methods**

- `public function __construct()`
- `public function assertNotSent(string $method, callable|string $url): void`
- `public function assertNothingSent(): void`
- `public function assertRequest(string $method, callable|string $url): void`
- `public function assertSent(callable $callback): void`
- `public function assertSentCount(int $expected): void`
- `public function clear(): Renesans\Testing\PhpUnit\FakeHttpClient`
- `public function clearQueue(): Renesans\Testing\PhpUnit\FakeHttpClient`
- `public function clearRequests(): Renesans\Testing\PhpUnit\FakeHttpClient`
- `public function lastRequest(): ?Psr\Http\Message\RequestInterface`
- `public function on(string $method, callable|string $url, Psr\Http\Message\ResponseInterface|callable|string $response): Renesans\Testing\PhpUnit\FakeHttpClient`
- `public function queue(Psr\Http\Message\ResponseInterface|callable|string $response): Renesans\Testing\PhpUnit\FakeHttpClient`
- `public function requestCount(): int`
- `public function requests(): array`
- `public function reset(): Renesans\Testing\PhpUnit\FakeHttpClient`
- `public function sendRequest(Psr\Http\Message\RequestInterface $request): Psr\Http\Message\ResponseInterface`

## `Renesans\Testing\PhpUnit\FakeMailer`

**final class** · namespace `Renesans\Testing\PhpUnit`

- Наследует: `Renesans\Testing\PhpUnit\MailerTester`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Testing\PhpUnit\MailerTester`

**class** · namespace `Renesans\Testing\PhpUnit`

**Methods**

- `public function __construct(?Renesans\Mailer\Address $defaultFrom = null)`
- `public function assertNotSentTo(Renesans\Mailer\Address|string $recipient): void`
- `public function assertNothingSent(): void`
- `public function assertSent(callable $callback): void`
- `public function assertSentCount(int $expected): void`
- `public function assertSentTo(Renesans\Mailer\Address|string $recipient, ?callable $callback = null): void`
- `public function clear(): void`
- `public function count(): int`
- `public function extractLinks(?Renesans\Mailer\Message $message = null): array`
- `public function extractTokens(string $pattern = '/[A-Za-z0-9_\\-]{32,}/', ?Renesans\Mailer\Message $message = null): array`
- `public function last(): ?Renesans\Mailer\Message`
- `public function lastFor(Renesans\Mailer\Address|string $recipient): ?Renesans\Mailer\Message`
- `public function lastRendered(): ?string`
- `public function link(?string $contains = null, ?Renesans\Mailer\Message $message = null): ?string`
- `public function links(?Renesans\Mailer\Message $message = null): array`
- `public function mailer(): Renesans\Mailer\Mailer`
- `public function message(): Renesans\Mailer\MessageBuilder`
- `public function messages(): array`
- `public function messagesFor(Renesans\Mailer\Address|string $recipient): array`
- `public function newMessage(): Renesans\Mailer\MessageBuilder`
- `public function rendered(): array`
- `public function token(string $pattern = '/[A-Za-z0-9_\\-]{32,}/', ?Renesans\Mailer\Message $message = null): ?string`
- `public function transport(): Renesans\Mailer\Transport\MemoryTransport`

## `Renesans\Testing\PhpUnit\ResponseAssertions`

**final class** · namespace `Renesans\Testing\PhpUnit`

**Methods**

- `public static function assertCreated(Renesans\Testing\TestResponse $response, string $message = ''): void`
- `public static function assertDontSee(Renesans\Testing\TestResponse $response, string $needle, string $message = ''): void`
- `public static function assertHeader(Renesans\Testing\TestResponse $response, string $name, ?string $expected = null, string $message = ''): void`
- `public static function assertHeaderMissing(Renesans\Testing\TestResponse $response, string $name, string $message = ''): void`
- `public static function assertJsonPath(Renesans\Testing\TestResponse $response, string $path, mixed $expected, string $message = ''): void`
- `public static function assertNoContent(Renesans\Testing\TestResponse $response, string $message = ''): void`
- `public static function assertOk(Renesans\Testing\TestResponse $response, string $message = ''): void`
- `public static function assertRedirect(Renesans\Testing\TestResponse $response, ?string $location = null, string $message = ''): void`
- `public static function assertSee(Renesans\Testing\TestResponse $response, string $needle, string $message = ''): void`
- `public static function assertStatus(Renesans\Testing\TestResponse $response, int $expected, string $message = ''): void`

