<?php

declare(strict_types=1);

use App\Http\Middleware\CsrfFailureHandler;

return [
    'failure_handler' => CsrfFailureHandler::class,
];
