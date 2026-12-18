<?php

declare(strict_types=1);

namespace Renesans\AuthStorage\Tests;

final class MysqlRateLimitStoreTest extends AbstractRateLimitStoreTestCase
{
    protected const string DRIVER = 'mysql';
}
