<?php

declare(strict_types=1);

namespace Renesans\AuthStorage\Tests;

final class MysqlOAuth2ClientStoreTest extends AbstractOAuth2ClientStoreTestCase
{
    protected const string DRIVER = 'mysql';
}
