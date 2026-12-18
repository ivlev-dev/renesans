<?php

declare(strict_types=1);

namespace Renesans\DI\Exception;

use Psr\Container\NotFoundExceptionInterface;

class NotFoundException extends DIException implements NotFoundExceptionInterface
{
}
