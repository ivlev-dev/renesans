<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Authorization;

use InvalidArgumentException;
use Renesans\OAuth2\Server\Support\UriHelper;

final readonly class AuthorizationResponse
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public string $location,
        public ?string $htmlBody = null,
        public int $status = 302,
        public array $headers = [],
    ) {
        if ($this->location === '') {
            throw new InvalidArgumentException('Authorization redirect location must not be empty');
        }
    }

    public static function redirect(string $location): self
    {
        return new self($location);
    }

    public static function success(string $redirectUri, string $code, ?string $state = null): self
    {
        $query = ['code' => $code];

        if ($state !== null) {
            $query['state'] = $state;
        }

        return new self(UriHelper::appendQuery($redirectUri, $query));
    }

    public static function error(
        string $redirectUri,
        string $error,
        string $errorDescription = '',
        ?string $state = null,
    ): self {
        if ($error === '') {
            throw new InvalidArgumentException('Authorization error code must not be empty');
        }

        $query = ['error' => $error];

        if ($errorDescription !== '') {
            $query['error_description'] = $errorDescription;
        }

        if ($state !== null) {
            $query['state'] = $state;
        }

        return new self(UriHelper::appendQuery($redirectUri, $query));
    }

    /**
     * @param array<string, string> $params
     */
    public static function fromParams(string $redirectUri, array $params, string $responseMode = 'query'): self
    {
        return match ($responseMode) {
            '' , 'query' => new self(UriHelper::appendQuery($redirectUri, $params)),
            'fragment' => new self(self::appendFragment($redirectUri, $params)),
            'form_post' => self::htmlFormPost($redirectUri, $params),
            default => throw new InvalidArgumentException('Unsupported authorization response mode'),
        };
    }

    /**
     * @param array<string, string> $params
     */
    public static function htmlFormPost(string $redirectUri, array $params): self
    {
        $fields = '';

        foreach ($params as $name => $value) {
            $fields .= sprintf(
                '<input type="hidden" name="%s" value="%s">',
                htmlspecialchars($name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            );
        }

        $action = htmlspecialchars($redirectUri, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $body = '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Submit</title></head><body>'
            . '<form method="post" action="' . $action . '">' . $fields
            . '<noscript><button type="submit">Continue</button></noscript></form>'
            . '<script>document.forms[0].submit();</script></body></html>';

        return new self(
            $redirectUri,
            $body,
            200,
            ['Content-Type' => 'text/html; charset=utf-8'],
        );
    }

    /**
     * @param array<string, string> $params
     */
    private static function appendFragment(string $uri, array $params): string
    {
        if ($params === []) {
            return $uri;
        }

        $encoded = http_build_query($params, '', '&', PHP_QUERY_RFC3986);
        $fragmentPosition = strpos($uri, '#');
        $base = $fragmentPosition === false ? $uri : substr($uri, 0, $fragmentPosition);
        $fragment = $fragmentPosition === false ? '' : substr($uri, $fragmentPosition + 1);

        if ($fragment === '') {
            return $base . '#' . $encoded;
        }

        return $base . '#' . $fragment . '&' . $encoded;
    }
}
