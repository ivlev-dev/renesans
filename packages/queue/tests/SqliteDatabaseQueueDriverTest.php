<?php

declare(strict_types=1);

namespace Renesans\Queue\Tests;

final class SqliteDatabaseQueueDriverTest extends DatabaseQueueDriverContract
{
    protected const string DRIVER = 'sqlite';
}
