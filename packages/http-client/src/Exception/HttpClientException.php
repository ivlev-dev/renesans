<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Exception;

use Psr\Http\Client\ClientExceptionInterface;

class HttpClientException extends \RuntimeException implements ClientExceptionInterface
{
}
