<?php

declare(strict_types=1);

namespace Renesans\Reflection;

use Renesans\Reflection\Exception\MetadataException;

final class TypeMetadata
{
    /** @var list<string> */
    private const NON_CLASS_NAMES = ['mixed', 'void', 'never', 'null', 'false', 'true', 'self', 'parent', 'static'];

    /**
     * @param 'named'|'union'|'intersection' $kind
     * @param list<TypeMetadata> $members
     */
    public function __construct(
        public readonly string $kind,
        public readonly ?string $name,
        public readonly bool $isBuiltin,
        public readonly bool $allowsNull,
        public readonly array $members = [],
    ) {
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function isClass(): bool
    {
        if ($this->kind !== 'named' || $this->isBuiltin || $this->name === null) {
            return false;
        }

        return !in_array($this->name, self::NON_CLASS_NAMES, true);
    }

    /**
     * @return list<string>
     */
    public function getClassNames(): array
    {
        if ($this->kind === 'named') {
            if ($this->name === null || $this->isBuiltin) {
                return [];
            }

            if (in_array($this->name, ['mixed', 'void', 'never', 'null', 'false', 'true'], true)) {
                return [];
            }

            return [$this->name];
        }

        $names = [];
        foreach ($this->members as $member) {
            foreach ($member->getClassNames() as $name) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * @return array{kind: string, name: ?string, isBuiltin: bool, allowsNull: bool, members: list<array<string, mixed>>}
     */
    public function toArray(): array
    {
        $members = [];
        foreach ($this->members as $member) {
            $members[] = $member->toArray();
        }

        return [
            'kind' => $this->kind,
            'name' => $this->name,
            'isBuiltin' => $this->isBuiltin,
            'allowsNull' => $this->allowsNull,
            'members' => $members,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    private const MAX_DEPTH = 256;

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return self::fromArrayAtDepth($data, 0);
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function fromArrayAtDepth(array $data, int $depth): self
    {
        if ($depth > self::MAX_DEPTH) {
            throw new MetadataException('TypeMetadata is nested too deeply');
        }

        $kind = $data['kind'] ?? null;
        if ($kind !== 'named' && $kind !== 'union' && $kind !== 'intersection') {
            throw new MetadataException('Invalid TypeMetadata kind');
        }

        $name = $data['name'] ?? null;
        if ($name !== null && !is_string($name)) {
            throw new MetadataException('Invalid TypeMetadata name');
        }

        if ($kind === 'named' && ($name === null || $name === '')) {
            throw new MetadataException('Invalid TypeMetadata name');
        }

        if ($kind !== 'named' && $name !== null) {
            throw new MetadataException('Invalid TypeMetadata name');
        }

        $isBuiltin = $data['isBuiltin'] ?? false;
        if (!is_bool($isBuiltin)) {
            throw new MetadataException('Invalid TypeMetadata isBuiltin');
        }

        $allowsNull = $data['allowsNull'] ?? false;
        if (!is_bool($allowsNull)) {
            throw new MetadataException('Invalid TypeMetadata allowsNull');
        }

        $membersData = $data['members'] ?? [];
        if (!is_array($membersData)) {
            throw new MetadataException('Invalid TypeMetadata members');
        }

        if ($kind === 'named' && $membersData !== []) {
            throw new MetadataException('Invalid TypeMetadata members');
        }

        if ($kind !== 'named' && $membersData === []) {
            throw new MetadataException('Invalid TypeMetadata members');
        }

        $members = [];
        foreach ($membersData as $memberData) {
            if (!is_array($memberData)) {
                throw new MetadataException('Invalid TypeMetadata member');
            }
            $members[] = self::fromArrayAtDepth($memberData, $depth + 1);
        }

        return new self(
            $kind,
            $name,
            $isBuiltin,
            $allowsNull,
            $members,
        );
    }
}
