<?php

declare(strict_types=1);

namespace Renesans\Serializer\Streaming;

interface StreamDecoderInterface
{
    /**
     * @return iterable<int, mixed>
     */
    public function decode(mixed $source): iterable;
}
