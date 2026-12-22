# Пакет `renesans/testing`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\Testing`, `Renesans\Testing\Factory`. Публичных типов: 20.

## `Renesans\Testing\AuthTestKit`

**final class** · namespace `Renesans\Testing`

**Methods**

- `public function __construct(?Renesans\Testing\TestClock $clock = null, ?Renesans\Testing\SessionTestHelper $sessions = null, ?Renesans\Testing\UserFactory $users = null, ?Renesans\Auth\Gate $gate = null, ?Renesans\Auth\InMemoryUserProvider $provider = null, ?Renesans\Auth\InMemoryRememberTokenStore $rememberStore = null, ?Renesans\Auth\RememberMeOptions $rememberOptions = null)`
- `public function addUser(Renesans\Auth\GenericUser $user, array $credentials = []): Renesans\Auth\GenericUser`
- `public function authenticator(): Renesans\Auth\PasswordAuthenticator`
- `public function clock(): Renesans\Testing\TestClock`
- `public function createUser(string $id = 'user-1', ?string $password = 'password', array $roles = [0 => 'user'], array $permissions = [], array $attributes = []): Renesans\Auth\GenericUser`
- `public function createUserForEmail(string $email, ?string $id = null, ?string $password = 'password', array $roles = [0 => 'user'], array $permissions = [], array $attributes = []): Renesans\Auth\GenericUser`
- `public function gate(): Renesans\Auth\Gate`
- `public function login(Renesans\Testing\TestClient $client, Renesans\Auth\UserInterface $user, bool $remember = false): Renesans\Testing\TestClient`
- `public function loginSession(Renesans\Session\Session $session, Renesans\Auth\UserInterface $user): Renesans\Session\Session`
- `public function manager(): Renesans\Auth\AuthManager`
- `public function provider(): Renesans\Auth\InMemoryUserProvider`
- `public function remember(Renesans\Testing\TestClient $client, Renesans\Auth\UserInterface $user): Renesans\Testing\TestClient`
- `public function rememberMe(): Renesans\Auth\RememberMeManager`
- `public function rememberStore(): Renesans\Auth\InMemoryRememberTokenStore`
- `public function sessionGuard(): Renesans\Auth\SessionGuard`
- `public function sessions(): Renesans\Testing\SessionTestHelper`
- `public function users(): Renesans\Testing\UserFactory`

## `Renesans\Testing\Factory\Factory`

**abstract class** · namespace `Renesans\Testing\Factory`

Base factory for ORM entities with fake attributes, states, sequences and optional automatic persistence through EntityManager.

**Methods**

- `public function __construct(?Renesans\Orm\EntityManager $entityManager = null, ?Renesans\Testing\Factory\Fake $fake = null)`
- `public function count(int $count): static`
- `public function create(array $attributes = []): object|array` — Generates and persists one entity, or a list when count()/times() is configured.
- `public function createMany(int $count, array $attributes = []): array`
- `public function make(array $attributes = []): object|array` — Generates one entity, or a list when count()/times() is configured.
- `public function makeMany(int $count, array $attributes = []): array`
- `public function sequence(array $sequence): static` — Cycles through the given attribute sets/transformations for generated entities.
- `public function state(callable|array $state): static`
- `public function times(int $times): static`

## `Renesans\Testing\Factory\FactoryException`

**final class** · namespace `Renesans\Testing\Factory`

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Testing\Factory\FactoryRegistry`

**final class** · namespace `Renesans\Testing\Factory`

Registry mapping entity classes to their factories.

**Methods**

- `public function __construct(?Renesans\Orm\EntityManager $entityManager = null, ?Renesans\Testing\Factory\Fake $fake = null)`
- `public function create(string $entityClass, array $attributes = []): object|array`
- `public function entityClasses(): array`
- `public function for(string $entityClass): Renesans\Testing\Factory\Factory`
- `public function forget(string $entityClass): void`
- `public function has(string $entityClass): bool`
- `public function make(string $entityClass, array $attributes = []): object|array`
- `public function register(string $entityClass, Renesans\Testing\Factory\Factory|Closure|string $factory): Renesans\Testing\Factory\FactoryRegistry`

## `Renesans\Testing\Factory\Fake`

**final class** · namespace `Renesans\Testing\Factory`

Deterministic, seedable fake data generator without external dependencies.

**Methods**

- `public function __construct(?int $seed = null)`
- `public function bool(int $chance = 50): bool`
- `public function boolean(int $chance = 50): bool`
- `public function choice(array $elements): mixed`
- `public function date(?int $minTimestamp = null, ?int $maxTimestamp = null): string`
- `public function dateTime(?int $minTimestamp = null, ?int $maxTimestamp = null): DateTimeImmutable`
- `public function email(): string`
- `public function firstName(): string`
- `public function float(float $min = 0.0, float $max = 100.0): float`
- `public function int(int $min = 0, int $max = 1000): int`
- `public function intBetween(int $min, int $max): int`
- `public function lastName(): string`
- `public function name(): string`
- `public function number(int $min = 0, int $max = 1000): int`
- `public function pick(array $elements): mixed`
- `public function randomElement(array $elements): mixed`
- `public function safeEmail(): string`
- `public function seed(int $seed): Renesans\Testing\Factory\Fake`
- `public static function seeded(?int $seed = null): Renesans\Testing\Factory\Fake`
- `public function sentence(int $words = 5): string`
- `public function string(int $length = 12): string`
- `public function text(int $length = 100): string`
- `public function uuid(): string`
- `public function word(): string`
- `public function words(int $count = 3): string`

## `Renesans\Testing\FakeHttpClient`

**final class** · namespace `Renesans\Testing`

- Реализует: `Psr\Http\Client\ClientInterface`

**Methods**

- `public function __construct()`
- `public function assertNotSent(string $method, callable|string $url): void`
- `public function assertNothingSent(): void`
- `public function assertRequest(string $method, callable|string $url): void`
- `public function assertSent(callable $callback): void`
- `public function assertSentCount(int $expected): void`
- `public function clear(): Renesans\Testing\FakeHttpClient`
- `public function clearQueue(): Renesans\Testing\FakeHttpClient`
- `public function clearRequests(): Renesans\Testing\FakeHttpClient`
- `public function lastRequest(): ?Psr\Http\Message\RequestInterface`
- `public function on(string $method, callable|string $url, Psr\Http\Message\ResponseInterface|callable|string $response): Renesans\Testing\FakeHttpClient`
- `public function queue(Psr\Http\Message\ResponseInterface|callable|string $response): Renesans\Testing\FakeHttpClient`
- `public function requestCount(): int`
- `public function requests(): array`
- `public function reset(): Renesans\Testing\FakeHttpClient`
- `public function sendRequest(Psr\Http\Message\RequestInterface $request): Psr\Http\Message\ResponseInterface`

## `Renesans\Testing\FakeHttpClientException`

**final class** · namespace `Renesans\Testing`

- Наследует: `RuntimeException`
- Реализует: `Psr\Http\Client\ClientExceptionInterface`, `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Testing\FakeMailer`

**final class** · namespace `Renesans\Testing`

- Наследует: `Renesans\Testing\MailerTester`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Testing\HttpTestClient`

**final class** · namespace `Renesans\Testing`

- Наследует: `Renesans\Testing\TestClient`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Testing\JwtTestHelper`

**final class** · namespace `Renesans\Testing`

**Methods**

- `public function __construct(?Renesans\Testing\TestClock $clock = null, string $secret = 'renesans-test-jwt-secret-0123456789abcdef0123456789abcdef0123456789abcdef')`
- `public function clock(): Renesans\Testing\TestClock`
- `public function decode(string $token, ?Renesans\Jwt\JwtValidationOptions $options = null): Renesans\Jwt\Jwt`
- `public function expiredToken(string $subject, array $claims = [], int $expiredSecondsAgo = 60): string`
- `public function issue(array $claims = [], ?string $subject = null, ?int $expiresIn = null): string`
- `public function key(?string $secret = null): Renesans\Jwt\Key\HmacKey`
- `public function manager(?Renesans\Jwt\JwtOptions $options = null, ?string $secret = null): Renesans\Jwt\JwtManager`
- `public function options(): Renesans\Jwt\JwtOptions`
- `public function secret(): string`
- `public function token(string $subject, array $claims = [], int $expiresIn = 3600): string`

## `Renesans\Testing\MailerTester`

**class** · namespace `Renesans\Testing`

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

## `Renesans\Testing\RequestBuilder`

**final class** · namespace `Renesans\Testing`

**Methods**

- `public function __construct(string $method, string $uri, string $baseUri = 'http://localhost')`
- `public function build(): Renesans\Http\Message\ServerRequest`
- `public static function create(string $method, string $uri, string $baseUri = 'http://localhost'): Renesans\Testing\RequestBuilder`
- `public function toTestRequest(): Renesans\Testing\TestRequest`
- `public function withAddedHeader(string $name, string $value): Renesans\Testing\RequestBuilder`
- `public function withAttribute(string $name, mixed $value): Renesans\Testing\RequestBuilder`
- `public function withCookie(string $name, string $value): Renesans\Testing\RequestBuilder`
- `public function withCookies(array $cookies): Renesans\Testing\RequestBuilder`
- `public function withFile(string $field, string $content, string $filename, ?string $contentType = null): Renesans\Testing\RequestBuilder`
- `public function withForm(array $fields): Renesans\Testing\RequestBuilder`
- `public function withHeader(string $name, string $value): Renesans\Testing\RequestBuilder`
- `public function withHeaders(array $headers): Renesans\Testing\RequestBuilder`
- `public function withJson(array $data): Renesans\Testing\RequestBuilder`
- `public function withMultipart(array $fields = [], array $files = []): Renesans\Testing\RequestBuilder`
- `public function withQuery(array $query): Renesans\Testing\RequestBuilder`
- `public function withQueryParam(string $name, mixed $value): Renesans\Testing\RequestBuilder`
- `public function withRaw(string $body, ?string $contentType = null): Renesans\Testing\RequestBuilder`
- `public function withRemoteAddr(string $address): Renesans\Testing\RequestBuilder`
- `public function withServerParam(string $name, mixed $value): Renesans\Testing\RequestBuilder`
- `public function withServerParams(array $serverParams): Renesans\Testing\RequestBuilder`
- `public function withSession(Renesans\Session\Session $session): Renesans\Testing\RequestBuilder`
- `public function withUploadedFile(string $field, Psr\Http\Message\UploadedFileInterface $file): Renesans\Testing\RequestBuilder`

## `Renesans\Testing\ResponseAssertions`

**final class** · namespace `Renesans\Testing`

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

## `Renesans\Testing\SessionTestHelper`

**final class** · namespace `Renesans\Testing`

**Methods**

- `public function __construct(?Renesans\Testing\TestClock $clock = null, ?Renesans\Session\SessionOptions $options = null, ?Renesans\Session\SessionStoreInterface $store = null)`
- `public function clock(): Renesans\Testing\TestClock`
- `public function cookieFor(Renesans\Session\Session $session): Renesans\Cookie\Cookie`
- `public function createSession(array $data = [], bool $withCsrf = false, ?string $id = null): Renesans\Session\Session`
- `public function createSessionWithCookie(array $data = [], bool $withCsrf = false, ?string $id = null): array`
- `public function createSessionWithCsrf(array $data = []): Renesans\Session\Session`
- `public function csrfToken(Renesans\Session\Session $session): string`
- `public function destroy(Renesans\Session\Session $session): ?Renesans\Cookie\Cookie`
- `public function manager(): Renesans\Session\SessionManager`
- `public function middleware(): Renesans\Session\SessionMiddleware`
- `public function options(): Renesans\Session\SessionOptions`
- `public function save(Renesans\Session\Session $session): ?Renesans\Cookie\Cookie`
- `public function store(): Renesans\Session\SessionStoreInterface`
- `public static function withFileStore(string $directory, ?Renesans\Testing\TestClock $clock = null, ?Renesans\Session\SessionOptions $options = null): Renesans\Testing\SessionTestHelper`

## `Renesans\Testing\TestClient`

**class** · namespace `Renesans\Testing`

**Methods**

- `public function __construct(Psr\Http\Server\RequestHandlerInterface|callable $handler, array $middleware = [], string $baseUri = 'http://localhost', ?Renesans\Testing\TestClock $clock = null, ?string $csrfEndpoint = null, string $csrfHeader = 'X-CSRF-Token', bool $autoCsrf = false)`
- `public function asUser(Renesans\Auth\UserInterface $user, bool $remember = false): static`
- `public function builder(string $method, string $uri): Renesans\Testing\RequestBuilder`
- `public function clearCookies(): static`
- `public function cookie(string $name): ?Renesans\Cookie\Cookie`
- `public function cookies(): array`
- `public function csrfHeader(): string`
- `public function csrfToken(): ?string`
- `public function delete(string $uri, array|string $data = [], array $headers = []): Renesans\Testing\TestResponse`
- `public static function fromApplication(Renesans\Application\Application $app, array $middleware = [], string $baseUri = 'http://localhost', ?Renesans\Testing\TestClock $clock = null, ?string $csrfEndpoint = null, string $csrfHeader = 'X-CSRF-Token', bool $autoCsrf = false): Renesans\Testing\TestClient`
- `public static function fromHandler(Psr\Http\Server\RequestHandlerInterface|callable $handler, array $middleware = [], string $baseUri = 'http://localhost', ?Renesans\Testing\TestClock $clock = null, ?string $csrfEndpoint = null, string $csrfHeader = 'X-CSRF-Token', bool $autoCsrf = false): Renesans\Testing\TestClient`
- `public static function fromRouter(Renesans\Http\Router $router, array $middleware = [], string $baseUri = 'http://localhost', ?Renesans\Testing\TestClock $clock = null, ?string $csrfEndpoint = null, string $csrfHeader = 'X-CSRF-Token', bool $autoCsrf = false): Renesans\Testing\TestClient`
- `public function get(string $uri, array $headers = []): Renesans\Testing\TestResponse`
- `public function head(string $uri, array $headers = []): Renesans\Testing\TestResponse`
- `public function json(string $method, string $uri, array $data = [], array $headers = []): Renesans\Testing\TestResponse`
- `public function lastRequest(): ?Psr\Http\Message\ServerRequestInterface`
- `public function lastResponse(): ?Renesans\Testing\TestResponse`
- `public function loginAs(Renesans\Auth\UserInterface $user, bool $remember = false): static`
- `public function patch(string $uri, array|string $data = [], array $headers = []): Renesans\Testing\TestResponse`
- `public function post(string $uri, array|string $data = [], array $headers = []): Renesans\Testing\TestResponse`
- `public function postJson(string $uri, array $data = [], array $headers = []): Renesans\Testing\TestResponse`
- `public function put(string $uri, array|string $data = [], array $headers = []): Renesans\Testing\TestResponse`
- `public function request(string $method, string $uri, array|string $data = [], array $headers = [], array $cookies = [], array $serverParams = []): Renesans\Testing\TestResponse`
- `public function send(Renesans\Testing\RequestBuilder|Psr\Http\Message\ServerRequestInterface $request): Renesans\Testing\TestResponse`
- `public function sendRequest(Psr\Http\Message\ServerRequestInterface $request): Renesans\Testing\TestResponse`
- `public function withAuth(Renesans\Testing\AuthTestKit $auth): static`
- `public function withCookie(Renesans\Cookie\Cookie|string $name, ?string $value = null): static`
- `public function withCookies(array $cookies): static`
- `public function withCsrf(?string $endpoint = '/auth/csrf', ?string $header = null, bool $auto = true): static`
- `public function withCsrfToken(?string $token): static`
- `public function withHeader(string $name, string $value): static`
- `public function withHeaders(array $headers): static`
- `public function withRememberCookie(Renesans\Auth\UserInterface $user): static`
- `public function withServerParam(string $name, mixed $value): static`
- `public function withServerParams(array $serverParams): static`
- `public function withSession(?Renesans\Session\Session $session): static`
- `public function withoutHeader(string $name): static`

## `Renesans\Testing\TestClock`

**final class** · namespace `Renesans\Testing`

**Methods**

- `public function __construct(?int $timestamp = null)`
- `public function __invoke(): int`
- `public function advance(int $seconds): Renesans\Testing\TestClock`
- `public function now(): int`
- `public function rewind(int $seconds): Renesans\Testing\TestClock`
- `public function set(int $timestamp): Renesans\Testing\TestClock`
- `public function toClosure(): Closure`

## `Renesans\Testing\TestRequest`

**final readonly class** · namespace `Renesans\Testing`

**Methods**

- `public function __construct(Psr\Http\Message\ServerRequestInterface $request)`
- `public function attribute(string $name, mixed $default = null): mixed`
- `public function body(): string`
- `public function cookies(): array`
- `public function file(string $field): Psr\Http\Message\UploadedFileInterface|array|null`
- `public function files(): array`
- `public function getRequest(): Psr\Http\Message\ServerRequestInterface`
- `public function header(string $name): ?string`
- `public function headerLine(string $name): string`
- `public function headerValues(string $name): array`
- `public function headers(): array`
- `public function json(?string $key = null, mixed $default = null): mixed`
- `public function method(): string`
- `public function parsedBody(): mixed`
- `public function path(): string`
- `public function query(): array`
- `public function serverParam(string $name, mixed $default = null): mixed`
- `public function serverParams(): array`
- `public function toPsr7(): Psr\Http\Message\ServerRequestInterface`
- `public function uri(): Psr\Http\Message\UriInterface`

## `Renesans\Testing\TestResponse`

**final class** · namespace `Renesans\Testing`

**Methods**

- `public function __construct(Psr\Http\Message\ResponseInterface $response)`
- `public function body(): string`
- `public function cookie(string $name): ?Renesans\Cookie\Cookie`
- `public function cookies(): array`
- `public function getBody(): string`
- `public function getResponse(): Psr\Http\Message\ResponseInterface`
- `public function getStatusCode(): int`
- `public function hasHeader(string $name): bool`
- `public function header(string $name): ?string`
- `public function headerLine(string $name): string`
- `public function headerValues(string $name): array`
- `public function headers(): array`
- `public function isClientError(): bool`
- `public function isCreated(): bool`
- `public function isNoContent(): bool`
- `public function isOk(): bool`
- `public function isRedirect(): bool`
- `public function isServerError(): bool`
- `public function isSuccessful(): bool`
- `public function json(?string $key = null, mixed $default = null): mixed`
- `public function setCookieHeaders(): array`
- `public function status(): int`
- `public function statusCode(): int`
- `public function text(): string`

## `Renesans\Testing\TestUser`

**final class** · namespace `Renesans\Testing`

**Methods**

- `public static function create(string $id = 'user-1', ?string $password = 'password', array $roles = [0 => 'user'], array $permissions = [], array $attributes = []): Renesans\Auth\GenericUser`
- `public static function factory(): Renesans\Testing\UserFactory`
- `public static function withHash(string $id, string $passwordHash, array $roles = [0 => 'user'], array $permissions = [], array $attributes = []): Renesans\Auth\GenericUser`
- `public static function withPassword(string $id, string $password, array $roles = [0 => 'user'], array $permissions = [], array $attributes = []): Renesans\Auth\GenericUser`
- `public static function withoutPassword(string $id = 'user-1', array $roles = [0 => 'user'], array $permissions = [], array $attributes = []): Renesans\Auth\GenericUser`

## `Renesans\Testing\UserFactory`

**final class** · namespace `Renesans\Testing`

**Methods**

- `public function __construct(?Renesans\Password\PasswordHasher $hasher = null)`
- `public function create(string $id = 'user-1', ?string $password = 'password', array $roles = [0 => 'user'], array $permissions = [], array $attributes = []): Renesans\Auth\GenericUser`
- `public function createForEmail(string $email, ?string $id = null, ?string $password = 'password', array $roles = [0 => 'user'], array $permissions = [], array $attributes = []): Renesans\Auth\GenericUser`
- `public function hash(string $password): string`
- `public function hasher(): Renesans\Password\PasswordHasher`
- `public function register(Renesans\Auth\InMemoryUserProvider $provider, Renesans\Auth\GenericUser $user, array $credentials = []): Renesans\Auth\GenericUser`

