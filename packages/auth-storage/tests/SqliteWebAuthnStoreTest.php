<?php

declare(strict_types=1);

namespace Renesans\AuthStorage\Tests;

final class SqliteWebAuthnStoreTest extends AbstractWebAuthnStoreTestCase
{
    protected const string DRIVER = 'sqlite';
}
