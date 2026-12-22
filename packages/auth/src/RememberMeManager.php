<?php

declare(strict_types=1);

namespace Renesans\Auth;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Auth\Contracts\UserInterface;
use Renesans\Cookie\Cookie;
use Renesans\Cookie\CookieParser;

final class RememberMeManager
{
    private const string ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';

    /**
     * @var \Closure(): int
     */
    private readonly \Closure $clock;

    private readonly CookieParser $parser;

    public function __construct(
        private readonly RememberTokenStoreInterface $store,
        private readonly UserProviderInterface $provider,
        private readonly RememberMeOptions $options = new RememberMeOptions(),
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): int => time();
        $this->parser = new CookieParser();
    }

    public function login(ServerRequestInterface $request, UserInterface $user): Cookie
    {
        return $this->issueCookie($user);
    }

    public function issueCookie(UserInterface $user): Cookie
    {
        $now = $this->now();
        $selector = self::base64UrlEncode(random_bytes(max(1, $this->options->selectorBytes)));
        $validator = self::base64UrlEncode(random_bytes(max(1, $this->options->validatorBytes)));
        $expiresAt = $now + $this->options->lifetime;

        $this->store->save(new RememberToken(
            $selector,
            $user->getAuthIdentifier(),
            hash('sha256', $validator),
            $expiresAt,
        ));

        return $this->buildCookie($selector . ':' . $validator, $expiresAt);
    }

    public function authenticate(ServerRequestInterface $request): RememberAuthenticationResult
    {
        $raw = $this->cookieValue($request);

        if ($raw === null) {
            return RememberAuthenticationResult::empty();
        }

        $parsed = $this->parseTokenValue($raw);

        if ($parsed === null) {
            return $this->failure();
        }

        [$selector, $validator] = $parsed;
        $result = $this->store->consume($selector, hash('sha256', $validator), $this->now());

        if ($result->isReuse()) {
            $userId = $result->reusedUserId;

            if ($userId !== null && $userId !== '') {
                $this->store->deleteForUser($userId);
            }

            return $this->failure();
        }

        if (!$result->isConsumed() || $result->token === null) {
            return $this->failure();
        }

        $token = $result->token;
        $user = $this->provider->retrieveById($token->getUserId());

        if ($user === null) {
            return $this->failure();
        }

        $cookie = $this->issueCookie($user);

        return new RememberAuthenticationResult($user, $cookie, null, true);
    }

    public function logout(ServerRequestInterface $request): ?Cookie
    {
        $raw = $this->cookieValue($request);

        if ($raw === null) {
            return null;
        }

        $parsed = $this->parseTokenValue($raw);

        if ($parsed !== null) {
            $this->store->delete($parsed[0]);
        }

        return $this->forgetCookie();
    }

    public function clearForUser(string $userId): void
    {
        $this->store->deleteForUser($userId);
    }

    public function forgetCookie(): Cookie
    {
        return new Cookie(
            $this->options->cookieName,
            '',
            new DateTimeImmutable('@0'),
            0,
            $this->options->path,
            $this->options->domain,
            $this->options->secure,
            $this->options->httpOnly,
            $this->options->sameSite,
            $this->options->partitioned,
        );
    }

    public function getOptions(): RememberMeOptions
    {
        return $this->options;
    }

    public function now(): int
    {
        return ($this->clock)();
    }

    private function cookieValue(ServerRequestInterface $request): ?string
    {
        $cookies = $this->parser->fromRequest($request);
        $raw = $cookies[$this->options->cookieName] ?? null;

        return $raw === null || $raw === '' ? null : $raw;
    }

    private function failure(): RememberAuthenticationResult
    {
        return new RememberAuthenticationResult(null, null, $this->forgetCookie(), false);
    }

    private function buildCookie(string $value, int $expiresAt): Cookie
    {
        return new Cookie(
            $this->options->cookieName,
            $value,
            (new DateTimeImmutable('@' . $expiresAt))->setTimezone(new DateTimeZone('UTC')),
            $this->options->lifetime,
            $this->options->path,
            $this->options->domain,
            $this->options->secure,
            $this->options->httpOnly,
            $this->options->sameSite,
            $this->options->partitioned,
        );
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    private function parseTokenValue(string $raw): ?array
    {
        $separator = strpos($raw, ':');
        $length = strlen($raw);

        if ($separator === false || $separator === 0 || $separator === $length - 1) {
            return null;
        }

        $selectorPart = substr($raw, 0, $separator);
        $validatorPart = substr($raw, $separator + 1);

        if (str_contains($validatorPart, ':')) {
            return null;
        }

        $selector = self::base64UrlDecode($selectorPart);
        $validator = self::base64UrlDecode($validatorPart);

        if ($selector === null || $validator === null) {
            return null;
        }

        if (strlen($selector) !== $this->options->selectorBytes) {
            return null;
        }

        if (strlen($validator) !== $this->options->validatorBytes) {
            return null;
        }

        return [$selectorPart, $validatorPart];
    }

    private static function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $value): ?string
    {
        $length = strlen($value);

        if ($length === 0 || strspn($value, self::ALPHABET) !== $length || ($length & 3) === 1) {
            return null;
        }

        $normalized = strpbrk($value, '-_') === false ? $value : strtr($value, '-_', '+/');
        $remainder = $length & 3;

        if ($remainder !== 0) {
            $normalized .= $remainder === 2 ? '==' : '=';
        }

        $decoded = base64_decode($normalized, true);

        if ($decoded === false) {
            return null;
        }

        if (self::base64UrlEncode($decoded) !== $value) {
            return null;
        }

        return $decoded;
    }
}
