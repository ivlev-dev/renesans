<?php

declare(strict_types=1);

namespace Renesans\AuthStorage\Tests;

final class SqliteTwoFactorStoreTest extends AbstractTwoFactorStoreTestCase
{
    protected const string DRIVER = 'sqlite';
}
