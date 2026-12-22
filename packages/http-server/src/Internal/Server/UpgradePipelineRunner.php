<?php

declare(strict_types=1);

namespace Renesans\Http\Internal\Server;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Http\Internal\RequestContext;
use Throwable;

/**
 * Runs the configured middleware around a terminal upgrade handler.
 *
 * @internal
 */
final class UpgradePipelineRunner
{
    public function __construct(
        private readonly RequestPipeline $pipeline,
        private readonly RequestErrorTracker $errorTracker,
    ) {
    }

    /**
     * @return array{ResponseInterface, ServerRequestInterface} response and the
     *         request as last seen inside the pipeline (with middleware attributes/headers)
     */
    public function run(
        ServerRequestInterface $request,
        RequestHandlerInterface $terminator,
    ): array {
        $context = new RequestContext($request);
        $pipelineRequest = $request->withAttribute(RequestContext::class, $context);

        try {
            $response = $this->pipeline->wrap($terminator)->handle($pipelineRequest);
        } catch (Throwable $error) {
            $response = $this->pipeline->resolveError($error, $context->getRequest());
        }

        $finalRequest = $context->getRequest();

        if ($finalRequest->getAttribute(RequestContext::class) !== null) {
            $finalRequest = $finalRequest->withoutAttribute(RequestContext::class);
        }

        $this->errorTracker->take($context);

        return [$response, $finalRequest];
    }
}
