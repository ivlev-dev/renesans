<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Authorization;

use Closure;
use Renesans\OAuth2\Server\Exception\InvalidRequestException;

final class DecisionAuthorizationHandler implements AuthorizationRequestHandlerInterface
{
    /** @var AuthorizationDecisionInterface|Closure */
    private readonly AuthorizationDecisionInterface|Closure $decision;

    /**
     * @param AuthorizationDecisionInterface|callable $decision
     */
    public function __construct(
        AuthorizationDecisionInterface|callable $decision,
        private readonly AuthorizationService $service,
    ) {
        $this->decision = $decision instanceof AuthorizationDecisionInterface
            ? $decision
            : Closure::fromCallable($decision);
    }

    public function handle(AuthorizationRequest $request): AuthorizationResponse
    {
        $result = $this->decision instanceof AuthorizationDecisionInterface
            ? $this->decision->resolve($request)
            : ($this->decision)($request);

        if (!$result instanceof AuthorizationRequestResult) {
            throw new InvalidRequestException('Authorization decision must return an AuthorizationRequestResult');
        }

        if (!$result->approved) {
            return $this->service->deny($request, $result->error, $result->errorDescription);
        }

        if ($result->userId === null || $result->userId === '') {
            throw new InvalidRequestException('Approved authorization decision requires a userId');
        }

        return $this->service->approve($request, $result->userId, $result->scopes, $result->authTime);
    }
}
