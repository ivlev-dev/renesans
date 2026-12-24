<?php

declare(strict_types=1);

namespace Renesans\Reflection\Tests\Fixtures;

interface FixtureInterface
{
    public function interfaceMethod(int $x): string;
}

interface SimpleA
{
}

interface SimpleB
{
}

trait FixtureTrait
{
    public int $traitProp = 5;

    public function traitMethod(): void
    {
    }
}

abstract class BaseFixture implements FixtureInterface
{
    public const DEFAULT_LABEL = 'base';

    protected int $parentProp = 1;

    public string $overridden = 'parent';

    private string $parentPrivateProp = 'secret';

    public function __construct(
        protected string $baseArg = 'x',
    ) {
    }

    public function interfaceMethod(int $x): string
    {
        return (string) $x;
    }

    public function parentMethod(?self $other = null): static
    {
        return $this;
    }

    public function parentPrivateValue(): string
    {
        return $this->parentPrivateProp;
    }

    public function overriddenMethod(): string
    {
        $this->parentPrivate();

        return 'parent';
    }

    protected function parentProtected(): void
    {
    }

    private function parentPrivate(): void
    {
    }
}

#[MarkerAttribute('first', 1)]
#[MarkerAttribute(name: 'second', priority: 2, extra: FixtureStatus::Active)]
final class ChildFixture extends BaseFixture
{
    use FixtureTrait;

    public string $overridden = 'child';

    public function overriddenMethod(): string
    {
        return 'child';
    }
}

abstract class AbstractFixture
{
}

final class FinalFixture
{
}

class PlainFixture
{
    #[AnotherAttribute('one')]
    #[AnotherAttribute(value: 'two')]
    public string $plain = 'plain';
}

class EmptiedFixture
{
}

class TypesFixture
{
    public const SOME_CONST = 42;

    public ?string $nullableProperty = null;

    /**
     * @param array<array-key, mixed> $a
     * @param iterable<array-key, mixed> $it
     */
    public function builtins(
        int $i,
        string $s,
        bool $b,
        float $f,
        array $a,
        object $o,
        callable $c,
        iterable $it,
        mixed $m,
        ?string $nullable,
    ): void {
    }

    public function classes(SimpleA $a, ?SimpleB $b = null): SimpleA
    {
        return $a;
    }

    public function union(SimpleA|SimpleB|null $value): SimpleA|SimpleB
    {
        return $value ?? throw new \InvalidArgumentException('Value is required');
    }

    public function intersection(SimpleA&SimpleB $value): SimpleA&SimpleB
    {
        return $value;
    }

    public function relatives(self $self): static
    {
        return $this;
    }

    public function variadic(string $head, int ...$rest): void
    {
    }

    public function optional(int $a, int $b = 10, ?string $c = null): void
    {
    }

    /**
     * @param array<array-key, mixed> $arr
     */
    public function defaults(
        int $int = 1,
        string $str = 'abc',
        array $arr = ['a' => 1],
        FixtureStatus $status = FixtureStatus::Inactive,
        int $const = self::SOME_CONST,
    ): void {
    }

    public function attributeParams(#[MarkerAttribute('p', priority: 4)] string $tag): void
    {
    }

    #[MarkerAttribute('method', priority: 7)]
    public function attributedMethod(): void
    {
    }

    /**
     * @return array<array-key, mixed>
     */
    public function &returnsReference(): array
    {
        static $data = [];

        return $data;
    }
}

class PromotedFixture
{
    /**
     * @param array<array-key, mixed> $options
     */
    public function __construct(
        #[MarkerAttribute('promoted')]
        public readonly string $id,
        public int $count = 3,
        protected ?string $label = null,
        private array $options = ['a' => true],
        public FixtureStatus $status = FixtureStatus::Active,
    ) {
    }

    /**
     * @return array<array-key, mixed>
     */
    public function options(): array
    {
        return $this->options;
    }
}

class ParentTypeFixture extends BaseFixture
{
    public ?self $selfProperty = null;

    public function parentType(): parent
    {
        return $this;
    }

    public function parentParam(parent $value): void
    {
    }
}

enum FixtureSuit: string
{
    case Hearts = 'H';
    case Spades = 'S';

    public function color(): string
    {
        return 'red';
    }
}
