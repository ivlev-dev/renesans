# renesans/testing

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

Тестовые хелперы и фейки для приложений Renesans: in-process HTTP-клиент, работа с PSR-15 middleware, сессиями, CSRF, аутентификацией, почтой, PSR-18 HTTP-клиентом, временем и JWT. Никаких реальных сокетов, серверов и сети.

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/testing":"0.1.0"}}}'
composer require --dev renesans/testing:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

Базовый пакет не требует `phpunit/phpunit`. PHPUnit assertion-хелперы (`ResponseAssertions`, `MailerTester`, `FakeMailer`, `FakeHttpClient`) вынесены в отдельный пакет [`renesans/testing-phpunit`](../testing-phpunit/README.md) (подключается из того же path-репозитория: `composer require --dev renesans/testing-phpunit:^0.1.0`). Тесты и статический анализ в репозитории:

```bash
docker compose exec -T php ./vendor/bin/phpunit --testsuite Testing
docker compose exec -T php ./vendor/bin/phpstan analyse --memory-limit=1G packages/testing
```

## Быстрый старт

```php
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Http\Message\Response;
use Renesans\Http\Router;
use Renesans\Testing\TestClient;

$router = new Router();
$router->get('/health', static fn (): ResponseInterface => new Response(
    200,
    ['Content-Type' => 'application/json'],
    '{"status":"ok"}',
));

$client = TestClient::fromRouter($router);
$response = $client->get('/health');

$response->status();          // 200
$response->json('status');    // 'ok'
```

## TestClient и TestResponse

### Создание клиента

```php
// 1. Произвольный PSR-15 handler / callable с middleware
$client = TestClient::fromHandler($handler, [$middleware1, $middleware2], baseUri: 'http://localhost');

// 2. Router
$client = TestClient::fromRouter($router, [$sessionMiddleware], baseUri: 'http://localhost');

// 3. Application: берёт http.handler (по умолчанию Router::class) и http.middleware из конфига.
//    Если приложение не загружено, вызывает boot(). Дополнительные middleware добавляются в конец цепочки.
$client = TestClient::fromApplication($app, [$extraMiddleware], baseUri: 'http://localhost'); // принимает Renesans\DI\ApplicationContextInterface (Application его реализует)
```

Конструктор `TestClient` принимает:

```php
new TestClient(
    $handler,                         // RequestHandlerInterface|callable
    $middleware = [],                 // list<MiddlewareInterface|callable>
    $baseUri = 'http://localhost',
    $clock = null,                    // ?TestClock
    $csrfEndpoint = null,             // ?string, например '/auth/csrf'
    $csrfHeader = 'X-CSRF-Token',
    $autoCsrf = false,                // автоматически получать токен перед небезопасным запросом
);
```

`HttpTestClient` — наследник `TestClient` с тем же API.

### Запросы

```php
$client->get('/users', ['Accept' => 'application/json']);
$client->head('/users');
$client->post('/users', ['name' => 'Alice']);                  // форма
$client->put('/users/1', 'raw-body', ['Content-Type' => 'text/plain']);
$client->patch('/users/1', ['name' => 'Bob']);                 // форма
$client->delete('/users/1');

$client->json('POST', '/api/users', ['name' => 'Alice']);      // JSON
$client->postJson('/api/users', ['name' => 'Alice']);

$client->request('OPTIONS', '/users', '', ['X-Option' => 'yes'], ['cookie' => 'value'], [
    'REMOTE_ADDR' => '10.0.0.7',
]);
```

Настройки клиента:

```php
$client
    ->withHeaders(['Accept' => 'application/json'])
    ->withHeader('X-Trace', 'test-1')
    ->withoutHeader('X-Trace')
    ->withServerParam('REMOTE_ADDR', '203.0.113.10')
    ->withCookies(['theme' => 'dark'])
    ->withCookie('manual', 'value')
    ->withCookie(new \Renesans\Cookie\Cookie('name', 'value'))
    ->clearCookies();
```

Заголовки по умолчанию не перекрывают заголовки конкретного запроса. `withServerParams()`/`withServerParam()` применяются к запросам, построенным через методы клиента.

### RequestBuilder и TestRequest

Для сложных запросов используйте fluent-билдер:

```php
use Renesans\Testing\RequestBuilder;

$request = (new RequestBuilder('POST', '/upload', 'http://localhost'))
    ->withHeader('Accept', 'application/json')
    ->withQuery(['dry' => 1])
    ->withQueryParam('version', 2)
    ->withCookies(['session' => 'abc'])
    ->withRemoteAddr('192.168.1.20')
    ->withServerParam('HTTP_X_CUSTOM', 'yes')
    ->withAttribute('source', 'test')
    ->withMultipart(['title' => 'Report', 'meta' => ['public' => true]])
    ->withFile('document', 'file-contents', 'report.txt', 'text/plain')
    ->withUploadedFile('other', $uploadedFile)
    ->build(); // Renesans\Http\Message\ServerRequest
```

Доступные способы тела:

- `withForm(array $fields)` — `application/x-www-form-urlencoded`, `parsedBody` = массив.
- `withJson(array $data)` — `application/json`, `parsedBody` = массив. Явный `Content-Type` можно переопределить через `withHeader()`.
- `withMultipart(array $fields = [], array $files = [])`, `withFile()`, `withUploadedFile()` — `multipart/form-data`, `parsedBody` + `uploadedFiles`. Поддерживаются вложенные поля (`meta[public]`) и несколько файлов в одно поле (`field[]`). Позиция потоков загруженных файлов сохраняется.
- `withRaw(string $body, ?string $contentType = null)` — сырое тело.
- `withSession(Session $session)` — кладёт сессию в атрибут `Session::class`.
- `build()` возвращает новый `ServerRequest` при каждом вызове; тело можно переиспользовать.

`RequestBuilder` создаётся и через клиент: `$client->builder('POST', '/path')`. Отправить можно через `$client->send($builder)` или `$client->send($psrRequest)` / `sendRequest($psrRequest)`. Перед отправкой тело seekable-потока перематывается, поэтому один и тот же `ServerRequest` можно отправить повторно.

`TestRequest` — read-only обёртка для инспекции запроса:

```php
use Renesans\Testing\TestRequest;

$testRequest = (new RequestBuilder('POST', '/api', 'http://localhost'))
    ->withJson(['a' => 1])
    ->toTestRequest();

$testRequest->method();          // POST
$testRequest->path();            // /api
$testRequest->header('Accept');
$testRequest->headers();
$testRequest->cookies();
$testRequest->query();
$testRequest->body();
$testRequest->json('a');         // 1
$testRequest->parsedBody();
$testRequest->files();
$testRequest->file('document');
$testRequest->serverParam('REMOTE_ADDR');
$testRequest->attribute('name', $default);
$testRequest->getRequest();      // PSR-7 ServerRequestInterface
```

`TestRequest::json()` и `TestResponse::json()` бросают `RuntimeException` с понятным сообщением при пустом/невалидном JSON. Поддерживается dot-нотация: `json('user.profile.name', 'default')`.

### TestResponse

```php
$response = $client->get('/api/users/1');

$response->status();              // int (также statusCode(), getStatusCode())
$response->isSuccessful();        // 2xx
$response->isOk();                // 200
$response->isCreated();           // 201
$response->isNoContent();         // 204
$response->isRedirect();          // 3xx
$response->isClientError();       // 4xx
$response->isServerError();       // 5xx
$response->headers();             // array<string, list<string>> с нижним регистром имён
$response->hasHeader('Content-Type');
$response->header('Content-Type');       // ?string
$response->headerValues('Set-Cookie');   // list<string>
$response->headerLine('Set-Cookie');     // значения через ", "
$response->body();                // string (также getBody(), text())
$response->json();                // декодированный JSON
$response->json('user.id');
$response->cookies();             // list<Cookie> из Set-Cookie
$response->cookie('name');        // ?Cookie
$response->setCookieHeaders();
$response->getResponse();         // исходный PSR-7 ResponseInterface
```

Тело ответа и заголовки снимаются в момент создания `TestResponse`, поэтому повторные чтения безопасны. Исходный поток ответа тоже восстанавливается в начало, если он seekable.

### PHPUnit assertion-хелперы

`ResponseAssertions` — статический класс, не требующий наследования:

```php
use Renesans\Testing\PhpUnit\ResponseAssertions;
// BC-алиас: use Renesans\Testing\ResponseAssertions;

ResponseAssertions::assertOk($response);
ResponseAssertions::assertStatus($response, 201);
ResponseAssertions::assertCreated($response);
ResponseAssertions::assertNoContent($response);
ResponseAssertions::assertRedirect($response, '/login');
ResponseAssertions::assertHeader($response, 'Content-Type', 'application/json');
ResponseAssertions::assertHeaderMissing($response, 'X-Debug');
ResponseAssertions::assertSee($response, 'Alice');
ResponseAssertions::assertDontSee($response, 'error');
ResponseAssertions::assertJsonPath($response, 'user.id', 42);
```

При падении в сообщении выводится статус и тело ответа.

### Cookie jar

`TestClient` хранит cookies между запросами в `Renesans\Cookie\CookieJar`:

- несколько заголовков `Set-Cookie` обрабатываются независимо;
- учитываются `Path`, `Domain`, `Secure`, `Expires` и `Max-Age`;
- удаление (`Max-Age=0`, истёкший `Expires`) удаляет cookie из jar;
- запросы отправляют `Cookie` и заполняют `cookieParams`;
- истёкшие cookies не отправляются; `cookies()`, `cookie()` не возвращают истёкшие;
- cookie с `Secure` отправляется только по `https://`.

```php
$client = TestClient::fromRouter($router, baseUri: 'http://localhost');
$client->get('/login');
$client->cookie('renesans_session'); // ?Cookie
$client->cookies();                  // list<Cookie>
```

Если `Max-Age` задан без `Expires`, момент истечения вычисляется от `TestClock` в момент получения ответа.

### CSRF

По умолчанию CSRF-интеграция выключена. Включить можно опцией конструктора или через `withCsrf()`:

```php
// Вариант 1: получить токен после явного GET /auth/csrf
$client = TestClient::fromRouter($router, $middleware, csrfEndpoint: '/auth/csrf');
$client->get('/auth/csrf');           // токен извлекается и сохраняется
$client->csrfToken();                 // string|null
$client->post('/submit', ['a' => 1]); // X-CSRF-Token добавляется автоматически

// Вариант 2: автоматически получить токен перед первым POST/PUT/PATCH/DELETE
$client = TestClient::fromRouter($router, $middleware)
    ->withCsrf('/auth/csrf', 'X-CSRF-Token', auto: true);

// Вариант 3: свой endpoint/заголовок
$client->withCsrf('/csrf', 'X-XSRF-Token', true);

// Вариант 4: задать токен вручную (без endpoint)
$client->withCsrfToken('known-token');
$client->delete('/items/1'); // X-CSRF-Token: known-token

$client->csrfHeader();                // текущее имя заголовка
```

Правила:

- токен автоматически подставляется только в небезопасные методы (`POST`, `PUT`, `PATCH`, `DELETE` и любые кроме `GET`, `HEAD`, `OPTIONS`, `TRACE`), если запрос ещё не содержит CSRF-заголовок;
- явно переданный заголовок запроса никогда не перезаписывается;
- токен извлекается из ответа на `GET` к `csrfEndpoint` (сравнивается путь без query): заголовок `csrfHeader`, JSON-поля `token`, `csrf_token`, `csrfToken` на верхнем уровне или внутри `data`, HTML `<meta name="csrf-token" content="...">`, скрытое поле `name="_token"`;
- если `autoCsrf: true` и токена ещё нет, клиент сначала выполняет `GET csrfEndpoint`, затем прикрепляет токен к исходному запросу. При ошибке получения токена запрос уйдёт без заголовка.

```
CookieMiddleware → SessionMiddleware → AuthMiddleware → CsrfMiddleware
```

Именно в таком порядке middleware в тестах ведёт себя как в реальном HTTP-сервере: `CookieMiddleware` создаёт `CookieJar`, `SessionMiddleware` читает/сохраняет сессию, `AuthMiddleware` использует jar и сессию, `CsrfMiddleware` проверяет токен.

## Сессии и аутентификация

### SessionTestHelper

```php
use Renesans\Session\SessionOptions;
use Renesans\Testing\SessionTestHelper;
use Renesans\Testing\TestClock;

$clock = new TestClock(1000);
$sessions = new SessionTestHelper(
    $clock,
    new SessionOptions(secure: false, gcProbability: 0),
);

$sessions->manager();     // SessionManager
$sessions->store();       // SessionStoreInterface (по умолчанию InMemorySessionStore)
$sessions->middleware();  // SessionMiddleware
$sessions->options();
$sessions->clock();

$session = $sessions->createSession(['user_id' => 7], withCsrf: true);
$sessions->csrfToken($session);  // гарантирует токен и сохраняет сессию в store
$cookie = $sessions->cookieFor($session); // Cookie с id/подписью и атрибутами из SessionOptions

$sessions->save($session);       // ?Cookie
$sessions->destroy($session);    // ?Cookie удаления
```

По умолчанию используются `secure: false` и `gcProbability: 0`, чтобы cookie работали с `http://localhost` и тесты были детерминированы. Если передать свои `SessionOptions`, используются они. Для файлового хранилища:

```php
$sessions = SessionTestHelper::withFileStore('/tmp/sessions-test', $clock, new SessionOptions(
    secure: false,
    gcProbability: 0,
));
```

`withFileStore()` создаёт `FileSessionStore` в указанном каталоге; каталог нужно очистить в `tearDown()`.

### UserFactory и TestUser

```php
use Renesans\Testing\TestUser;
use Renesans\Testing\UserFactory;

$factory = new UserFactory(); // Argon2id с memoryCost=1024, timeCost=1, threads=1, bcryptCost=4
$user = $factory->create(
    'user-1',
    'password',
    ['admin'],
    ['posts.update'],
    ['email' => 'alice@example.com', 'name' => 'Alice'],
);

$user = $factory->createForEmail('bob@example.com', 'user-2', 'secret');
$hash = $factory->hash('password');
$provider = new \Renesans\Auth\InMemoryUserProvider();
$factory->register($provider, $user); // если credentials не переданы, добавит ['email' => ...] при наличии email

TestUser::create('user-1', 'password', ['admin'], ['posts.update'], ['email' => 'alice@example.com']);
TestUser::withPassword('user-1', 'password', ['user']);
TestUser::withoutPassword('user-1', ['guest']);
TestUser::withHash('user-1', $hash, ['admin']);
```

### AuthTestKit

`AuthTestKit` собирает готовый стек из in-memory компонентов:

- `SessionTestHelper` (`InMemorySessionStore` + `SessionManager`);
- `InMemoryUserProvider`;
- `SessionGuard` (ключ по умолчанию `auth.user_id`);
- `PasswordAuthenticator` с low-cost hasher из `UserFactory`;
- `RememberMeManager` + `InMemoryRememberTokenStore`;
- `Gate`;
- `AuthManager`.

```php
use Renesans\Auth\AuthMiddleware;
use Renesans\Cookie\CookieMiddleware;
use Renesans\Csrf\CsrfMiddleware;
use Renesans\Testing\AuthTestKit;
use Renesans\Testing\TestClient;

$kit = new AuthTestKit();
$user = $kit->createUserForEmail(
    'alice@example.com',
    'user-1',
    'secret',
    ['admin'],
    ['posts.update'],
    ['name' => 'Alice'],
);

$kit->manager();         // AuthManager
$kit->sessions();        // SessionTestHelper
$kit->users();           // UserFactory
$kit->provider();        // InMemoryUserProvider
$kit->gate();            // Gate
$kit->sessionGuard();
$kit->authenticator();
$kit->rememberMe();
$kit->rememberStore();
$kit->clock();
```

Конструктор допускает подмену частей:

```php
new AuthTestKit(
    clock: $clock,
    sessions: $sessions,
    users: $factory,
    gate: $gate,
    provider: $provider,
    rememberStore: $rememberStore,
    rememberOptions: $rememberOptions,
);
```

### Интеграция с реальным AuthMiddleware

```php
$middleware = [
    new CookieMiddleware(),
    $kit->sessions()->middleware(),
    new AuthMiddleware($kit->manager()),
    new CsrfMiddleware(),
];

$client = TestClient::fromRouter($router, $middleware, clock: $kit->clock())
    ->withCsrf('/auth/csrf', 'X-CSRF-Token', true);

// Гость
$client->get('/me')->status(); // 401

// Логин через реальный endpoint: attempt() + remember-me cookie
$client->post('/login', [
    'email' => 'alice@example.com',
    'password' => 'secret',
]);
$client->get('/me')->json('id'); // 'user-1'

// Быстрый вход без POST /login: AuthTestKit создаёт сессию в store и ставит cookie клиенту
$acting = TestClient::fromRouter($router, $middleware, clock: $kit->clock())
    ->withAuth($kit);
$acting->asUser($user);          // алиас loginAs($user)
$acting->get('/me')->status();   // 200

// Remember-me: можно перенести cookie в другой клиент
$rememberCookie = $client->cookie('renesans_remember');
$other = TestClient::fromRouter($router, $middleware, clock: $kit->clock())
    ->withCookie($rememberCookie);
$other->get('/me')->json('via_remember'); // true
```

`TestClient::loginAs(UserInterface $user, bool $remember = false)`:

- если клиенту назначен `withAuth($kit)`, делегирует `AuthTestKit::login()`: создаёт сессию в store с ключом guard и прикрепляет cookie (и remember-cookie при `remember: true`). Это рабочий вариант для стека с `SessionMiddleware` + `AuthMiddleware`;
- если `AuthTestKit` не назначен, использует `withSession($session)` или создаёт новый `Session` и кладёт его в атрибут запроса `Session::class`, записывая `auth.user_id`. Это удобно для unit-тестов handler/middleware без `SessionMiddleware`, но при наличии `SessionMiddleware` атрибут будет заменён сессией из cookie — используйте `withAuth($kit)`.

`AuthTestKit::login(TestClient $client, UserInterface $user, bool $remember = false)`, `loginSession(Session $session, UserInterface $user)`, `remember(TestClient $client, UserInterface $user)` доступны отдельно. Для ручной установки remember-cookie: `TestClient::withRememberCookie($user)` (требует `withAuth()`).

Cookies сессии следуют `SessionOptions`: при `secure: true` (значение по умолчанию у `SessionOptions`) используйте `baseUri: 'https://...'`, либо создайте helper с `secure: false`. `AuthTestKit` по умолчанию использует `SessionTestHelper` с `secure: false`.

## MailerTester / FakeMailer

`MailerTester` оборачивает `Renesans\Mailer\Mailer` + `MemoryTransport`. `FakeMailer` — наследник без дополнительного поведения.

```php
use Renesans\Mailer\Address;
use Renesans\Mailer\Message;
use Renesans\Testing\FakeMailer;

$mailer = new FakeMailer();                         // default From: no-reply@example.com
// или new FakeMailer(new Address('sender@example.com', 'Sender'));

$mailer->message()
    ->to('user@example.com', 'User')
    ->cc('copy@example.com')
    ->subject('Reset password')
    ->text("Reset: https://app.example.com/reset?token=0123456789abcdef0123456789abcdef\n")
    ->html('<p><a href="https://app.example.com/reset?token=0123456789abcdef0123456789abcdef">Reset</a></p>')
    ->send();

$mailer->messages();     // list<Message>
$mailer->rendered();     // list<string> MIME
$mailer->last();         // ?Message
$mailer->lastRendered(); // ?string
$mailer->count();
$mailer->lastFor('user@example.com');   // ищет по To/Cc/Bcc, регистр не важен, поддерживает Address и "Name <email>"
$mailer->lastFor(new Address('copy@example.com'));
$mailer->messagesFor('hidden@example.com');
$mailer->clear();
$mailer->mailer();       // Mailer
$mailer->transport();    // MemoryTransport
$mailer->newMessage();   // MessageBuilder
```

Assertions (бросают `PHPUnit\Framework\AssertionFailedError` с описанием отправленных писем):

```php
$mailer->assertSent(static fn (Message $message): bool => $message->subject === 'Reset password');
$mailer->assertSentTo('user@example.com');
$mailer->assertSentTo('user@example.com', static fn (Message $message): bool => str_contains($message->textBody ?? '', 'Reset'));
$mailer->assertNotSentTo('other@example.com');
$mailer->assertNothingSent();
$mailer->assertSentCount(1);
```

Извлечение ссылок и токенов из последнего или указанного письма (`$message` — второй аргумент):

```php
$links = $mailer->extractLinks();          // абсолютные URL из text/html + href из HTML, без дублей
$links = $mailer->links();                 // алиас extractLinks()
$link = $mailer->link('reset');            // первая ссылка, содержащая подстроку
$link = $mailer->link('reset', $message);

$tokens = $mailer->extractTokens();        // по умолчанию /[A-Za-z0-9_\-]{32,}/
$tokens = $mailer->extractTokens('/token=([A-Za-z0-9\-]+)/', $message);
$token = $mailer->token('/token=([A-Za-z0-9\-]+)/');
```

Токены ищутся в text и HTML телах, HTML предварительно декодируется. Если для regex задана группа захвата, возвращается она. `extractLinks()`/`extractTokens()` без отправленных писем и без явного `$message` бросают `RuntimeException`; некорректный regex — `InvalidArgumentException`.

## FakeHttpClient

PSR-18 `ClientInterface` для OAuth2/OIDC, S3, webhook и любых исходящих HTTP-вызовов. Реализует `Renesans\Webhooks\SafeWebhookHttpClientInterface` (не следует редиректам), поэтому подходит для `WebhookDispatcher`; для `SafeWebhookUrlPolicy(resolveDns: false)` используйте `allowPrivate: true` в тестах либо policy с DNS-резолвером. Регистрирует маршруты, очередь ответов и записывает все запросы.

```php
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Renesans\Http\Message\Response;
use Renesans\Testing\FakeHttpClient;

$http = new FakeHttpClient();

// Точный URL; если в шаблоне нет '?' и '*', query-строка запроса игнорируется
$http->on('GET', 'https://api.example.com/users', new Response(
    200,
    ['Content-Type' => 'application/json'],
    '{"users":[]}',
));

// Wildcard '*' по полному URL или URL без query
$http->on('POST', 'https://api.example.com/users/*', static function (RequestInterface $request): array {
    return [
        'status' => 201,
        'headers' => ['Content-Type' => 'application/json', 'X-Path' => $request->getUri()->getPath()],
        'body' => '{"created":true}',
    ];
});

// Произвольный matcher запроса; метод '*' или 'ANY' подходит к любому методу
$http->on('*', static fn (RequestInterface $r): bool => str_ends_with($r->getUri()->getPath(), '/health'), new Response(204));
$http->on('ANY', 'https://api.example.com/raw', 'plain body');

// Очередь ответов имеет приоритет над маршрутами и расходуется FIFO
$http->queue('{"queued":true}');
$http->queue(static function (RequestInterface $request): ResponseInterface {
    return new Response(202, [], 'accepted');
});
```

Формы ответа:

- `ResponseInterface` — при каждом вызове создаётся свежая копия со своим потоком тела;
- `string` — тело ответа `200`;
- `callable(RequestInterface): ResponseInterface|string|array{status?: int, headers?: array<string, string|list<string>>, body?: string}` — исключение внутри callback оборачивается в `FakeHttpClientException` с сохранением предыдущего исключения;
- `queue(...)` принимает те же типы.

Поведение и проверки:

```php
$response = $http->sendRequest(new Request(
    'POST',
    'https://api.example.com/users?dry=1',
    ['Content-Type' => 'application/json', 'X-Trace' => 'trace-1'],
    '{"name":"Alice"}',
));

$http->requests();      // list<RequestInterface> — снимки запросов с читаемым телом
$http->lastRequest();
$http->requestCount();

$http->assertSent(static function (RequestInterface $r): bool {
    return $r->getMethod() === 'POST'
        && str_contains((string) $r->getBody(), 'Alice')
        && $r->getHeaderLine('X-Trace') === 'trace-1';
});
$http->assertRequest('POST', 'https://api.example.com/users*');
$http->assertRequest('POST', static fn (RequestInterface $r): bool => $r->getUri()->getQuery() === 'dry=1');
$http->assertNotSent('GET', 'https://api.example.com/users*');
$http->assertNothingSent();
$http->assertSentCount(1);

$http->clear();         // очищает запросы и очередь, маршруты остаются
$http->clearRequests();
$http->clearQueue();
$http->reset();         // очищает всё, включая маршруты
```

Если ни очередь, ни маршрут не подошли, бросается `FakeHttpClientException` (реализует `Psr\Http\Client\ClientExceptionInterface`) с методом и URL запроса. Записи в `requests()` изолированы от чтения тела внутри matcher/callback.

## TestClock

Управляемые часы для сессий, JWT, 2FA, rate limit, remember-me, Cookie `Max-Age` и т.д.

```php
use Renesans\Testing\TestClock;

$clock = new TestClock(1000);
$clock->now();       // 1000
$clock();            // 1000 (__invoke)
$clock->set(2000);   // $this
$clock->advance(60); // $this
$clock->rewind(10);  // $this
$closure = $clock->toClosure(); // Closure(): int для API, принимающего ?Closure
```

Отрицательные timestamp, отрицательный `advance`/`rewind` и `rewind` ниже нуля приводят к `InvalidArgumentException`.

С `SessionManager`, `RememberMeManager`, `JwtOptions`, `InMemoryRateLimitStore`, `InMemorySessionStore` передавайте `$clock->toClosure()`; с `TestClient` — `clock: $clock`. Пример с rate limit:

```php
use Renesans\RateLimit\InMemoryRateLimitStore;
use Renesans\RateLimit\RateLimiter;

$clock = new TestClock(1000);
$limiter = new RateLimiter(new InMemoryRateLimitStore($clock->toClosure()));

$limiter->attempt('login', maxAttempts: 2, decaySeconds: 60)->allowed; // true
$limiter->attempt('login', 2, 60)->allowed;                           // true
$limiter->attempt('login', 2, 60)->allowed;                           // false
$clock->advance(60);
$limiter->attempt('login', 2, 60)->allowed;                           // true
```

## JwtTestHelper

```php
use Renesans\Testing\JwtTestHelper;
use Renesans\Testing\TestClock;

$clock = new TestClock(1000);
$jwt = new JwtTestHelper($clock, 'secret-a');

$jwt->clock();
$jwt->secret();
$jwt->key();                    // HmacKey
$jwt->options();                // JwtOptions::withClock($clock->toClosure())
$jwt->manager();                // JwtManager с HmacKey и часами
$jwt->manager($customOptions, 'other-secret');

$token = $jwt->token('user-1', ['role' => 'admin'], expiresIn: 60);
$token = $jwt->issue(['role' => 'admin'], subject: 'user-1', expiresIn: 60);
$expired = $jwt->expiredToken('user-1', [], expiredSecondsAgo: 10);

$decoded = $jwt->decode($token); // Renesans\Jwt\Jwt; бросает ExpiredTokenException/SignatureException и т.п.
$decoded->getSubject();
$decoded->getClaim('role');
$decoded->getExpiration();

$clock->advance(61);
$jwt->decode($token); // ExpiredTokenException
```

`Simulate time` для JWT работает потому, что `JwtManager` выпускает `iat` и проверяет `exp`/`nbf` по `JwtOptions::now()`, привязанному к `TestClock`.

## ORM Factory и Fake-данные

Плотная интеграция с ORM (`renesans/orm` должен быть установлен в проекте): базовый класс
`Renesans\Testing\Factory\Factory<T>` создаёт сущности через reflection и метаданные ORM,
автоматически заполняет не заданные `#[Column]` поля (кроме generated primary key) фейковыми
значениями по типу колонки и умеет сохранять сущности через `EntityManager`.

```php
use Renesans\Testing\Factory\Factory;
use Renesans\Testing\Factory\Fake;
use Renesans\Testing\Factory\FactoryRegistry;
use Renesans\Testing\Factory\FactoryException;

/**
 * @extends Factory<User>
 */
final class UserFactory extends Factory
{
    protected function entityClass(): string
    {
        return User::class;
    }

    protected function definition(): array
    {
        return [
            'name' => $this->fake()->name(),
            'email' => $this->fake()->email(),
        ];
    }
}

$factory = new UserFactory($entityManager, new Fake(42));

$made = $factory->make(['age' => 30]);       // User, без persist
$user = $factory->create(['age' => 30]);     // User, persist + flush
$users = $factory->createMany(3, ['active' => false]); // list<User>
$list = $factory->count(3)->make();          // list<User>
$same = $factory->times(3)->count(1)->create(); // list<User>
$none = $factory->count(0)->create();        // []
```

- `make()`/`create()` возвращают одиночную сущность, пока не вызван `count()`/`times()`, и
  `list<T>` при заданном количестве. `makeMany()`/`createMany()` всегда возвращают список.
- Атрибуты можно передавать по имени свойства или по имени колонки; неизвестный атрибут
  вызывает `FactoryException`. Явные атрибуты перекрывают `state()`.
- `state(array|callable $state)` накапливает состояния; callable получает текущий массив
  атрибутов и должен вернуть массив. `sequence([...])` циклически применяет наборы атрибутов
  или callable к генерируемым сущностям.
- `make()` работает и без `EntityManager` (метаданные читаются через `MetadataFactory`),
  `create()` без `EntityManager` бросает `FactoryException`.
- Если у сущности есть обязательные параметры конструктора, они сопоставляются с атрибутами по
  имени (camelCase/snake_case); отсутствие значения даёт `FactoryException` вместо обхода
  конструктора. Оставшиеся неинициализированные немаппированные свойства заполняются
  безопасными значениями по типу (nullable → `null`, builtin → `''`/`0`/`false`/`[]`,
  `DateTimeInterface` → `DateTimeImmutable`), а не остаются uninitialized.
- `TestClient` с `autoCsrf` получает CSRF-токен до применения cookie jar, поэтому cookie новой
  сессии из auto-fetch попадает в исходный запрос; при ротации сессии (новый `Set-Cookie`)
  автоматически полученный токен сбрасывается и перезапрашивается.
- Для необязательных полей при отсутствии значения генерируются подходящие fake-значения:
  `int`/`float`/`decimal`, `bool`, `string`/`text`, `uuid`, `datetime`/`date` (с учётом PHP-типа
  свойства: `DateTimeImmutable`/`DateTimeInterface` или строка), `json`, `binary`. Для свойств
  с `email`/`name` в имени подбираются email/имя; generated primary key остаётся `null`.
- Связи поддерживаются значениями-сущностями, фабриками и замыканиями:

```php
$post = (new PostFactory($entityManager))->create([
    'title' => 'Hello',
    'author' => $user,                          // существующая сущность
    'tags' => [                                 // to-many: массив сущностей/фабрик/callable
        $tagFactory->state(['label' => 'php']),
        $tagFactory->state(['label' => 'orm']),
    ],
]);

$postByFactory = (new PostFactory($entityManager))->create([
    'author' => fn (): User => $userFactory->create(), // callable без аргументов
]);
$postWithFactory = (new PostFactory($entityManager))->create([
    'author' => $userFactory, // при create() вызовет create(), при make() — make()
]);
```

Для `create()` несохранённые связанные сущности с пустым идентификатором автоматически
ставятся в `UnitOfWork` перед основной сущностью; фабричные связи сохраняются сами.

`FactoryRegistry` сопоставляет класс сущности и фабрику (экземпляр, class-string фабрики или
замыкание без аргументов), а `make()`/`create()` делегируют вызов:

```php
$registry = new FactoryRegistry($entityManager, new Fake(42));
$registry->register(User::class, UserFactory::class);
$registry->register(Post::class, static fn () => new PostFactory($entityManager));

$registry->has(User::class);          // true
$registry->for(User::class);          // UserFactory
$user = $registry->create(User::class, ['age' => 30]);
$registry->make(User::class);         // User без сохранения
$registry->forget(Post::class);
$registry->entityClasses();
```

### Fake

`Renesans\Testing\Factory\Fake` — детерминированный seedable-генератор без внешних
зависимостей (xorshift32, а не глобальный `mt_rand`):

```php
use Renesans\Testing\Factory\Fake;

$fake = new Fake(1234);          // одинаковый seed -> одинаковая последовательность
$fake->int(1, 100);
$fake->intBetween(1, 100);
$fake->number(1, 100);
$fake->float(0.0, 10.0);
$fake->bool();                   // вероятность true 50%, bool(100) -> всегда true
$fake->string(16);
$fake->word(); $fake->words(3); $fake->sentence(5); $fake->text(80);
$fake->name(); $fake->firstName(); $fake->lastName();
$fake->email(); $fake->safeEmail(); // уникальность за счёт внутреннего счётчика
$fake->date(); $fake->dateTime();   // Y-m-d / DateTimeImmutable в UTC
$fake->uuid();                      // v4-совместимый UUID
$fake->randomElement([1, 2, 3]);    // также choice()/pick()
$fake->seed(5678);                  // сброс состояния
Fake::seeded(42);
```

Некорректный диапазон/пустой массив/отрицательная длина вызывают `InvalidArgumentException`.
`UserFactory`/`TestUser` для аутентификации (`GenericUser`) остаются отдельным API и описаны
выше.

## Интеграция с PHPUnit

- Пакет совместим с PHPUnit 12/13 (проверено на 13.5).
- `ResponseAssertions`, `MailerTester`, `FakeHttpClient` живут в `renesans/testing-phpunit` (namespace `Renesans\Testing\PhpUnit`) и используют `PHPUnit\Framework\Assert`; в `renesans/testing-phpunit` доступны BC-алиасы прежних имён `Renesans\Testing\*`.
- В тестах можно использовать `#[Test]` и `TestCase` как обычно.
- При необходимости подключите свои тесты в `phpunit.xml` (корневой `testsuite Testing` уже есть).
- После каждого теста очищайте временные каталоги файловых сессий/загрузок; для `Application` вызывайте `shutdown()` в `finally`.

## Ограничения

- Нет реальных сетевых сокетов и запуска HTTP-сервера: `TestClient` вызывает PSR-15 handler in-process. Не тестируются парсинг протокола HTTP/1.1, TLS, HTTP/2, реальные `HttpServer`/`HttpKernel` (для них есть тесты в пакете `http`).
- `TestClient` не выполняет редиректы, не исполняет JavaScript, не парсит HTML-формы; статусы 3xx возвращаются как есть.
- `TestClient` не читает multipart-тело автоматически: для multipart используйте `RequestBuilder::withMultipart()/withFile()/withUploadedFile()`, `parsedBody` и `uploadedFiles` заполняются билдером. `request()`/`post()` с массивом отправляют `application/x-www-form-urlencoded`.
- `TestClient::withSession()` подставляет атрибут `Session::class` в запрос. Если в стеке есть реальный `SessionMiddleware`, он заменит атрибут сессией из cookie — для интеграционных тестов используйте `SessionTestHelper` + cookie или `AuthTestKit` + `withAuth()->loginAs()`.
- `TestClient` не хранит историю запросов, только `lastRequest()`/`lastResponse()` (в отличие от `FakeHttpClient`, который пишет все запросы). Cookie jar не разделяет host-only cookies по конкретному хосту, если у cookie не задан `Domain`.
- `AuthTestKit` работает только с `InMemoryUserProvider`/`InMemoryRememberTokenStore`; для БД/Redis-хранилищ собирайте компоненты вручную и используйте `TestClock`.
- `MailerTester` не декодирует quoted-printable/base64 MIME для извлечения ссылок/токенов: поиск идёт по исходным `Message::$textBody`/`$htmlBody`, которые обычно являются читаемым текстом; вложения не индексируются.
- `FakeHttpClient` не выполняет PSR-18 редиректы, не эмулирует сетевые ошибки на уровне протокола (для ошибок используйте callback, бросающий исключение) и требует явного маршрута/очереди для каждого запроса. Он подходит для OAuth2/OIDC/S3-клиентов, но специализированных `FakeOAuth2`/`FakeOidc`/`WebAuthnTestAuthenticator` в пакете нет — используйте `FakeHttpClient`, in-memory stores заинтересованных пакетов и штатные классы OAuth2/OIDC/WebAuthn.
- `TestResponse` снимает тело ответа в конструктор; для потоковых ответов без конца (бесконечные/`StreamingBody` с незакрытым источником) читайте исходный `ResponseInterface` через `getResponse()`, а не создавайте `TestResponse`.
- `FakeHttpClient` и `ResponseAssertions`/`MailerTester` требуют PHPUnit и поставляются пакетом `renesans/testing-phpunit` (подключайте его в `require-dev`); сам `renesans/testing` PHPUnit не требует.
