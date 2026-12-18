<?php

declare(strict_types=1);

namespace Renesans\Dns;

final class Question
{
    public readonly DnsName $name;

    public readonly int $type;

    public readonly int $class;

    public function __construct(
        DnsName|string $name,
        RecordType|int $type = RecordType::A,
        RecordClass|int $class = RecordClass::IN,
    ) {
        $this->name = $name instanceof DnsName ? $name : new DnsName($name);
        $this->type = $type instanceof RecordType ? $type->value : $type;
        $this->class = $class instanceof RecordClass ? $class->value : $class;

        if ($this->type < 0 || $this->type > 65535) {
            throw new \InvalidArgumentException('Question type must be between 0 and 65535');
        }

        if ($this->class < 0 || $this->class > 65535) {
            throw new \InvalidArgumentException('Question class must be between 0 and 65535');
        }
    }
}
