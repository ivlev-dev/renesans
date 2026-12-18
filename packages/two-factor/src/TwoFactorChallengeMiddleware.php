<?php

declare(strict_types=1);

namespace Renesans\TwoFactor;

use Closure;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Http\Message\Response;

class TwoFactorChallengeMiddleware implements MiddlewareInterface
{
    /**
     * @var (Closure(ServerRequestInterface): ResponseInterface)|null
     */
    private readonly ?Closure $onChallengeRequired;

    public function __construct(
        private readonly TwoFactorChallengeManager $challenges,
        callable|ResponseInterface|null $onChallengeRequired = null,
    ) {
        if ($onChallengeRequired instanceof ResponseInterface) {
            $response = $onChallengeRequired;
            $this->onChallengeRequired = static fn (ServerRequestInterface $request): ResponseInterface => $response;
        } elseif ($onChallengeRequired !== null) {
            $this->onChallengeRequired = Closure::fromCallable($onChallengeRequired);
        } else {
            $this->onChallengeRequired = null;
        }
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $challenge = $this->challenges->current($request);

        if ($challenge === null) {
            return $this->challengeRequired($request);
        }

        $options = $this->challenges->options();

        if (
            $challenge->isExpired($options->now())
            || $challenge->isExhausted($options->maxAttempts)
        ) {
            $this->challenges->complete($request);

            return $this->challengeRequired($request);
        }

        return $handler->handle($request);
    }

    public function challengeRequired(ServerRequestInterface $request): ResponseInterface
    {
        if ($this->onChallengeRequired === null) {
            return new Response(
                401,
                ['Content-Type' => 'text/plain; charset=utf-8'],
                'Two-factor challenge required',
            );
        }

        $response = ($this->onChallengeRequired)($request);

        if (!$response instanceof ResponseInterface) {
            throw new TwoFactorException('Challenge required handler must return a PSR-7 response.');
        }

        return $response;
    }
}
