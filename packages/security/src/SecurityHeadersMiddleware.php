<?php

declare(strict_types=1);

namespace Renesans\Security;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Http\Message\Response;

final class SecurityHeadersMiddleware implements MiddlewareInterface
{
    private const int KIND_STATIC = 0;

    private const int KIND_CSP = 1;

    private const int KIND_HSTS = 2;

    private readonly SecurityHeadersOptions $options;

    private readonly ClientIpResolver $clientIpResolver;

    private readonly ?ContentSecurityPolicy $cspPolicy;

    /**
     * @var list<array{name: string, key: string, value: string|list<string>|null, kind: int}>
     */
    private readonly array $entries;

    public function __construct(
        ?SecurityHeadersOptions $options = null,
        ?ClientIpResolver $clientIpResolver = null,
    ) {
        $this->options = $options ?? new SecurityHeadersOptions();
        $this->clientIpResolver = $clientIpResolver ?? new ClientIpResolver();
        $this->cspPolicy = $this->resolvePolicy();
        $this->entries = $this->buildEntries();
    }

    public static function nonceFromRequest(ServerRequestInterface $request): ?string
    {
        $attribute = $request->getAttribute(CspNonce::class);

        if ($attribute instanceof CspNonce) {
            return $attribute->value;
        }

        if (is_string($attribute) && $attribute !== '') {
            return $attribute;
        }

        $policy = $request->getAttribute(ContentSecurityPolicy::class);

        if ($policy instanceof ContentSecurityPolicy) {
            return $policy->getNonce();
        }

        return null;
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $policy = $this->cspPolicy;

        if ($policy !== null) {
            $nonce = $policy->getNonce();

            if ($this->options->cspNonceDirectives !== []) {
                $nonce ??= CspNonce::generate()->value;
                $policy = $policy->withNonce($nonce, $this->options->cspNonceDirectives);
            }

            $request = $request->withAttribute(ContentSecurityPolicy::class, $policy);

            if ($nonce !== null) {
                $request = $request->withAttribute(CspNonce::class, new CspNonce($nonce));
            }
        }

        $response = $handler->handle($request);

        if ($this->options->removeServerHeader) {
            $response = $response->withoutHeader('Server');
        }

        if ($this->options->removePoweredBy) {
            $response = $response->withoutHeader('X-Powered-By');
        }

        $override = $this->options->overrideExisting;
        $headerMap = !$override && $response instanceof Response ? $response->getHeaderMap() : null;

        foreach ($this->entries as $entry) {
            $kind = $entry['kind'];

            if ($kind === self::KIND_CSP) {
                $value = $policy === null ? null : $policy->toString();
            } elseif ($kind === self::KIND_HSTS) {
                if (!$this->options->hstsAlways && !$this->clientIpResolver->isSecure($request)) {
                    continue;
                }

                $value = $entry['value'];
            } else {
                $value = $entry['value'];
            }

            if ($value === null) {
                continue;
            }

            if (!$override) {
                if ($headerMap !== null) {
                    if (isset($headerMap[$entry['key']])) {
                        continue;
                    }
                } elseif ($response->hasHeader($entry['name'])) {
                    continue;
                }
            }

            $response = $response->withHeader($entry['name'], $value);
        }

        return $response;
    }

    /**
     * @return list<array{name: string, key: string, value: string|list<string>|null, kind: int}>
     */
    private function buildEntries(): array
    {
        $entries = [];

        if ($this->cspPolicy !== null) {
            $name = $this->cspPolicy->headerName();
            self::putEntry($entries, $name, null, self::KIND_CSP);
        }

        if ($this->options->hsts) {
            $value = 'max-age=' . $this->options->hstsMaxAge;

            if ($this->options->hstsIncludeSubDomains) {
                $value .= '; includeSubDomains';
            }

            if ($this->options->hstsPreload) {
                $value .= '; preload';
            }

            self::putEntry($entries, 'Strict-Transport-Security', $value, self::KIND_HSTS);
        }

        if ($this->options->xContentTypeOptions) {
            self::putEntry($entries, 'X-Content-Type-Options', 'nosniff', self::KIND_STATIC);
        }

        if ($this->options->frameOptions !== null) {
            self::putEntry($entries, 'X-Frame-Options', FrameOption::normalize($this->options->frameOptions)->value, self::KIND_STATIC);
        }

        if ($this->options->referrerPolicy !== null) {
            self::putEntry($entries, 'Referrer-Policy', ReferrerPolicy::normalize($this->options->referrerPolicy)->value, self::KIND_STATIC);
        }

        if ($this->options->permissionsPolicy !== null) {
            $permissions = $this->resolvePermissionsPolicy();

            if ($permissions !== null && !$permissions->isEmpty()) {
                self::putEntry($entries, 'Permissions-Policy', $permissions->toString(), self::KIND_STATIC);
            }
        }

        if ($this->options->crossOriginOpenerPolicy !== null) {
            self::putEntry(
                $entries,
                'Cross-Origin-Opener-Policy',
                CrossOriginOpenerPolicy::normalize($this->options->crossOriginOpenerPolicy)->value,
                self::KIND_STATIC,
            );
        }

        if ($this->options->crossOriginEmbedderPolicy !== null) {
            self::putEntry(
                $entries,
                'Cross-Origin-Embedder-Policy',
                CrossOriginEmbedderPolicy::normalize($this->options->crossOriginEmbedderPolicy)->value,
                self::KIND_STATIC,
            );
        }

        if ($this->options->crossOriginResourcePolicy !== null) {
            self::putEntry(
                $entries,
                'Cross-Origin-Resource-Policy',
                CrossOriginResourcePolicy::normalize($this->options->crossOriginResourcePolicy)->value,
                self::KIND_STATIC,
            );
        }

        if (is_string($this->options->xssProtection) || $this->options->xssProtection instanceof XssProtection) {
            self::putEntry(
                $entries,
                'X-XSS-Protection',
                XssProtection::normalize($this->options->xssProtection)->value,
                self::KIND_STATIC,
            );
        }

        foreach ($this->options->customHeaders as $name => $value) {
            self::putEntry($entries, $name, $value, self::KIND_STATIC);
        }

        return array_values($entries);
    }

    private function resolvePolicy(): ?ContentSecurityPolicy
    {
        $csp = $this->options->csp;

        if ($csp === null) {
            return null;
        }

        if ($csp instanceof ContentSecurityPolicy) {
            return $csp;
        }

        return ContentSecurityPolicy::fromString($csp);
    }

    private function resolvePermissionsPolicy(): ?PermissionsPolicy
    {
        $permissions = $this->options->permissionsPolicy;

        if ($permissions === null) {
            return null;
        }

        if ($permissions instanceof PermissionsPolicy) {
            return $permissions;
        }

        return PermissionsPolicy::fromString($permissions);
    }

    /**
     * @param array<string, array{name: string, key: string, value: string|list<string>|null, kind: int}> $entries
     * @param string|list<string>|null $value
     */
    private static function putEntry(array &$entries, string $name, string|array|null $value, int $kind): void
    {
        $key = strtolower($name);
        $entries[$key] = [
            'name' => $name,
            'key' => $key,
            'value' => $value,
            'kind' => $kind,
        ];
    }
}
