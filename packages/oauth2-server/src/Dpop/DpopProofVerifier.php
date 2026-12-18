<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Dpop;

use Closure;
use Psr\Http\Message\ServerRequestInterface;

final class DpopProofVerifier
{
    private readonly Closure $clock;

    public function __construct(
        private readonly DpopReplayStoreInterface $replayStore,
        ?Closure $clock = null,
        private readonly int $leeway = 300,
    ) {
        if ($this->leeway < 0) {
            throw new \InvalidArgumentException('DPoP leeway must not be negative');
        }

        $this->clock = $clock ?? static fn (): int => time();
    }

    public function verifyRequest(
        ServerRequestInterface $request,
        ?string $accessToken = null,
        ?string $expectedJkt = null,
        ?string $expectedNonce = null,
    ): ?DpopProof {
        $headers = $request->getHeader('DPoP');

        if ($headers === []) {
            return null;
        }

        if (count($headers) > 1) {
            throw new DpopException('Multiple DPoP headers are not allowed');
        }

        $proof = trim($headers[0]);

        if ($proof === '') {
            throw new DpopException('DPoP header must not be empty');
        }

        $now = ($this->clock)();
        $verified = DpopProof::verify(
            proof: $proof,
            method: $request->getMethod(),
            url: (string) $request->getUri(),
            now: $now,
            leeway: $this->leeway,
            accessToken: $accessToken,
            expectedJkt: $expectedJkt,
            expectedNonce: $expectedNonce,
        );

        $replayKey = $verified->jkt . ':' . $verified->jti;
        $expiresAt = max($verified->iat, $now) + $this->leeway;

        if (!$this->replayStore->consume($replayKey, $expiresAt)) {
            throw new DpopException('DPoP proof has already been used');
        }

        return $verified;
    }
}
