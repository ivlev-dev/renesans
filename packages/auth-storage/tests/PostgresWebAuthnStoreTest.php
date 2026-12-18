<?php

declare(strict_types=1);

namespace Renesans\AuthStorage\Tests;

final class PostgresWebAuthnStoreTest extends AbstractWebAuthnStoreTestCase
{
    protected const string DRIVER = 'pgsql';
}
