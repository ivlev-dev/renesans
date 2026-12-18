<?php

declare(strict_types=1);

namespace Renesans\Dns;

final class TxtRecord
{
    /** @var list<string> */
    public readonly array $texts;

    /**
     * @param array<mixed>|string $texts
     */
    public function __construct(array|string $texts)
    {
        $list = \is_string($texts) ? [$texts] : $texts;
        $normalized = [];

        foreach ($list as $text) {
            if (!\is_string($text)) {
                throw new \InvalidArgumentException('TXT chunks must be strings');
            }

            $normalized[] = $text;
        }

        $this->texts = $normalized;
    }
}
