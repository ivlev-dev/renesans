<?php

declare(strict_types=1);

require dirname(__DIR__, 3) . '/vendor/autoload.php';

use Amp\Http\HttpStatus;
use Amp\Http\Server\DefaultErrorHandler;
use Amp\Http\Server\Driver\SocketClientFactory;
use Amp\Http\Server\Middleware;
use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler;
use Amp\Http\Server\RequestHandler\ClosureRequestHandler;
use Amp\Http\Server\Response;
use Amp\Http\Server\Router;
use Amp\Http\Server\SocketHttpServer;
use Amp\Socket\BindContext;
use Amp\Socket\ResourceServerSocketFactory;
use Psr\Log\NullLogger;
use Renesans\Benchmarks\Result;
use function Amp\trapSignal;

$options = Result::parseOptions($argv);
$port = Result::intOption($options, 'port', 9101);
$mode = Result::stringOption($options, 'mode', 'basic');

if ($mode !== 'basic' && $mode !== 'framework') {
    fwrite(STDERR, "Unknown --mode={$mode}, expected basic or framework\n");
    exit(2);
}

$json = json_encode(['status' => 'ok', 'service' => 'renesans'], JSON_UNESCAPED_SLASHES);
if (!is_string($json)) {
    fwrite(STDERR, "failed to encode benchmark payload\n");
    exit(2);
}

$logger = new NullLogger();
$errorHandler = new DefaultErrorHandler();
$middleware = [];

if ($mode === 'framework') {
    $middleware[] = new class() implements Middleware {
        public function handleRequest(Request $request, RequestHandler $requestHandler): Response
        {
            $response = $requestHandler->handleRequest($request);
            $headers = $response->getHeaders();
            $headers['x-middleware'] = ['1'];

            return new Response($response->getStatus(), $headers, $response->getBody());
        }
    };
}

$server = new SocketHttpServer(
    $logger,
    new ResourceServerSocketFactory(),
    new SocketClientFactory($logger),
    $middleware,
);

$server->expose('127.0.0.1:' . $port, (new BindContext())->withTcpNoDelay());

if ($mode === 'basic') {
    $handler = new ClosureRequestHandler(
        static fn (Request $request): Response => new Response(
            HttpStatus::OK,
            ['content-type' => 'text/plain'],
            'OK',
        ),
    );
} else {
    $response = static fn (): Response => new Response(
        HttpStatus::OK,
        ['content-type' => 'application/json'],
        $json,
    );
    $router = new Router($server, $logger, $errorHandler);
    $router->addRoute('GET', '/', new ClosureRequestHandler(static fn (Request $request): Response => $response()));
    $router->addRoute('POST', '/echo', new ClosureRequestHandler(static fn (Request $request): Response => $response()));
    $router->setFallback(
        new ClosureRequestHandler(
            static fn (Request $request): Response => new Response(
                HttpStatus::NOT_FOUND,
                ['content-type' => 'text/plain'],
                'Not Found',
            ),
        ),
    );
    $handler = $router;
}

try {
    $server->start($handler, $errorHandler);
} catch (Throwable $error) {
    fwrite(STDERR, 'Failed to listen on 127.0.0.1:' . $port . ': ' . $error->getMessage() . "\n");
    exit(1);
}

echo "READY\n";
fflush(STDOUT);

trapSignal([SIGINT, SIGTERM]);
$server->stop();
