<?php

declare(strict_types=1);

namespace Renesans\Cache\Exception;

use Psr\Cache\CacheException as PsrCacheException;
use Psr\SimpleCache\CacheException as SimpleCacheException;

class CacheException extends \RuntimeException implements PsrCacheException, SimpleCacheException
{
}
