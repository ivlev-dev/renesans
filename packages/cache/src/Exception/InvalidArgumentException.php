<?php

declare(strict_types=1);

namespace Renesans\Cache\Exception;

use Psr\Cache\InvalidArgumentException as PsrCacheInvalidArgumentException;
use Psr\SimpleCache\InvalidArgumentException as SimpleCacheInvalidArgumentException;

final class InvalidArgumentException extends \InvalidArgumentException implements PsrCacheInvalidArgumentException, SimpleCacheInvalidArgumentException
{
}
