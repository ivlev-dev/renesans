<?php

declare(strict_types=1);

namespace Renesans\Webhooks\Tests\Support;

use Psr\Http\Client\ClientExceptionInterface;
use RuntimeException;

final class FakeHttpException extends RuntimeException implements ClientExceptionInterface
{
}
