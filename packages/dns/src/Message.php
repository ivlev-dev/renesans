<?php

declare(strict_types=1);

namespace Renesans\Dns;

final class Message
{
    /**
     * @param list<Question> $questions
     * @param list<ResourceRecord> $answers
     * @param list<ResourceRecord> $authorities
     * @param list<ResourceRecord> $additionals
     */
    public function __construct(
        public int $id = 0,
        public bool $qr = false,
        public int $opcode = 0,
        public bool $aa = false,
        public bool $tc = false,
        public bool $rd = false,
        public bool $ra = false,
        public int $rcode = 0,
        public array $questions = [],
        public array $answers = [],
        public array $authorities = [],
        public array $additionals = [],
    ) {
    }

    public static function query(
        DnsName|string $name,
        RecordType|int $type = RecordType::A,
        bool $rd = true,
        ?int $id = null,
    ): self {
        $nameObject = $name instanceof DnsName ? $name : new DnsName($name);
        $typeValue = $type instanceof RecordType ? $type->value : $type;
        $messageId = $id ?? \random_int(0, 65535);

        return new self(
            id: $messageId,
            qr: false,
            opcode: 0,
            rd: $rd,
            questions: [new Question($nameObject, $typeValue, RecordClass::IN)],
        );
    }

    public static function responseTo(
        self $query,
        Rcode|int $rcode = Rcode::NOERROR,
        bool $aa = false,
        bool $tc = false,
        bool $ra = false,
    ): self {
        return new self(
            id: $query->id,
            qr: true,
            opcode: $query->opcode,
            aa: $aa,
            tc: $tc,
            rd: $query->rd,
            ra: $ra,
            rcode: $rcode instanceof Rcode ? $rcode->value : $rcode,
            questions: $query->questions,
        );
    }

    public function isResponse(): bool
    {
        return $this->qr;
    }

    public function getRcode(): int
    {
        return $this->rcode;
    }
}
