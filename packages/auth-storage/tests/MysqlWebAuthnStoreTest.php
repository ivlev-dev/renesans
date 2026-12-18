<?php

declare(strict_types=1);

namespace Renesans\AuthStorage\Tests;

final class MysqlWebAuthnStoreTest extends AbstractWebAuthnStoreTestCase
{
    protected const string DRIVER = 'mysql';
}
