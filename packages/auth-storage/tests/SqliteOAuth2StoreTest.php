<?php

declare(strict_types=1);

namespace Renesans\AuthStorage\Tests;

final class SqliteOAuth2StoreTest extends AbstractOAuth2StoreTestCase
{
    protected const string DRIVER = 'sqlite';
}
