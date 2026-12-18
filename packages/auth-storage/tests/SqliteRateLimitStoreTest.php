<?php

declare(strict_types=1);

namespace Renesans\AuthStorage\Tests;

final class SqliteRateLimitStoreTest extends AbstractRateLimitStoreTestCase
{
    protected const string DRIVER = 'sqlite';
}
