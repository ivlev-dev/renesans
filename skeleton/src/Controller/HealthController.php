<?php

declare(strict_types=1);

namespace App\Controller;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Renesans\Application\Application;
use Renesans\Http\Message\Response;
use Renesans\Observability\Health\HealthRegistry;

final class HealthController
{
    public function __construct(
        private readonly Application $app,
        private readonly LoggerInterface $logger,
        private readonly HealthRegistry $health,
    ) {
    }

    public function __invoke(ServerRequestInterface $request): ResponseInterface
    {
        $requestId = $request->getAttribute('request_id');
        $requestId = is_string($requestId) ? $requestId : null;
        $appName = $this->app->config('app.name', 'Renesans');
        $appName = is_string($appName) ? $appName : 'Renesans';

        $report = $this->health->runAll();
        $checks = [];

        foreach ($report->checks as $name => $result) {
            $checks[$name] = ['status' => $result->status->value];
        }

        if ($report->isFail()) {
            $this->logger->warning('Health check failed', [
                'request_id' => $requestId,
                'path' => $request->getUri()->getPath(),
                'status' => $report->status->value,
            ]);
        } else {
            $this->logger->info('Health check handled', [
                'request_id' => $requestId,
                'path' => $request->getUri()->getPath(),
                'status' => $report->status->value,
            ]);
        }

        $payload = json_encode(
            [
                'status' => $report->status->value,
                'app' => $appName,
                'environment' => $this->app->environment(),
                'request_id' => $requestId,
                'checks' => $checks,
            ],
            JSON_THROW_ON_ERROR,
        );

        return new Response(
            $report->isFail() ? 503 : 200,
            ['Content-Type' => 'application/json; charset=utf-8'],
            $payload,
        );
    }
}
