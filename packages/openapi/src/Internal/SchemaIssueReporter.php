<?php

declare(strict_types=1);

namespace Renesans\OpenApi\Internal;

use Renesans\OpenApi\Exception\SchemaGenerationException;
use Renesans\OpenApi\SchemaDiagnostic;

/**
 * Collects schema generation diagnostics and enforces strict mode.
 *
 * @internal
 */
final class SchemaIssueReporter
{
    /** @var list<SchemaDiagnostic> */
    private array $diagnostics = [];

    public function __construct(private bool $strict = false)
    {
    }

    public function isStrict(): bool
    {
        return $this->strict;
    }

    public function setStrict(bool $strict): void
    {
        $this->strict = $strict;
    }

    /**
     * @return list<SchemaDiagnostic>
     */
    public function diagnostics(): array
    {
        return $this->diagnostics;
    }

    public function count(): int
    {
        return count($this->diagnostics);
    }

    /**
     * @return array<string, mixed>
     */
    public function unsupported(string $subject, string $message): array
    {
        if ($this->strict) {
            throw new SchemaGenerationException($message . ': ' . $subject);
        }

        $this->diagnostics[] = new SchemaDiagnostic($subject, $message);

        return [];
    }
}
