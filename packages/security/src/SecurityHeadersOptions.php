<?php

declare(strict_types=1);

namespace Renesans\Security;

final readonly class SecurityHeadersOptions
{
    private const string HEADER_NAME_PATTERN = '/^[!#$%&\'*+\-.^_`|~0-9A-Za-z]+$/';

    private const string DIRECTIVE_PATTERN = '/^[a-z][a-z0-9-]*$/i';

    /**
     * @param array<string, string|list<string>> $customHeaders
     * @param list<string> $cspNonceDirectives
     */
    public function __construct(
        public ContentSecurityPolicy|string|null $csp = null,
        public bool $hsts = true,
        public int $hstsMaxAge = 31536000,
        public bool $hstsIncludeSubDomains = true,
        public bool $hstsPreload = false,
        public bool $hstsAlways = false,
        public bool $xContentTypeOptions = true,
        public FrameOption|string|null $frameOptions = FrameOption::Deny,
        public ReferrerPolicy|string|null $referrerPolicy = ReferrerPolicy::StrictOriginWhenCrossOrigin,
        public PermissionsPolicy|string|null $permissionsPolicy = null,
        public CrossOriginOpenerPolicy|string|null $crossOriginOpenerPolicy = CrossOriginOpenerPolicy::SameOrigin,
        public CrossOriginEmbedderPolicy|string|null $crossOriginEmbedderPolicy = null,
        public CrossOriginResourcePolicy|string|null $crossOriginResourcePolicy = CrossOriginResourcePolicy::SameOrigin,
        public XssProtection|string|false|null $xssProtection = XssProtection::Disabled,
        public bool $removeServerHeader = true,
        public bool $removePoweredBy = true,
        public array $customHeaders = [],
        public array $cspNonceDirectives = [],
        public bool $overrideExisting = false,
    ) {
        if ($this->hstsMaxAge < 0) {
            throw new InvalidSecurityHeaderException('HSTS max-age must not be negative.');
        }

        if (is_string($this->csp)) {
            if (trim($this->csp) === '') {
                throw new InvalidSecurityHeaderException('CSP header must not be empty.');
            }

            ContentSecurityPolicy::fromString($this->csp);
        }

        if (is_string($this->frameOptions)) {
            FrameOption::normalize($this->frameOptions);
        }

        if (is_string($this->referrerPolicy)) {
            ReferrerPolicy::normalize($this->referrerPolicy);
        }

        if (is_string($this->permissionsPolicy)) {
            if (trim($this->permissionsPolicy) === '') {
                throw new InvalidSecurityHeaderException('Permissions-Policy header must not be empty.');
            }

            PermissionsPolicy::fromString($this->permissionsPolicy);
        }

        if (is_string($this->crossOriginOpenerPolicy)) {
            CrossOriginOpenerPolicy::normalize($this->crossOriginOpenerPolicy);
        }

        if (is_string($this->crossOriginEmbedderPolicy)) {
            CrossOriginEmbedderPolicy::normalize($this->crossOriginEmbedderPolicy);
        }

        if (is_string($this->crossOriginResourcePolicy)) {
            CrossOriginResourcePolicy::normalize($this->crossOriginResourcePolicy);
        }

        if (is_string($this->xssProtection)) {
            XssProtection::normalize($this->xssProtection);
        }

        foreach ($this->customHeaders as $name => $value) {
            if (preg_match(self::HEADER_NAME_PATTERN, $name) !== 1) {
                throw new InvalidSecurityHeaderException('Invalid custom security header name.');
            }

            $values = is_array($value) ? $value : [$value];

            foreach ($values as $item) {
                if (strpbrk($item, "\r\n\0") !== false) {
                    throw new InvalidSecurityHeaderException('Custom security header value contains forbidden characters.');
                }
            }
        }

        foreach ($this->cspNonceDirectives as $directive) {
            if (preg_match(self::DIRECTIVE_PATTERN, trim($directive)) !== 1) {
                throw new InvalidSecurityHeaderException('Invalid CSP nonce directive name.');
            }
        }
    }
}
