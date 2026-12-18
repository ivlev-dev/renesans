<?php

declare(strict_types=1);

namespace Renesans\DI\Exception;

use Psr\Container\ContainerExceptionInterface;

class DIException extends \RuntimeException implements ContainerExceptionInterface
{
}
