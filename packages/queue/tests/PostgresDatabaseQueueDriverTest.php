<?php

declare(strict_types=1);

namespace Renesans\Queue\Tests;

final class PostgresDatabaseQueueDriverTest extends DatabaseQueueDriverContract
{
    protected const string DRIVER = 'pgsql';
}
