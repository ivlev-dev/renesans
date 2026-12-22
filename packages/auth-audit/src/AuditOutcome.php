<?php

declare(strict_types=1);

namespace Renesans\Auth\Audit;

final class AuditOutcome
{
    public const string SUCCESS = 'success';
    public const string FAILURE = 'failure';
    public const string DENIED = 'denied';

    private function __construct()
    {
    }
}
