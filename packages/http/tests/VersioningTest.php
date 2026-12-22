<?php

declare(strict_types=1);

namespace Renesans\Http\Tests;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\Http\MiddlewareDispatcher;
use Renesans\Http\Versioning\ApiDeprecation;
use Renesans\Http\Versioning\ApiVersion;
use Renesans\Http\Versioning\ApiVersionMiddleware;
use Renesans\Http\Versioning\ApiVersionMiddlewareOptions;
use Renesans\Http\Versioning\ApiVersionResolver;
use Renesans\Http\Versioning\ApiVersionResolverInterface;
use Psr\Http\Server\MiddlewareInterface;
use Renesans\Http\Versioning\ApiVersionResolution;
use Renesans\Http\Versioning\ApiVersionSource;
use Renesans\Http\Versioning\DeprecationHeaders;
use Renesans\Http\Versioning\DeprecationMiddleware;

final class VersioningTest extends TestCase
{
    /**
     * @param callable(ServerRequestInterface): ResponseInterface $handler
     */
    private function dispatch(ServerRequestInterface $request, callable $handler, MiddlewareInterface $middleware): ResponseInterface
    {
        return (new MiddlewareDispatcher($handler))->withMiddleware($middleware)->handle($request);
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(ResponseInterface $response): array
    {
        $decoded = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    #[Test]
    public function apiVersionParsesSerializesAndCompares(): void
    {
        $one = ApiVersion::parse('1');
        self::assertSame(1, $one->major);
        self::assertSame(0, $one->minor);
        self::assertSame(0, $one->patch);
        self::assertSame('1.0.0', (string) $one);
        self::assertSame('1.0.0', $one->toString());
        self::assertSame('1', $one->toShortString());

        self::assertSame('2.3.0', (string) ApiVersion::parse('v2.3'));
        self::assertSame('2.3.4', (string) ApiVersion::parse('2.3.4'));
        self::assertSame('2.3.4', ApiVersion::parse(' 2.3.4 ')->toString());

        self::assertNull(ApiVersion::tryParse('not-a-version'));
        self::assertSame(
            0,
            ApiVersion::parse('1')->compareTo(ApiVersion::parse('1.0.0')),
        );
        self::assertSame(1, ApiVersion::parse('2.0.0')->compareTo(ApiVersion::parse('1.9.9')));
        self::assertSame(-1, ApiVersion::parse('1.2.0')->compareTo(ApiVersion::parse('1.2.1')));
        self::assertTrue(ApiVersion::parse('1.2')->equals(new ApiVersion(1, 2, 0)));
        self::assertTrue(ApiVersion::parse('2')->isGreaterThan(ApiVersion::parse('1')));
        self::assertTrue(ApiVersion::parse('2')->isAtLeast(ApiVersion::parse('2.0.0')));
        self::assertTrue(ApiVersion::parse('1')->isLessThan(ApiVersion::parse('1.0.1')));
        self::assertSame('"1.2.3"', json_encode(ApiVersion::parse('1.2.3'), JSON_THROW_ON_ERROR));

        foreach (['', 'abc', '1.2.3.4', '-1', '1..2', '1.x'] as $invalid) {
            try {
                ApiVersion::parse($invalid);
                self::fail('Expected invalid version to throw: ' . $invalid);
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }

        $this->expectException(InvalidArgumentException::class);
        new ApiVersion(-1);
    }

    #[Test]
    public function resolverReadsHeaderAcceptAndPathWithConfigurablePriority(): void
    {
        $resolver = new ApiVersionResolver();

        $fromHeader = $resolver->resolve(new ServerRequest(
            'GET',
            'http://localhost/users',
            ['X-API-Version' => '1.2', 'Accept' => 'application/json;version=9'],
        ));
        self::assertSame(ApiVersionSource::Header, $fromHeader->source);
        self::assertSame('1.2.0', (string) $fromHeader->version);
        self::assertSame('1.2', $fromHeader->raw);

        $fromAccept = $resolver->resolve(new ServerRequest(
            'GET',
            'http://localhost/users',
            ['Accept' => 'text/html, application/json; version="2.1"'],
        ));
        self::assertSame(ApiVersionSource::Accept, $fromAccept->source);
        self::assertSame('2.1.0', (string) $fromAccept->version);

        $fromPathApi = $resolver->resolve(new ServerRequest('GET', 'http://localhost/api/v3/users'));
        self::assertSame(ApiVersionSource::Path, $fromPathApi->source);
        self::assertSame('3.0.0', (string) $fromPathApi->version);

        $fromPathRoot = $resolver->resolve(new ServerRequest('GET', 'http://localhost/v2/users'));
        self::assertSame(ApiVersionSource::Path, $fromPathRoot->source);
        self::assertSame('2.0.0', (string) $fromPathRoot->version);

        $none = $resolver->resolve(new ServerRequest('GET', 'http://localhost/users'));
        self::assertNull($none->version);
        self::assertNull($none->error);

        $invalid = $resolver->resolve(new ServerRequest('GET', 'http://localhost/users', ['X-API-Version' => 'oops']));
        self::assertSame(ApiVersionSource::Header, $invalid->source);
        self::assertNotNull($invalid->error);
        self::assertFalse($invalid->isValid());
        self::assertSame('oops', $invalid->raw);

        $acceptOnly = new ApiVersionResolver(priority: [ApiVersionSource::Accept, ApiVersionSource::Header]);
        $preferred = $acceptOnly->resolve(new ServerRequest(
            'GET',
            'http://localhost/users',
            ['Accept' => 'application/json;version=2', 'X-API-Version' => '1'],
        ));
        self::assertSame(ApiVersionSource::Accept, $preferred->source);
        self::assertSame('2.0.0', (string) $preferred->version);

        $customPath = new ApiVersionResolver(
            priority: [ApiVersionSource::Path],
            pathPatterns: ['/api/version-{major}'],
        );
        $custom = $customPath->resolve(new ServerRequest('GET', 'http://localhost/api/version-4/items'));
        self::assertSame(ApiVersionSource::Path, $custom->source);
        self::assertSame('4.0.0', (string) $custom->version);

        $invalidHeaderDoesNotFallback = new ApiVersionResolver();
        $failed = $invalidHeaderDoesNotFallback->resolve(new ServerRequest(
            'GET',
            'http://localhost/v1/users',
            ['X-API-Version' => 'bad'],
        ));
        self::assertNotNull($failed->error);
        self::assertNull($failed->version);
    }

    #[Test]
    public function middlewareResolvesVersionAndAddsRequestAttributeAndResponseHeader(): void
    {
        $middleware = new ApiVersionMiddleware(new ApiVersionMiddlewareOptions(
            supported: ['1', '2.0.0'],
        ));

        $seenAttribute = null;
        $seenString = null;
        $seenSource = null;
        $response = $this->dispatch(
            new ServerRequest('GET', 'http://localhost/users', ['X-API-Version' => '1.0.0']),
            static function (ServerRequestInterface $request) use (&$seenAttribute, &$seenString, &$seenSource): ResponseInterface {
                $seenAttribute = $request->getAttribute('api_version');
                $seenString = $request->getAttribute('api_version_string');
                $seenSource = $request->getAttribute('api_version_source');

                return new Response(200, ['Content-Type' => 'application/json'], '{"ok":true}');
            },
            $middleware,
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('1.0.0', $response->getHeaderLine('X-API-Version'));
        self::assertInstanceOf(ApiVersion::class, $seenAttribute);
        self::assertSame('1.0.0', (string) $seenAttribute);
        self::assertSame('1.0.0', $seenString);
        self::assertSame('header', $seenSource);

        $fromPath = $this->dispatch(
            new ServerRequest('GET', 'http://localhost/v2/users'),
            static fn (): ResponseInterface => new Response(200),
            $middleware,
        );
        self::assertSame('2.0.0', $fromPath->getHeaderLine('X-API-Version'));
    }

    #[Test]
    public function unsupportedAndMalformedVersionsReturnProblemDetails(): void
    {
        $middleware = new ApiVersionMiddleware(new ApiVersionMiddlewareOptions(
            supported: ['1.0.0', '2.0.0'],
        ));
        $called = false;
        $handler = static function () use (&$called): ResponseInterface {
            $called = true;

            return new Response(200);
        };

        $unsupported = $this->dispatch(
            new ServerRequest('GET', 'http://localhost/users', ['X-API-Version' => '9.0.0']),
            $handler,
            $middleware,
        );
        self::assertFalse($called);
        self::assertSame(406, $unsupported->getStatusCode());
        self::assertSame('application/problem+json', $unsupported->getHeaderLine('Content-Type'));
        $payload = $this->decode($unsupported);
        self::assertSame(406, $payload['status']);
        self::assertStringContainsString('Unsupported API version "9.0.0"', (string) $payload['detail']);
        self::assertStringContainsString('1.0.0', (string) $payload['detail']);

        $malformed = $this->dispatch(
            new ServerRequest('GET', 'http://localhost/users', ['X-API-Version' => 'abc']),
            $handler,
            $middleware,
        );
        self::assertSame(400, $malformed->getStatusCode());
        self::assertSame('application/problem+json', $malformed->getHeaderLine('Content-Type'));
        self::assertStringContainsString('Invalid API version', (string) $this->decode($malformed)['detail']);

        $customStatus = new ApiVersionMiddleware(new ApiVersionMiddlewareOptions(
            supported: ['1'],
            unsupportedStatus: 400,
            invalidFormatStatus: 422,
        ));
        $customUnsupported = $this->dispatch(
            new ServerRequest('GET', 'http://localhost/users', ['X-API-Version' => '5']),
            $handler,
            $customStatus,
        );
        self::assertSame(400, $customUnsupported->getStatusCode());
        $customMalformed = $this->dispatch(
            new ServerRequest('GET', 'http://localhost/users', ['X-API-Version' => 'nope']),
            $handler,
            $customStatus,
        );
        self::assertSame(422, $customMalformed->getStatusCode());
    }

    #[Test]
    public function deprecatedVersionEmitsDeprecationSunsetLinkAndWarningHeaders(): void
    {
        $middleware = new ApiVersionMiddleware(new ApiVersionMiddlewareOptions(
            supported: ['1', '2'],
            deprecated: [
                '1.0.0' => [
                    'sunset' => '2027-12-31',
                    'link' => 'https://api.example.com/deprecations/v1',
                    'since' => '2026-01-01',
                ],
            ],
        ));

        $response = $this->dispatch(
            new ServerRequest('GET', 'http://localhost/v1/users'),
            static fn (): ResponseInterface => new Response(200, ['Content-Type' => 'text/plain'], 'ok'),
            $middleware,
        );

        $expectedSunset = (new DateTimeImmutable('2027-12-31', new DateTimeZone('UTC')))
            ->format('D, d M Y H:i:s \G\M\T');

        self::assertSame('1.0.0', $response->getHeaderLine('X-API-Version'));
        self::assertSame('true', $response->getHeaderLine('Deprecation'));
        self::assertSame($expectedSunset, $response->getHeaderLine('Sunset'));
        self::assertSame(
            '<https://api.example.com/deprecations/v1>; rel="deprecation"',
            $response->getHeaderLine('Link'),
        );
        self::assertSame(
            '299 - "API version 1.0.0 is deprecated"',
            $response->getHeaderLine('Warning'),
        );

        $stringConfig = new ApiVersionMiddleware(new ApiVersionMiddlewareOptions(
            supported: ['1', '2'],
            deprecated: ['1.0.0' => '2027-12-31'],
        ));
        $stringResponse = $this->dispatch(
            new ServerRequest('GET', 'http://localhost/users', ['X-API-Version' => '1']),
            static fn (): ResponseInterface => new Response(200),
            $stringConfig,
        );
        self::assertSame($expectedSunset, $stringResponse->getHeaderLine('Sunset'));
        self::assertSame('true', $stringResponse->getHeaderLine('Deprecation'));
        self::assertFalse($stringResponse->hasHeader('Link'));
    }

    #[Test]
    public function requestsWithoutVersionAreTransparentUnlessDefaultVersionConfigured(): void
    {
        $middleware = new ApiVersionMiddleware(new ApiVersionMiddlewareOptions(supported: ['1', '2']));
        $seen = 'not-called';
        $response = $this->dispatch(
            new ServerRequest('GET', 'http://localhost/users'),
            static function (ServerRequestInterface $request) use (&$seen): ResponseInterface {
                $seen = $request->getAttribute('api_version', 'missing');

                return new Response(200);
            },
            $middleware,
        );
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('missing', $seen);
        self::assertFalse($response->hasHeader('X-API-Version'));

        $withDefault = new ApiVersionMiddleware(new ApiVersionMiddlewareOptions(
            supported: ['1', '2'],
            defaultVersion: '2',
            deprecated: ['2.0.0' => ['sunset' => '2027-01-01']],
        ));
        $defaultSeen = null;
        $defaultSource = null;
        $defaultResponse = $this->dispatch(
            new ServerRequest('GET', 'http://localhost/users'),
            static function (ServerRequestInterface $request) use (&$defaultSeen, &$defaultSource): ResponseInterface {
                $defaultSeen = $request->getAttribute('api_version');
                $defaultSource = $request->getAttribute('api_version_source');

                return new Response(200);
            },
            $withDefault,
        );
        self::assertInstanceOf(ApiVersion::class, $defaultSeen);
        self::assertSame('2.0.0', (string) $defaultSeen);
        self::assertSame('default', $defaultSource);
        self::assertSame('2.0.0', $defaultResponse->getHeaderLine('X-API-Version'));
        self::assertSame('true', $defaultResponse->getHeaderLine('Deprecation'));

        $disabled = new ApiVersionMiddleware(new ApiVersionMiddlewareOptions(
            supported: ['2'],
            enabled: false,
        ));
        $disabledResponse = $this->dispatch(
            new ServerRequest('GET', 'http://localhost/v1/users', ['X-API-Version' => 'bad']),
            static fn (): ResponseInterface => new Response(200),
            $disabled,
        );
        self::assertSame(200, $disabledResponse->getStatusCode());
        self::assertFalse($disabledResponse->hasHeader('X-API-Version'));
    }

    #[Test]
    public function callableResolverAndArrayOptionsAreSupported(): void
    {
        $fromCallable = new ApiVersionMiddleware(
            ['supported' => ['2'], 'default_version' => '2'],
            static function (ServerRequestInterface $request): string|null {
                $header = $request->getHeaderLine('X-Custom-Version');

                return $header === '' ? null : $header;
            },
        );

        $response = $this->dispatch(
            new ServerRequest('GET', 'http://localhost/users', ['X-Custom-Version' => '2']),
            static function (ServerRequestInterface $request): ResponseInterface {
                $version = $request->getAttribute('api_version');

                return new Response(200, ['X-Seen' => $version instanceof ApiVersion ? (string) $version : 'none']);
            },
            $fromCallable,
        );
        self::assertSame('2.0.0', $response->getHeaderLine('X-API-Version'));
        self::assertSame('2.0.0', $response->getHeaderLine('X-Seen'));

        $invalidFromCallable = $this->dispatch(
            new ServerRequest('GET', 'http://localhost/users', ['X-Custom-Version' => 'nope']),
            static fn (): ResponseInterface => new Response(200),
            $fromCallable,
        );
        self::assertSame(400, $invalidFromCallable->getStatusCode());

        $interfaceResolver = new class () implements ApiVersionResolverInterface {
            public function resolve(ServerRequestInterface $request): ApiVersionResolution
            {
                return ApiVersionResolution::found(new ApiVersion(2, 1, 0), ApiVersionSource::Resolver, '2.1');
            }
        };
        $fromInterface = new ApiVersionMiddleware(
            new ApiVersionMiddlewareOptions(supported: ['2.1.0']),
            $interfaceResolver,
        );
        $interfaceResponse = $this->dispatch(
            new ServerRequest('GET', 'http://localhost/users'),
            static fn (): ResponseInterface => new Response(200),
            $fromInterface,
        );
        self::assertSame('2.1.0', $interfaceResponse->getHeaderLine('X-API-Version'));
    }

    #[Test]
    public function deprecationMiddlewareTargetsPathsMethodsAndPredicate(): void
    {
        $deprecation = new ApiDeprecation(
            sunset: '2027-06-30',
            link: 'https://api.example.com/deprecations/legacy',
            warning: null,
        );
        $middleware = new DeprecationMiddleware(
            $deprecation,
            paths: ['/old/*', '/legacy'],
            methods: ['GET', 'POST'],
            predicate: static function (ServerRequestInterface $request): bool {
                return $request->getAttribute('route_name') !== 'skip-deprecation';
            },
            subject: 'Legacy endpoint',
        );

        $matching = $this->dispatch(
            new ServerRequest('GET', 'http://localhost/old/users/42'),
            static fn (): ResponseInterface => new Response(200, ['Content-Type' => 'text/plain'], 'ok'),
            $middleware,
        );
        $expectedSunset = (new DateTimeImmutable('2027-06-30', new DateTimeZone('UTC')))
            ->format('D, d M Y H:i:s \G\M\T');
        self::assertSame('true', $matching->getHeaderLine('Deprecation'));
        self::assertSame($expectedSunset, $matching->getHeaderLine('Sunset'));
        self::assertSame('<https://api.example.com/deprecations/legacy>; rel="deprecation"', $matching->getHeaderLine('Link'));
        self::assertSame('299 - "Legacy endpoint is deprecated"', $matching->getHeaderLine('Warning'));
        self::assertSame('ok', (string) $matching->getBody());

        $wrongMethod = $this->dispatch(
            new ServerRequest('DELETE', 'http://localhost/old/users/42'),
            static fn (): ResponseInterface => new Response(200),
            $middleware,
        );
        self::assertFalse($wrongMethod->hasHeader('Deprecation'));

        $otherPath = $this->dispatch(
            new ServerRequest('GET', 'http://localhost/new/users'),
            static fn (): ResponseInterface => new Response(200),
            $middleware,
        );
        self::assertFalse($otherPath->hasHeader('Deprecation'));

        $predicateFalse = $this->dispatch(
            (new ServerRequest('GET', 'http://localhost/legacy'))->withAttribute('route_name', 'skip-deprecation'),
            static fn (): ResponseInterface => new Response(200),
            $middleware,
        );
        self::assertFalse($predicateFalse->hasHeader('Deprecation'));

        $fromArray = new DeprecationMiddleware(
            ['sunset' => '2027-06-30', 'link' => 'https://api.example.com/deprecations/legacy'],
            paths: ['/legacy'],
        );
        $arrayResponse = $this->dispatch(
            new ServerRequest('GET', 'http://localhost/legacy'),
            static fn (): ResponseInterface => new Response(200),
            $fromArray,
        );
        self::assertSame('true', $arrayResponse->getHeaderLine('Deprecation'));
    }

    #[Test]
    public function deprecationHeaderHelpersApplyDirectlyToResponses(): void
    {
        $deprecation = new ApiDeprecation(
            sunset: 'Sat, 31 Dec 2027 23:59:59 GMT',
            link: 'https://api.example.com/sunset',
            warning: 'Use v2 "instead"',
        );

        $headers = $deprecation->headers();
        self::assertSame('true', $headers['Deprecation']);
        self::assertSame('Sat, 31 Dec 2027 23:59:59 GMT', $headers['Sunset']);
        self::assertSame('<https://api.example.com/sunset>; rel="deprecation"', $headers['Link']);
        self::assertSame('299 - "Use v2 instead"', $headers['Warning']);

        $response = new Response(200, ['Content-Type' => 'application/json'], '{}');
        $applied = DeprecationHeaders::apply($response, $deprecation, 'GET /users');
        self::assertSame('true', $applied->getHeaderLine('Deprecation'));
        self::assertSame('299 - "Use v2 instead"', $applied->getHeaderLine('Warning'));

        $forVersion = DeprecationHeaders::forVersion(
            $response,
            '1.0.0',
            ['sunset' => '2027-12-31', 'link' => 'https://api.example.com/deprecations/v1'],
        );
        self::assertSame('299 - "API version 1.0.0 is deprecated"', $forVersion->getHeaderLine('Warning'));
        self::assertSame('true', $forVersion->getHeaderLine('Deprecation'));

        $this->expectException(InvalidArgumentException::class);
        new ApiDeprecation(sunset: 'not a date at all');
    }

    #[Test]
    public function optionsAndDeprecationValidateConfiguration(): void
    {
        try {
            new ApiVersionMiddlewareOptions(supported: ['bad-version']);
            self::fail('Expected invalid supported version to throw');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        try {
            new ApiVersionMiddlewareOptions(supported: ['1'], defaultVersion: '2');
            self::fail('Expected unlisted default version to throw');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        try {
            ApiDeprecation::fromArray(['unknown' => 'x']);
            self::fail('Expected unknown deprecation option to throw');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        try {
            new DeprecationMiddleware(new ApiDeprecation('2027-12-31'), paths: []);
            self::fail('Expected empty paths to throw');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        $options = ApiVersionMiddlewareOptions::fromArray([
            'supported' => ['1', '2.0.0'],
            'deprecated' => ['1.0.0' => ['sunset' => '2027-12-31']],
            'default_version' => '2',
            'unsupported_status' => 400,
            'invalid_format_status' => 422,
            'attribute_name' => 'ver',
            'response_header_name' => 'X-Ver',
            'enabled' => true,
            'add_header_to_responses' => false,
        ]);
        self::assertCount(2, $options->supported);
        self::assertTrue($options->isSupported(ApiVersion::parse('1')));
        self::assertTrue($options->isSupported(ApiVersion::parse('2')));
        self::assertFalse($options->isSupported(ApiVersion::parse('3')));
        self::assertNotNull($options->deprecationFor(ApiVersion::parse('1')));
        self::assertSame('2.0.0', (string) $options->defaultVersion);
        self::assertSame(400, $options->unsupportedStatus);
        self::assertSame(422, $options->invalidFormatStatus);
        self::assertSame('ver', $options->attributeName);
        self::assertSame('X-Ver', $options->responseHeaderName);
        self::assertFalse($options->addHeaderToResponses);
    }
}
