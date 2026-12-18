<?php

declare(strict_types=1);

namespace Renesans\AuthStorage\Tests;

final class PostgresTwoFactorStoreTest extends AbstractTwoFactorStoreTestCase
{
    protected const string DRIVER = 'pgsql';
}
