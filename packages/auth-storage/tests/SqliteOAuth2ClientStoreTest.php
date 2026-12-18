<?php

declare(strict_types=1);

namespace Renesans\AuthStorage\Tests;

final class SqliteOAuth2ClientStoreTest extends AbstractOAuth2ClientStoreTestCase
{
    protected const string DRIVER = 'sqlite';
}
