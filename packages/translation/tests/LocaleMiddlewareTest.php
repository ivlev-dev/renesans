<?php

declare(strict_types=1);

namespace Renesans\Translation\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\Translation\Catalogs\ArrayCatalog;
use Renesans\Translation\LocaleNegotiator;
use Renesans\Translation\Middleware\LocaleMiddleware;
use Renesans\Translation\Translator;
use Renesans\Translation\ValidationTranslator;
use Renesans\Validation\Attribute\Required;
use Renesans\Validation\Validator;
use RuntimeException;
use Time\Duration;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\await;
use function Renesans\Coroutine\delay;

final class LocaleMiddlewareTest extends TestCase
{
    private function translator(string $locale = 'en'): Translator
    {
        return new Translator(new ArrayCatalog([
            'en' => [
                'hello' => 'Hello',
                'validation' => ['required' => 'Field :field is required (en).'],
            ],
            'ru' => [
                'hello' => 'Привет',
                'validation' => ['required' => 'Поле :field обязательно (ru).'],
            ],
            'de' => [
                'hello' => 'Hallo',
                'validation' => ['required' => 'Feld :field erforderlich (de).'],
            ],
        ]), $locale, 'en');
    }

    /**
     * @return RequestHandlerInterface&object{request: ?ServerRequestInterface}
     */
    private function handler(): RequestHandlerInterface
    {
        return new class () implements RequestHandlerInterface {
            public ?ServerRequestInterface $request = null;

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->request = $request;

                return new Response(200, [], 'ok');
            }
        };
    }

    private function runLoop(EventLoop $loop, float $timeoutSeconds = 0.8): void
    {
        $deadline = \hrtime(true) + (int) ($timeoutSeconds * 1_000_000_000);

        while (!$loop->isIdle()) {
            $now = \hrtime(true);
            if ($now >= $deadline) {
                self::fail('Event loop did not become idle in time');
            }

            $remaining = min(20_000_000, $deadline - $now);
            $loop->runOnce(Duration::fromNanoseconds(max(1, $remaining)));
        }
    }

    #[Test]
    public function itNegotiatesAcceptLanguageForRequestScopeAndRestoresBaseLocale(): void
    {
        $translator = $this->translator('en');
        $handler = $this->handler();
        $request = new ServerRequest('GET', '/', [
            'Accept-Language' => 'fr;q=0.5, ru;q=0.9, en;q=0.8',
        ]);

        $response = (new LocaleMiddleware($translator))->process($request, $handler);

        self::assertSame(200, $response->getStatusCode());
        self::assertNotNull($handler->request);
        self::assertSame('ru', $handler->request->getAttribute('locale'));

        $scoped = $handler->request->getAttribute('translator');
        self::assertInstanceOf(Translator::class, $scoped);
        self::assertNotSame($translator, $scoped);
        self::assertSame('ru', $scoped->getLocale());
        self::assertSame('Привет', $scoped->translate('hello'));

        self::assertSame('en', $translator->getBaseLocale());
        self::assertSame('en', $translator->getLocale());
        self::assertSame('Hello', $translator->translate('hello'));
    }

    #[Test]
    public function itFallsBackToDefaultOrCurrentLocaleAndDoesNotMutateGlobalState(): void
    {
        $translator = $this->translator('ru');
        $handler = $this->handler();
        $middleware = new LocaleMiddleware($translator, defaultLocale: 'en');

        $middleware->process(new ServerRequest('GET', '/'), $handler);
        $request = $handler->request;
        self::assertNotNull($request);
        self::assertSame('en', $request->getAttribute('locale'));
        $scoped = $request->getAttribute('translator');
        self::assertInstanceOf(Translator::class, $scoped);
        self::assertSame('en', $scoped->getLocale());
        self::assertSame('ru', $translator->getBaseLocale());
        self::assertSame('ru', $translator->getLocale());

        (new LocaleMiddleware($translator))->process(
            new ServerRequest('GET', '/', ['Accept-Language' => 'ja;q=0.9']),
            $handler,
        );
        $request = $handler->request;
        self::assertNotNull($request);
        self::assertSame('ru', $request->getAttribute('locale'));
        $scoped = $request->getAttribute('translator');
        self::assertInstanceOf(Translator::class, $scoped);
        self::assertSame('ru', $scoped->getLocale());
        self::assertSame('ru', $translator->getBaseLocale());
    }

    #[Test]
    public function itPrioritizesQueryThenCookieThenHeader(): void
    {
        $translator = $this->translator();
        $handler = $this->handler();

        $request = (new ServerRequest('GET', '/?lang=ru', ['Accept-Language' => 'de']))
            ->withCookieParams(['locale' => 'de']);
        $middleware = new LocaleMiddleware(
            $translator,
            defaultLocale: 'en',
            attribute: 'request_locale',
            queryParameter: 'lang',
            cookieName: 'locale',
        );

        $middleware->process($request, $handler);
        $handled = $handler->request;
        self::assertNotNull($handled);
        self::assertSame('ru', $handled->getAttribute('request_locale'));
        $scoped = $handled->getAttribute('translator');
        self::assertInstanceOf(Translator::class, $scoped);
        self::assertSame('ru', $scoped->getLocale());
        self::assertSame('en', $translator->getBaseLocale());

        $cookieOnly = (new ServerRequest('GET', '/', ['Accept-Language' => 'de']))
            ->withCookieParams(['locale' => 'ru']);
        $middleware->process($cookieOnly, $handler);
        $handled = $handler->request;
        self::assertNotNull($handled);
        self::assertSame('ru', $handled->getAttribute('request_locale'));
        $scoped = $handled->getAttribute('translator');
        self::assertInstanceOf(Translator::class, $scoped);
        self::assertSame('ru', $scoped->getLocale());
        self::assertSame('en', $translator->getBaseLocale());

        $headerOnly = new ServerRequest('GET', '/?lang=unsupported', ['Accept-Language' => 'de']);
        $middleware->process($headerOnly, $handler);
        $handled = $handler->request;
        self::assertNotNull($handled);
        self::assertSame('de', $handled->getAttribute('request_locale'));
        $scoped = $handled->getAttribute('translator');
        self::assertInstanceOf(Translator::class, $scoped);
        self::assertSame('de', $scoped->getLocale());
        self::assertSame('en', $translator->getBaseLocale());
    }

    #[Test]
    public function itMatchesPrimaryLanguageSubtagAndHonorsExplicitlyInjectedNegotiator(): void
    {
        $translator = $this->translator('en');
        $handler = $this->handler();
        $middleware = new LocaleMiddleware(
            $translator,
            negotiator: new LocaleNegotiator(),
            defaultLocale: 'en',
            attribute: 'locale',
        );

        $middleware->process(
            new ServerRequest('GET', '/', ['Accept-Language' => 'ru-RU, en;q=0.5']),
            $handler,
        );
        $request = $handler->request;
        self::assertNotNull($request);
        self::assertSame('ru', $request->getAttribute('locale'));
        $scoped = $request->getAttribute('translator');
        self::assertInstanceOf(Translator::class, $scoped);
        self::assertSame('ru', $scoped->getLocale());
        self::assertSame('en', $translator->getBaseLocale());
    }

    #[Test]
    public function itRestoresLocaleWhenHandlerThrows(): void
    {
        $translator = $this->translator('de');
        $handler = new class () implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                throw new RuntimeException('handler failed');
            }
        };

        try {
            (new LocaleMiddleware($translator))->process(
                new ServerRequest('GET', '/', ['Accept-Language' => 'ru']),
                $handler,
            );
            self::fail('Expected RuntimeException');
        } catch (RuntimeException $exception) {
            self::assertSame('handler failed', $exception->getMessage());
        }

        self::assertSame('de', $translator->getBaseLocale());
        self::assertSame('de', $translator->getLocale());
        self::assertSame('Hallo', $translator->translate('hello'));
    }

    #[Test]
    public function itIsolatesLocaleBetweenParallelCoroutinesAndValidation(): void
    {
        $loop = new EventLoop();
        Loop::set($loop);

        try {
            $translator = $this->translator('en');
            $validator = new Validator(translator: new ValidationTranslator($translator));
            $handler = new class ($translator, $validator) implements RequestHandlerInterface {
                /** @var array<string, array<string, mixed>> */
                public array $records = [];

                public function __construct(
                    private readonly Translator $translator,
                    private readonly Validator $validator,
                ) {
                }

                public function handle(ServerRequestInterface $request): ResponseInterface
                {
                    $id = (string) $request->getAttribute('test_id');
                    $expected = (string) $request->getAttribute('locale');
                    $scoped = $request->getAttribute('translator');

                    $this->records[$id]['start_locale'] = $this->translator->getLocale();
                    $this->records[$id]['start_text'] = $this->translator->translate('hello');

                    delay(0.005);

                    $this->records[$id]['after_locale'] = $this->translator->getLocale();
                    $this->records[$id]['after_text'] = $this->translator->translate('hello');
                    $this->records[$id]['validation'] = $this->validator
                        ->validateValue(null, new Required(), 'name')
                        ->firstViolation()
                        ?->message;
                    $this->records[$id]['expected'] = $expected;
                    $this->records[$id]['scoped_same'] = $scoped === $this->translator;
                    $this->records[$id]['scoped_locale'] = $scoped instanceof Translator ? $scoped->getLocale() : null;
                    $this->records[$id]['scoped_text'] = $scoped instanceof Translator ? $scoped->translate('hello') : null;

                    return new Response(200);
                }
            };
            $middleware = new LocaleMiddleware($translator);

            $requestEn = (new ServerRequest('GET', '/', ['Accept-Language' => 'en']))
                ->withAttribute('test_id', 'en');
            $requestRu = (new ServerRequest('GET', '/', ['Accept-Language' => 'ru']))
                ->withAttribute('test_id', 'ru');

            $futureEn = async(static fn (): ResponseInterface => $middleware->process($requestEn, $handler));
            $futureRu = async(static fn (): ResponseInterface => $middleware->process($requestRu, $handler));

            $this->runLoop($loop);

            $responseEn = await($futureEn);
            $responseRu = await($futureRu);
            self::assertSame(200, $responseEn->getStatusCode());
            self::assertSame(200, $responseRu->getStatusCode());

            self::assertSame('en', $handler->records['en']['start_locale']);
            self::assertSame('Hello', $handler->records['en']['start_text']);
            self::assertSame('en', $handler->records['en']['after_locale']);
            self::assertSame('Hello', $handler->records['en']['after_text']);
            self::assertSame('Field name is required (en).', $handler->records['en']['validation']);
            self::assertSame('en', $handler->records['en']['expected']);
            self::assertFalse($handler->records['en']['scoped_same']);
            self::assertSame('en', $handler->records['en']['scoped_locale']);
            self::assertSame('Hello', $handler->records['en']['scoped_text']);

            self::assertSame('ru', $handler->records['ru']['start_locale']);
            self::assertSame('Привет', $handler->records['ru']['start_text']);
            self::assertSame('ru', $handler->records['ru']['after_locale']);
            self::assertSame('Привет', $handler->records['ru']['after_text']);
            self::assertSame('Поле name обязательно (ru).', $handler->records['ru']['validation']);
            self::assertSame('ru', $handler->records['ru']['expected']);
            self::assertFalse($handler->records['ru']['scoped_same']);
            self::assertSame('ru', $handler->records['ru']['scoped_locale']);
            self::assertSame('Привет', $handler->records['ru']['scoped_text']);

            self::assertSame('en', $translator->getBaseLocale());
            self::assertSame('en', $translator->getLocale());
            self::assertSame('Hello', $translator->translate('hello'));
        } finally {
            Loop::reset();
        }
    }

    #[Test]
    public function itCanDisableTranslatorRequestAttributeAndRejectsInvalidConfiguration(): void
    {
        $translator = $this->translator();
        $handler = $this->handler();
        $middleware = new LocaleMiddleware($translator, translatorAttribute: null);
        $middleware->process(new ServerRequest('GET', '/', ['Accept-Language' => 'ru']), $handler);
        self::assertNull($handler->request?->getAttribute('translator'));
        self::assertSame('ru', $handler->request?->getAttribute('locale'));
        self::assertSame('en', $translator->getBaseLocale());

        $factories = [
            static fn (): LocaleMiddleware => new LocaleMiddleware($translator, attribute: ''),
            static fn (): LocaleMiddleware => new LocaleMiddleware($translator, queryParameter: ''),
            static fn (): LocaleMiddleware => new LocaleMiddleware($translator, cookieName: ''),
            static fn (): LocaleMiddleware => new LocaleMiddleware($translator, translatorAttribute: ''),
        ];

        foreach ($factories as $factory) {
            try {
                $factory();
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
