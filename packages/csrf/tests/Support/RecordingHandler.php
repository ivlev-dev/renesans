<?php

declare(strict_types=1);

namespace Renesans\Csrf\Tests\Support;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Http\Message\Response;

final class RecordingHandler implements RequestHandlerInterface
{
    public ?ServerRequestInterface $request = null;

    /**
     * @param (\Closure(ServerRequestInterface): ResponseInterface)|null $responder
     */
    public function __construct(
        private readonly ?\Closure $responder = null,
        private readonly ResponseInterface $response = new Response(200, [], 'ok'),
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->request = $request;

        if ($this->responder !== null) {
            return ($this->responder)($request);
        }

        return $this->response;
    }
}
