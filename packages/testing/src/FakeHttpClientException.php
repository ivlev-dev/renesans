<?php

declare(strict_types=1);

namespace Renesans\Testing;

use Psr\Http\Client\ClientExceptionInterface;
use RuntimeException;

final class FakeHttpClientException extends RuntimeException implements ClientExceptionInterface
{
}
