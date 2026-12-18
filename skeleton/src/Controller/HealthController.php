<?php

declare(strict_types=1);

namespace App\Controller;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Renesans\Application\Application;
use Renesans\Http\Message\Response;

final class HealthController
{
    public function __construct(
        private readonly Application $app,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(ServerRequestInterface $request): ResponseInterface
    {
        $requestId = $request->getAttribute('request_id');
        $requestId = is_string($requestId) ? $requestId : null;
        $appName = $this->app->config('app.name', 'Renesans');
        $appName = is_string($appName) ? $appName : 'Renesans';

        $this->logger->info('Health check handled', [
            'request_id' => $requestId,
            'path' => $request->getUri()->getPath(),
        ]);

        $payload = json_encode(
            [
                'status' => 'ok',
                'app' => $appName,
                'environment' => $this->app->environment(),
                'request_id' => $requestId,
            ],
            JSON_THROW_ON_ERROR,
        );

        return new Response(
            200,
            ['Content-Type' => 'application/json; charset=utf-8'],
            $payload,
        );
    }
}
