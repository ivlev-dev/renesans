<?php

declare(strict_types=1);

namespace Renesans\Auth;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Auth\Contracts\UserInterface;
use Renesans\Cookie\Cookie;
use Renesans\Cookie\CookieParser;
use Renesans\Jwt\Base64Url;
use Renesans\Jwt\Exception\InvalidTokenException;

final class RememberMeManager
{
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
        $selector = Base64Url::encode(random_bytes(max(1, $this->options->selectorBytes)));
        $validator = Base64Url::encode(random_bytes(max(1, $this->options->validatorBytes)));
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

        $selector = self::decodeTokenPart($selectorPart);
        $validator = self::decodeTokenPart($validatorPart);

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

    private static function decodeTokenPart(string $value): ?string
    {
        if ($value === '') {
            return null;
        }

        try {
            $decoded = Base64Url::decode($value);
        } catch (InvalidTokenException) {
            return null;
        }

        return Base64Url::encode($decoded) === $value ? $decoded : null;
    }
}
