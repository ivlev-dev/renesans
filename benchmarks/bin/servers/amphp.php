<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Amp\Socket;
use Amp\Socket\BindContext;
use Renesans\Benchmarks\HttpResponse;
use function Amp\async;

$port = HttpResponse::port($argv);

try {
    $server = Socket\listen('127.0.0.1:' . $port, (new BindContext())->withTcpNoDelay());
} catch (Throwable $error) {
    fwrite(STDERR, "Failed to listen on 127.0.0.1:{$port}: " . $error->getMessage() . "\n");
    exit(1);
}

echo "READY\n";
fflush(STDOUT);

while ($socket = $server->accept()) {
    async(static function () use ($socket): void {
        $buffer = '';

        try {
            while (($chunk = $socket->read()) !== null) {
                $buffer .= $chunk;

                while (($pos = strpos($buffer, "\r\n\r\n")) !== false) {
                    $buffer = substr($buffer, $pos + 4);
                    $socket->write(HttpResponse::RAW);
                }
            }
        } catch (Throwable) {
        } finally {
            $socket->close();
        }
    });
}
