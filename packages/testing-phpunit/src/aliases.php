<?php

declare(strict_types=1);

/**
 * BC-алиасы публичных имён Renesans\Testing\* для PHPUnit-хелперов,
 * вынесенных в отдельный пакет renesans/testing-phpunit (namespace Renesans\Testing\PhpUnit).
 */

use Renesans\Testing\PhpUnit\FakeHttpClient;
use Renesans\Testing\PhpUnit\FakeMailer;
use Renesans\Testing\PhpUnit\MailerTester;
use Renesans\Testing\PhpUnit\ResponseAssertions;

$aliases = [
    ResponseAssertions::class => 'Renesans\\Testing\\ResponseAssertions',
    MailerTester::class => 'Renesans\\Testing\\MailerTester',
    FakeMailer::class => 'Renesans\\Testing\\FakeMailer',
    FakeHttpClient::class => 'Renesans\\Testing\\FakeHttpClient',
];

foreach ($aliases as $original => $alias) {
    if (!class_exists($alias, false)) {
        class_alias($original, $alias);
    }
}
