<?php

declare(strict_types=1);

namespace Renesans\AuthStorage\Tests;

final class MysqlTwoFactorStoreTest extends AbstractTwoFactorStoreTestCase
{
    protected const string DRIVER = 'mysql';
}
