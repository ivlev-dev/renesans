<?php

declare(strict_types=1);

namespace Renesans\AuthStorage\Tests;

final class PostgresOidcStoreTest extends AbstractOidcStoreTestCase
{
    protected const string DRIVER = 'pgsql';
}
