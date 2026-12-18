<?php

declare(strict_types=1);

namespace Renesans\AuthStorage\Tests;

final class PostgresOAuth2ClientStoreTest extends AbstractOAuth2ClientStoreTestCase
{
    protected const string DRIVER = 'pgsql';
}
