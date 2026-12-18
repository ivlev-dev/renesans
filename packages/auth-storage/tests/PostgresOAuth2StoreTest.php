<?php

declare(strict_types=1);

namespace Renesans\AuthStorage\Tests;

final class PostgresOAuth2StoreTest extends AbstractOAuth2StoreTestCase
{
    protected const string DRIVER = 'pgsql';
}
