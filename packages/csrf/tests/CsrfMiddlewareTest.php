<?php

declare(strict_types=1);

namespace Renesans\Csrf\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Csrf\CsrfException;
use Renesans\Csrf\CsrfMiddleware;
use Renesans\Csrf\CsrfOptions;
use Renesans\Csrf\CsrfToken;
use Renesans\Csrf\MissingSessionException;
use Renesans\Csrf\Tests\Support\RecordingHandler;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\Session\Session;

final class CsrfMiddlewareTest extends TestCase
{
    #[Test]
    public function itPassesSafeMethodsAndAttachesToken(): void
    {
        foreach (['GET', 'HEAD', 'OPTIONS', 'TRACE'] as $method) {
            $session = new Session('session-id');
            $request = (new ServerRequest($method, '/'))->withAttribute(Session::class, $session);
            $handler = new RecordingHandler(response: new Response(201, ['X-Test' => 'yes'], 'created'));
            $middleware = new CsrfMiddleware();

            $response = $middleware->process($request, $handler);

            self::assertSame(201, $response->getStatusCode());
            self::assertSame(['yes'], $response->getHeader('X-Test'));
            self::assertSame('created', (string) $response->getBody());
            self::assertNotNull($handler->request);
            self::assertSame($session->csrfToken(), CsrfMiddleware::tokenFromRequest($handler->request));
            self::assertInstanceOf(CsrfToken::class, $handler->request->getAttribute(CsrfToken::class));
        }
    }

    #[Test]
    public function itPassesSafeMethodsWithoutSession(): void
    {
        $handler = new RecordingHandler();
        $middleware = new CsrfMiddleware();

        $response = $middleware->process(new ServerRequest('GET', '/'), $handler);

        self::assertSame(200, $response->getStatusCode());
        self::assertNotNull($handler->request);
        self::assertNull(CsrfMiddleware::tokenFromRequest($handler->request));
    }

    #[Test]
    public function itAcceptsValidHeaderTokenCaseInsensitively(): void
    {
        $session = new Session('session-id');
        $token = $session->csrfToken();

        foreach (['X-CSRF-Token' => $token, 'x-csrf-token' => $token, 'X-CSRF-TOKEN' => $token] as $header => $value) {
            $request = (new ServerRequest('POST', '/submit', [$header => $value]))
                ->withAttribute(Session::class, $session);
            $handler = new RecordingHandler();
            $response = (new CsrfMiddleware())->process($request, $handler);

            self::assertSame(200, $response->getStatusCode());
            self::assertNotNull($handler->request);
            self::assertSame($token, CsrfMiddleware::tokenFromRequest($handler->request));
        }
    }

    #[Test]
    public function itAcceptsValidFormParsedBodyToken(): void
    {
        $session = new Session('session-id');
        $token = $session->csrfToken();
        $request = (new ServerRequest('POST', '/submit', ['Content-Type' => 'application/x-www-form-urlencoded']))
            ->withParsedBody(['_token' => $token])
            ->withAttribute(Session::class, $session);
        $handler = new RecordingHandler();

        $response = (new CsrfMiddleware())->process($request, $handler);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame($token, CsrfMiddleware::tokenFromRequest($handler->request ?? new ServerRequest('GET', '/')));
    }

    #[Test]
    public function itAcceptsValidFormRawBodyToken(): void
    {
        $session = new Session('session-id');
        $token = $session->csrfToken();
        $request = new ServerRequest(
            'POST',
            '/submit',
            ['Content-Type' => 'application/x-www-form-urlencoded; charset=UTF-8'],
            http_build_query(['name' => 'Alice', '_token' => $token]),
        );
        $request = $request->withAttribute(Session::class, $session);
        $handler = new RecordingHandler();

        $response = (new CsrfMiddleware())->process($request, $handler);

        self::assertSame(200, $response->getStatusCode());
    }

    #[Test]
    public function itAcceptsMultipartParsedBodyToken(): void
    {
        $session = new Session('session-id');
        $token = $session->csrfToken();
        $request = (new ServerRequest('PATCH', '/submit', ['Content-Type' => 'multipart/form-data; boundary=abc']))
            ->withParsedBody(['_token' => $token])
            ->withAttribute(Session::class, $session);

        $response = (new CsrfMiddleware())->process($request, new RecordingHandler());

        self::assertSame(200, $response->getStatusCode());
    }

    #[Test]
    public function itRejectsInvalidMultipartWithoutParsedBody(): void
    {
        $session = new Session('session-id');
        $token = $session->csrfToken();
        $request = new ServerRequest(
            'POST',
            '/submit',
            ['Content-Type' => 'multipart/form-data; boundary=abc'],
            "--abc\r\nContent-Disposition: form-data; name=\"_token\"\r\n\r\n{$token}\r\n--abc--\r\n",
        );
        $request = $request->withAttribute(Session::class, $session);

        $response = (new CsrfMiddleware())->process($request, new RecordingHandler());

        self::assertSame(403, $response->getStatusCode());
    }

    #[Test]
    public function itPrefersHeaderOverBody(): void
    {
        $session = new Session('session-id');
        $token = $session->csrfToken();

        $wrongHeader = (new ServerRequest('POST', '/submit', [
            'Content-Type' => 'application/x-www-form-urlencoded',
            'X-CSRF-Token' => 'wrong',
        ]))->withParsedBody(['_token' => $token])->withAttribute(Session::class, $session);

        self::assertSame(403, (new CsrfMiddleware())->process($wrongHeader, new RecordingHandler())->getStatusCode());

        $validHeaderWrongField = (new ServerRequest('POST', '/submit', [
            'Content-Type' => 'application/x-www-form-urlencoded',
            'X-CSRF-Token' => $token,
        ]))->withParsedBody(['_token' => 'wrong'])->withAttribute(Session::class, $session);

        self::assertSame(200, (new CsrfMiddleware())->process($validHeaderWrongField, new RecordingHandler())->getStatusCode());

        $emptyHeaderValidField = (new ServerRequest('POST', '/submit', [
            'Content-Type' => 'application/x-www-form-urlencoded',
            'X-CSRF-Token' => '',
        ]))->withParsedBody(['_token' => $token])->withAttribute(Session::class, $session);

        self::assertSame(403, (new CsrfMiddleware())->process($emptyHeaderValidField, new RecordingHandler())->getStatusCode());
    }

    #[Test]
    public function itRejectsInvalidMissingAndEmptyTokens(): void
    {
        $session = new Session('session-id');
        $session->csrfToken();
        $middleware = new CsrfMiddleware();

        $cases = [
            new ServerRequest('POST', '/submit'),
            new ServerRequest('POST', '/submit', ['X-CSRF-Token' => 'wrong']),
            new ServerRequest('POST', '/submit', ['X-CSRF-Token' => '']),
            (new ServerRequest('POST', '/submit', ['Content-Type' => 'application/x-www-form-urlencoded']))
                ->withParsedBody(['_token' => '']),
            (new ServerRequest('POST', '/submit', ['Content-Type' => 'application/x-www-form-urlencoded']))
                ->withParsedBody(['other' => 'value']),
            (new ServerRequest('POST', '/submit', ['Content-Type' => 'application/x-www-form-urlencoded'])),
            [new ServerRequest('POST', '/submit', ['Content-Type' => 'application/x-www-form-urlencoded']), '_token=wrong'],
        ];

        foreach ($cases as $case) {
            if (is_array($case)) {
                [$request, $body] = $case;
                $request = $request->withBody(new \Renesans\Http\Message\Stream($body));
            } else {
                $request = $case;
            }

            $request = $request->withAttribute(Session::class, $session);
            $response = $middleware->process($request, new RecordingHandler());

            self::assertSame(403, $response->getStatusCode());
            self::assertSame('Invalid CSRF token', (string) $response->getBody());
            self::assertSame(['text/plain; charset=utf-8'], $response->getHeader('Content-Type'));
        }
    }

    #[Test]
    public function itRejectsMultipleTokenValues(): void
    {
        $session = new Session('session-id');
        $token = $session->csrfToken();
        $middleware = new CsrfMiddleware();

        $multipleHeaders = (new ServerRequest('POST', '/submit', [
            'X-CSRF-Token' => [$token, $token],
        ]))->withAttribute(Session::class, $session);

        self::assertSame(403, $middleware->process($multipleHeaders, new RecordingHandler())->getStatusCode());

        $multipleFields = (new ServerRequest('POST', '/submit', [
            'Content-Type' => 'application/x-www-form-urlencoded',
        ]))->withParsedBody(['_token' => [$token, $token]])->withAttribute(Session::class, $session);

        self::assertSame(403, $middleware->process($multipleFields, new RecordingHandler())->getStatusCode());

        $nonStringField = (new ServerRequest('POST', '/submit', [
            'Content-Type' => 'application/x-www-form-urlencoded',
        ]))->withParsedBody(['_token' => 123])->withAttribute(Session::class, $session);

        self::assertSame(403, $middleware->process($nonStringField, new RecordingHandler())->getStatusCode());
    }

    #[Test]
    public function itRejectsQueryTokenAndWrongContentTypes(): void
    {
        $session = new Session('session-id');
        $token = $session->csrfToken();
        $middleware = new CsrfMiddleware();

        $query = (new ServerRequest('POST', '/submit?_token=' . $token))->withAttribute(Session::class, $session);
        self::assertSame(403, $middleware->process($query, new RecordingHandler())->getStatusCode());

        $jsonParsed = (new ServerRequest('POST', '/submit', ['Content-Type' => 'application/json']))
            ->withParsedBody(['_token' => $token])
            ->withAttribute(Session::class, $session);
        self::assertSame(403, $middleware->process($jsonParsed, new RecordingHandler())->getStatusCode());

        $jsonRaw = (new ServerRequest(
            'POST',
            '/submit',
            ['Content-Type' => 'application/json'],
            json_encode(['_token' => $token], JSON_THROW_ON_ERROR),
        ))->withAttribute(Session::class, $session);
        self::assertSame(403, $middleware->process($jsonRaw, new RecordingHandler())->getStatusCode());

        $textRaw = (new ServerRequest(
            'POST',
            '/submit',
            ['Content-Type' => 'text/plain'],
            '_token=' . $token,
        ))->withAttribute(Session::class, $session);
        self::assertSame(403, $middleware->process($textRaw, new RecordingHandler())->getStatusCode());
    }

    #[Test]
    public function itAcceptsJsonTokenWhenEnabled(): void
    {
        $session = new Session('session-id');
        $token = $session->csrfToken();
        $middleware = new CsrfMiddleware(new CsrfOptions(acceptJsonToken: true));

        $jsonParsed = (new ServerRequest('POST', '/submit', ['Content-Type' => 'application/json; charset=utf-8']))
            ->withParsedBody(['_token' => $token])
            ->withAttribute(Session::class, $session);
        self::assertSame(200, $middleware->process($jsonParsed, new RecordingHandler())->getStatusCode());

        $jsonObject = (new ServerRequest('POST', '/submit', ['Content-Type' => 'application/problem+json']))
            ->withParsedBody((object) ['_token' => $token])
            ->withAttribute(Session::class, $session);
        self::assertSame(200, $middleware->process($jsonObject, new RecordingHandler())->getStatusCode());

        $jsonRaw = (new ServerRequest(
            'POST',
            '/submit',
            ['Content-Type' => 'application/json'],
            json_encode(['_token' => $token], JSON_THROW_ON_ERROR),
        ))->withAttribute(Session::class, $session);
        self::assertSame(200, $middleware->process($jsonRaw, new RecordingHandler())->getStatusCode());

        $invalidJson = (new ServerRequest('POST', '/submit', ['Content-Type' => 'application/json'], '{'))
            ->withAttribute(Session::class, $session);
        self::assertSame(403, $middleware->process($invalidJson, new RecordingHandler())->getStatusCode());
    }

    #[Test]
    public function itRejectsProtectedRequestWithoutSession(): void
    {
        $middleware = new CsrfMiddleware();
        $response = $middleware->process(new ServerRequest('POST', '/submit'), new RecordingHandler());

        self::assertSame(403, $response->getStatusCode());
    }

    #[Test]
    public function itSkipsExactPrefixAndGlobPaths(): void
    {
        $middleware = new CsrfMiddleware(new CsrfOptions(exceptPaths: ['/webhook', '/api/*', '/hooks/*/events']));

        $paths = [
            '/webhook' => true,
            '/webhook/extra' => false,
            '/api/' => true,
            '/api/orders' => true,
            '/api/orders/1' => true,
            '/api' => false,
            '/apiary' => false,
            '/hooks/github/events' => true,
            '/hooks/github/events/all' => false,
        ];

        foreach ($paths as $path => $expected) {
            $request = (new ServerRequest('POST', $path))
                ->withAttribute(Session::class, new Session('session-id'));
            $response = $middleware->process($request, new RecordingHandler());

            self::assertSame($expected ? 200 : 403, $response->getStatusCode(), $path);
        }
    }

    #[Test]
    public function itSkipsWhenCallableReturnsTrue(): void
    {
        $options = new CsrfOptions(skipWhen: static fn (ServerRequestInterface $request): bool => $request->getHeaderLine('X-Internal') === '1');
        $middleware = new CsrfMiddleware($options);
        $session = new Session('session-id');

        $skipped = (new ServerRequest('DELETE', '/resource', ['X-Internal' => '1']))
            ->withAttribute(Session::class, $session);
        self::assertSame(200, $middleware->process($skipped, new RecordingHandler())->getStatusCode());

        $checked = (new ServerRequest('DELETE', '/resource'))->withAttribute(Session::class, $session);
        self::assertSame(403, $middleware->process($checked, new RecordingHandler())->getStatusCode());
    }

    #[Test]
    public function itUsesCustomFailureHandlerWithReason(): void
    {
        $captured = null;
        $handler = static function (ServerRequestInterface $request, ?string $token, string $reason) use (&$captured): ResponseInterface {
            $captured = [$request->getMethod(), $token, $reason];

            return new Response(422, ['Content-Type' => 'application/json'], '{"error":"csrf"}');
        };
        $middleware = new CsrfMiddleware(new CsrfOptions(), \Closure::fromCallable($handler));
        $session = new Session('session-id');

        $response = $middleware->process(
            (new ServerRequest('POST', '/submit', ['X-CSRF-Token' => 'bad']))
                ->withAttribute(Session::class, $session),
            new RecordingHandler(),
        );

        self::assertSame(422, $response->getStatusCode());
        self::assertSame('{"error":"csrf"}', (string) $response->getBody());
        self::assertSame(['POST', 'bad', CsrfMiddleware::REASON_INVALID_TOKEN], $captured);

        $missingToken = $middleware->process(
            (new ServerRequest('POST', '/submit'))->withAttribute(Session::class, $session),
            new RecordingHandler(),
        );
        self::assertSame(422, $missingToken->getStatusCode());
        self::assertSame(['POST', null, CsrfMiddleware::REASON_MISSING_TOKEN], $captured);

        $ambiguous = $middleware->process(
            (new ServerRequest('POST', '/submit', ['X-CSRF-Token' => ['a', 'b']]))
                ->withAttribute(Session::class, $session),
            new RecordingHandler(),
        );
        self::assertSame(422, $ambiguous->getStatusCode());
        self::assertSame(['POST', null, CsrfMiddleware::REASON_AMBIGUOUS_TOKEN], $captured);

        $noSession = $middleware->process(new ServerRequest('POST', '/submit'), new RecordingHandler());
        self::assertSame(422, $noSession->getStatusCode());
        self::assertSame(['POST', null, CsrfMiddleware::REASON_MISSING_SESSION], $captured);
    }

    #[Test]
    public function itThrowsWhenFailureHandlerReturnsNonResponse(): void
    {
        $middleware = new CsrfMiddleware(
            new CsrfOptions(),
            static fn (): string => 'invalid',
        );

        $this->expectException(CsrfException::class);
        $middleware->process(new ServerRequest('POST', '/submit'), new RecordingHandler());
    }

    #[Test]
    public function itDoesNotRotateTokenOnFailure(): void
    {
        $session = new Session('session-id');
        $token = $session->csrfToken();
        $request = (new ServerRequest('POST', '/submit', ['X-CSRF-Token' => 'bad']))
            ->withAttribute(Session::class, $session);

        (new CsrfMiddleware())->process($request, new RecordingHandler());

        self::assertSame($token, $session->csrfToken());
        self::assertTrue($session->validateCsrfToken($token));
    }

    #[Test]
    public function itSupportsCustomProtectedMethodsAndFailureOptions(): void
    {
        $middleware = new CsrfMiddleware(new CsrfOptions(
            protectedMethods: ['POST'],
            failureStatusCode: 400,
            failureMessage: 'CSRF check failed',
        ));

        self::assertSame(200, $middleware->process(new ServerRequest('PUT', '/submit'), new RecordingHandler())->getStatusCode());

        $failed = $middleware->process(new ServerRequest('POST', '/submit'), new RecordingHandler());
        self::assertSame(400, $failed->getStatusCode());
        self::assertSame('CSRF check failed', (string) $failed->getBody());
    }

    #[Test]
    public function itBuildsEscapedHiddenInput(): void
    {
        $session = new Session('session-id');
        $token = $session->csrfToken();

        $input = CsrfMiddleware::hiddenInput($session);

        self::assertSame('<input type="hidden" name="_token" value="' . $token . '">', $input);

        $custom = CsrfMiddleware::hiddenInput($session, 'csrf"<x>');
        self::assertStringContainsString('name="csrf&quot;&lt;x&gt;"', $custom);
    }

    #[Test]
    public function itThrowsTokenForAndRotateWithoutSession(): void
    {
        $request = new ServerRequest('GET', '/');

        try {
            CsrfMiddleware::tokenFor($request);
            self::fail('Expected MissingSessionException');
        } catch (MissingSessionException) {
            self::addToAssertionCount(1);
        }

        try {
            CsrfMiddleware::rotate($request);
            self::fail('Expected MissingSessionException');
        } catch (MissingSessionException) {
            self::addToAssertionCount(1);
        }
    }

    #[Test]
    public function itRotatesTokenForRequest(): void
    {
        $session = new Session('session-id');
        $token = $session->csrfToken();
        $request = (new ServerRequest('POST', '/login'))->withAttribute(Session::class, $session);

        $newToken = CsrfMiddleware::rotate($request);

        self::assertNotSame($token, $newToken);
        self::assertFalse($session->validateCsrfToken($token));
        self::assertTrue($session->validateCsrfToken($newToken));

        $oldRequest = (new ServerRequest('POST', '/login', ['X-CSRF-Token' => $token]))
            ->withAttribute(Session::class, $session);
        self::assertSame(403, (new CsrfMiddleware())->process($oldRequest, new RecordingHandler())->getStatusCode());

        $newRequest = (new ServerRequest('POST', '/login', ['X-CSRF-Token' => $newToken]))
            ->withAttribute(Session::class, $session);
        self::assertSame(200, (new CsrfMiddleware())->process($newRequest, new RecordingHandler())->getStatusCode());
    }

    #[Test]
    public function itPreservesResponseFromHandler(): void
    {
        $session = new Session('session-id');
        $session->csrfToken();
        $handler = new RecordingHandler(response: new Response(204, ['X-Request-Id' => 'abc'], ''));
        $request = (new ServerRequest('DELETE', '/items/1', ['X-CSRF-Token' => $session->csrfToken()]))
            ->withAttribute(Session::class, $session);

        $response = (new CsrfMiddleware())->process($request, $handler);

        self::assertSame(204, $response->getStatusCode());
        self::assertSame(['abc'], $response->getHeader('X-Request-Id'));
    }

    #[Test]
    public function itDoesNotReadBodyWhenParsedBodyArrayIsAvailable(): void
    {
        $session = new Session('session-id');
        $token = $session->csrfToken();
        $body = new \Renesans\Http\Message\Stream('ignored=1');
        $body->seek(3);
        $request = (new ServerRequest('POST', '/submit', ['Content-Type' => 'application/x-www-form-urlencoded']))
            ->withBody($body)
            ->withParsedBody(['_token' => $token])
            ->withAttribute(Session::class, $session);

        $response = (new CsrfMiddleware())->process($request, new RecordingHandler());

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(3, $body->tell());
    }

    #[Test]
    public function itRewindsRawFormBodyBeforeParsingAndRestoresPosition(): void
    {
        $session = new Session('session-id');
        $token = $session->csrfToken();
        $body = new \Renesans\Http\Message\Stream(http_build_query(['_token' => $token]));
        $body->seek(0, SEEK_END);
        $end = $body->tell();
        $request = (new ServerRequest('POST', '/submit', ['Content-Type' => 'application/x-www-form-urlencoded']))
            ->withBody($body)
            ->withAttribute(Session::class, $session);

        $response = (new CsrfMiddleware())->process($request, new RecordingHandler());

        self::assertSame(200, $response->getStatusCode());
        self::assertSame($end, $body->tell());

        $body2 = new \Renesans\Http\Message\Stream(http_build_query(['_token' => $token]));
        $request2 = (new ServerRequest('POST', '/submit', ['Content-Type' => 'application/x-www-form-urlencoded']))
            ->withBody($body2)
            ->withAttribute(Session::class, $session);

        self::assertSame(200, (new CsrfMiddleware())->process($request2, new RecordingHandler())->getStatusCode());
        self::assertSame(0, $body2->tell());
    }

    #[Test]
    public function itNormalizesPathsBeforeMatchingExceptions(): void
    {
        $middleware = new CsrfMiddleware(new CsrfOptions(exceptPaths: ['/webhook', '/api/*']));
        $session = new Session('session-id');

        $skipped = [
            '/api/orders',
            '/api/./orders',
            '/api//orders',
            '/api%2Forders',
        ];

        foreach ($skipped as $path) {
            $request = (new ServerRequest('POST', $path))->withAttribute(Session::class, $session);
            self::assertSame(200, $middleware->process($request, new RecordingHandler())->getStatusCode(), $path);
        }

        $protected = [
            '/api/%2e%2e/admin',
            '/api/orders/../../admin',
            '/api/%2E%2E/admin',
            '/webhook/../submit',
            '/%77ebhook/extra',
        ];

        foreach ($protected as $path) {
            $request = (new ServerRequest('POST', $path))->withAttribute(Session::class, $session);
            self::assertSame(403, $middleware->process($request, new RecordingHandler())->getStatusCode(), $path);
        }

        $encodedWebhook = (new ServerRequest('POST', '/%77ebhook'))->withAttribute(Session::class, $session);
        self::assertSame(200, $middleware->process($encodedWebhook, new RecordingHandler())->getStatusCode());
    }

    #[Test]
    public function itRejectsParsedBodyWithUnsupportedContentType(): void
    {
        $session = new Session('session-id');
        $token = $session->csrfToken();
        $request = (new ServerRequest('POST', '/submit', ['Content-Type' => 'text/plain']))
            ->withParsedBody(['_token' => $token])
            ->withAttribute(Session::class, $session);

        $response = (new CsrfMiddleware())->process($request, new RecordingHandler());

        self::assertSame(403, $response->getStatusCode());
    }

    #[Test]
    public function itAcceptsJsonTokenFromRawBodyAtNonZeroPositionAndRejectsNonStringValues(): void
    {
        $session = new Session('session-id');
        $token = $session->csrfToken();
        $middleware = new CsrfMiddleware(new CsrfOptions(acceptJsonToken: true));

        $rawBody = new \Renesans\Http\Message\Stream(json_encode(['_token' => $token], JSON_THROW_ON_ERROR));
        $rawBody->seek(5);
        $raw = (new ServerRequest('POST', '/submit', ['Content-Type' => 'application/json']))
            ->withBody($rawBody)
            ->withAttribute(Session::class, $session);
        self::assertSame(200, $middleware->process($raw, new RecordingHandler())->getStatusCode());

        $nonStringObject = (new ServerRequest('POST', '/submit', ['Content-Type' => 'application/problem+json']))
            ->withParsedBody((object) ['_token' => [$token]])
            ->withAttribute(Session::class, $session);
        self::assertSame(403, $middleware->process($nonStringObject, new RecordingHandler())->getStatusCode());

        $nonStringRaw = (new ServerRequest(
            'POST',
            '/submit',
            ['Content-Type' => 'application/json'],
            json_encode(['_token' => 123], JSON_THROW_ON_ERROR),
        ))->withAttribute(Session::class, $session);
        self::assertSame(403, $middleware->process($nonStringRaw, new RecordingHandler())->getStatusCode());
    }

    #[Test]
    public function itDistinguishesSingleHeaderWithCommaFromMultipleHeaders(): void
    {
        $session = new Session('session-id');
        $session->csrfToken();
        $captured = null;
        $middleware = new CsrfMiddleware(
            new CsrfOptions(),
            static function (ServerRequestInterface $request, ?string $token, string $reason) use (&$captured): ResponseInterface {
                $captured = [$token, $reason];

                return new Response(422);
            },
        );

        $single = (new ServerRequest('POST', '/submit', ['X-CSRF-Token' => 'a, b']))
            ->withAttribute(Session::class, $session);
        $middleware->process($single, new RecordingHandler());
        self::assertSame(['a, b', CsrfMiddleware::REASON_INVALID_TOKEN], $captured);

        $multiple = (new ServerRequest('POST', '/submit', ['X-CSRF-Token' => ['a', 'b']]))
            ->withAttribute(Session::class, $session);
        $middleware->process($multiple, new RecordingHandler());
        self::assertSame([null, CsrfMiddleware::REASON_AMBIGUOUS_TOKEN], $captured);
    }

    #[Test]
    public function itSupportsWildcardExceptPathAndSkipsPathWorkWhenUnconfigured(): void
    {
        $session = new Session('session-id');
        $middleware = new CsrfMiddleware(new CsrfOptions(exceptPaths: ['*']));

        $request = (new ServerRequest('POST', '/anything/at/all'))
            ->withAttribute(Session::class, $session);
        self::assertSame(200, $middleware->process($request, new RecordingHandler())->getStatusCode());

        $plain = new CsrfMiddleware(new CsrfOptions());
        self::assertSame(403, $plain->process($request, new RecordingHandler())->getStatusCode());
    }

    #[Test]
    public function itEscapesSpecialCharactersInHiddenInputToken(): void
    {
        $session = new Session('session-id', csrfToken: 'a&"<b>\'c');

        $input = CsrfMiddleware::hiddenInput($session, 'csrf_token');

        self::assertSame(
            '<input type="hidden" name="csrf_token" value="a&amp;&quot;&lt;b&gt;&#039;c">',
            $input,
        );
    }

    #[Test]
    public function itUsesRotatedTokenInHiddenInputAndRejectsPreviousOne(): void
    {
        $session = new Session('session-id');
        $oldToken = $session->csrfToken();
        $request = (new ServerRequest('POST', '/login'))->withAttribute(Session::class, $session);

        $newToken = CsrfMiddleware::rotate($request);

        self::assertStringContainsString('value="' . $newToken . '"', CsrfMiddleware::hiddenInput($request));
        self::assertStringNotContainsString($oldToken, CsrfMiddleware::hiddenInput($request));
        self::assertSame(403, (new CsrfMiddleware())->process(
            (new ServerRequest('POST', '/login', ['X-CSRF-Token' => $oldToken]))->withAttribute(Session::class, $session),
            new RecordingHandler(),
        )->getStatusCode());
        self::assertSame(200, (new CsrfMiddleware())->process(
            (new ServerRequest('POST', '/login', ['X-CSRF-Token' => $newToken]))->withAttribute(Session::class, $session),
            new RecordingHandler(),
        )->getStatusCode());
    }
}
