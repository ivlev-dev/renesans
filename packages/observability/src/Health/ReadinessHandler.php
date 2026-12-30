<?php

declare(strict_types=1);

namespace Renesans\Observability\Health;

use JsonException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Http\Message\Response;
use Renesans\Observability\Security\EndpointAccessPolicy;

final class ReadinessHandler implements RequestHandlerInterface
{
    public function __construct(
        private readonly HealthRegistry $registry,
        private readonly bool $includeMessages = false,
        private readonly bool $includeDetails = false,
        private readonly ?EndpointAccessPolicy $accessPolicy = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $denied = $this->accessPolicy?->enforce($request, false);

        if ($denied !== null) {
            return $denied;
        }

        $method = strtoupper($request->getMethod());

        if ($method !== 'GET' && $method !== 'HEAD') {
            return new Response(
                405,
                ['Allow' => 'GET, HEAD', 'Content-Type' => 'application/json'],
                '{"error":"method_not_allowed"}',
            );
        }

        $report = $this->registry->runAll();

        if (!$this->includeMessages && !$this->includeDetails) {
            $checks = [];

            foreach ($report->checks as $name => $result) {
                $checks[$name] = ['status' => $result->status->value];
            }

            $payload = [
                'status' => $report->status->value,
                'checks' => $checks,
            ];
        } else {
            $payload = $report->toArray($this->includeMessages, $this->includeDetails);
        }

        try {
            $body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        } catch (JsonException) {
            $body = '{"status":"fail","checks":{}}';
        }

        $status = $report->isFail() ? 503 : 200;

        return new Response($status, ['Content-Type' => 'application/json'], $body);
    }

    public function __invoke(ServerRequestInterface $request): ResponseInterface
    {
        return $this->handle($request);
    }
}
