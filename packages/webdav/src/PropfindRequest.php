<?php

declare(strict_types=1);

namespace Renesans\WebDav;

final readonly class PropfindRequest
{
    public const MODE_PROP = 'prop';
    public const MODE_ALLPROP = 'allprop';
    public const MODE_PROPNAME = 'propname';

    /**
     * @param list<PropertyName> $properties
     */
    public function __construct(
        public string $mode = self::MODE_ALLPROP,
        public array $properties = [],
    ) {
    }

    public function isAllprop(): bool
    {
        return $this->mode === self::MODE_ALLPROP;
    }

    public function isPropname(): bool
    {
        return $this->mode === self::MODE_PROPNAME;
    }
}
