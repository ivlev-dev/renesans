<?php

declare(strict_types=1);

namespace Renesans\Translation\Middleware;

use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Translation\LocaleNegotiator;
use Renesans\Translation\Translator;

/**
 * PSR-15 middleware that negotiates the request locale.
 *
 * Priority: explicit query parameter, cookie, Accept-Language header.
 * The negotiated locale is scoped to the current request/coroutine and restored
 * after the handler finishes; it never mutates the shared Translator base locale.
 * Request attributes receive the negotiated locale and, optionally, a cloned
 * request-scoped Translator.
 */
final class LocaleMiddleware implements MiddlewareInterface
{
    private readonly LocaleNegotiator $negotiator;

    /**
     * @param string $attribute Request attribute name receiving the negotiated locale
     * @param string|null $queryParameter Optional query parameter carrying an explicit locale
     * @param string|null $cookieName Optional cookie carrying an explicit locale
     * @param string|null $translatorAttribute Request attribute receiving a request-scoped Translator clone, null to disable
     */
    public function __construct(
        private readonly Translator $translator,
        ?LocaleNegotiator $negotiator = null,
        private readonly ?string $defaultLocale = null,
        private readonly string $attribute = 'locale',
        private readonly ?string $queryParameter = null,
        private readonly ?string $cookieName = null,
        private readonly ?string $translatorAttribute = 'translator',
    ) {
        if ($attribute === '') {
            throw new InvalidArgumentException('Locale middleware attribute name must not be empty');
        }

        if ($queryParameter === '') {
            throw new InvalidArgumentException('Locale middleware query parameter must not be empty');
        }

        if ($cookieName === '') {
            throw new InvalidArgumentException('Locale middleware cookie name must not be empty');
        }

        if ($translatorAttribute === '') {
            throw new InvalidArgumentException('Locale middleware translator attribute name must not be empty');
        }

        $this->negotiator = $negotiator ?? new LocaleNegotiator();
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $supported = $this->translator->availableLocales();
        $fallback = $this->defaultLocale ?? $this->translator->getLocale();
        $locale = $this->negotiate($request, $supported, $fallback);

        $request = $request->withAttribute($this->attribute, $locale);
        if ($this->translatorAttribute !== null) {
            $request = $request->withAttribute(
                $this->translatorAttribute,
                $this->translator->withLocale($locale),
            );
        }

        return $this->translator->runWithLocale(
            $locale,
            static fn (): ResponseInterface => $handler->handle($request),
        );
    }

    /**
     * @param list<string> $supported
     */
    private function negotiate(ServerRequestInterface $request, array $supported, string $fallback): string
    {
        $explicitCandidates = [];

        if ($this->queryParameter !== null) {
            $query = $request->getQueryParams();
            $candidate = $query[$this->queryParameter] ?? null;
            if (is_string($candidate) && trim($candidate) !== '') {
                $explicitCandidates[] = $candidate;
            }
        }

        if ($this->cookieName !== null) {
            $cookies = $request->getCookieParams();
            $candidate = $cookies[$this->cookieName] ?? null;
            if (is_string($candidate) && trim($candidate) !== '') {
                $explicitCandidates[] = $candidate;
            }
        }

        foreach ($explicitCandidates as $candidate) {
            if ($supported === []) {
                break;
            }

            $matched = $this->negotiator->negotiate($candidate, $supported, '');
            if ($matched !== null && $matched !== '') {
                return $matched;
            }
        }

        return $this->negotiator->negotiate($request->getHeaderLine('Accept-Language'), $supported, $fallback)
            ?? $fallback;
    }
}
