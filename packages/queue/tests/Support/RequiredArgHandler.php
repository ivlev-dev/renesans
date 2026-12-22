<?php

declare(strict_types=1);

namespace Renesans\Queue\Tests\Support;

use Renesans\Queue\JobHandlerInterface;
use Renesans\Queue\QueueMessage;

final class RequiredArgHandler implements JobHandlerInterface
{
    public function __construct(private readonly string $required)
    {
    }

    public function required(): string
    {
        return $this->required;
    }

    public function handle(array $payload, QueueMessage $message): mixed
    {
        return null;
    }
}
