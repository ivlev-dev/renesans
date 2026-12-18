<?php

declare(strict_types=1);

namespace Renesans\AuthStorage\Tests;

final class PostgresAuthStoreTest extends AbstractAuthStoreTestCase
{
    protected const string DRIVER = 'pgsql';
}
