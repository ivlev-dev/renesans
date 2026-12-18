<?php

declare(strict_types=1);

$mode = getenv('BENCH_MODE') ?: 'basic';
if ($mode !== 'basic' && $mode !== 'framework') {
    $mode = 'basic';
}

$json = json_encode(['status' => 'ok', 'service' => 'renesans'], JSON_UNESCAPED_SLASHES);
if (!is_string($json)) {
    $json = '{"status":"ok","service":"renesans"}';
}

$handler = static function () use ($mode, $json): void {
    if ($mode === 'basic') {
        http_response_code(200);
        header('Content-Type: text/plain');
        header('Content-Length: 2');
        echo 'OK';

        return;
    }

    $path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    if ($path !== '/') {
        http_response_code(404);
        header('Content-Type: text/plain');
        header('Content-Length: 9');
        echo 'Not Found';

        return;
    }

    http_response_code(200);
    header('Content-Type: application/json');
    header('X-Middleware: 1');
    header('Content-Length: ' . strlen($json));
    echo $json;
};

while (frankenphp_handle_request($handler)) {
    gc_collect_cycles();
}
