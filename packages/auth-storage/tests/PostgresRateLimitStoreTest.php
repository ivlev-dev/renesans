<?php

declare(strict_types=1);

namespace Renesans\AuthStorage\Tests;

final class PostgresRateLimitStoreTest extends AbstractRateLimitStoreTestCase
{
    protected const string DRIVER = 'pgsql';
}
