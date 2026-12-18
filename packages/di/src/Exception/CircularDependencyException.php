<?php

declare(strict_types=1);

namespace Renesans\DI\Exception;

class CircularDependencyException extends DIException
{
    /** @var list<string> */
    private readonly array $chain;

    /**
     * @param list<string> $chain
     */
    public function __construct(array $chain, string $message = '')
    {
        $this->chain = $chain;
        parent::__construct(
            $message !== '' ? $message : 'Circular dependency detected: ' . implode(' -> ', $this->chain),
        );
    }

    /**
     * @return list<string>
     */
    public function getChain(): array
    {
        return $this->chain;
    }
}
