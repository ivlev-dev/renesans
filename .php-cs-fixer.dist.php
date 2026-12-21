<?php

declare(strict_types=1);

$finder = PhpCsFixer\Finder::create()
    ->in([
        __DIR__ . '/src',
        __DIR__ . '/packages',
        __DIR__ . '/skeleton/src',
        __DIR__ . '/skeleton/tests',
        __DIR__ . '/tests',
        __DIR__ . '/benchmarks/src',
    ])
    ->exclude(['vendor'])
    ->name('*.php');

return (new PhpCsFixer\Config())
    ->setRules([
        '@PSR12' => true,
    ])
    ->setFinder($finder)
    ->setUsingCache(false)
    ->setUnsupportedPhpVersionAllowed(true);
