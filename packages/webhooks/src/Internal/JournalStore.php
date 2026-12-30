<?php

declare(strict_types=1);

namespace Renesans\Webhooks\Internal;

use Closure;
use JsonException;
use Renesans\Webhooks\Exception\WebhookStoreException;
use Throwable;

final class JournalStore
{
    private const int FORMAT = 1;

    /** @var array<string, mixed> */
    private array $state = [];

    private bool $loaded = false;

    private int $offset = 0;

    private int $lineCount = 0;

    private ?string $signature = null;

    private ?string $identity = null;

    /**
     * @param Closure(array<array-key, mixed>): array<string, mixed> $decodeLegacy
     * @param Closure(mixed): mixed $encodeValue
     * @param Closure(mixed): mixed $decodeValue
     */
    public function __construct(
        private readonly JournalFile $journal,
        private readonly string $type,
        private readonly Closure $decodeLegacy,
        private readonly Closure $encodeValue,
        private readonly Closure $decodeValue,
        private readonly int $compactAfterOps = 1000,
    ) {
        if ($this->compactAfterOps < 1) {
            throw new WebhookStoreException('Journal compaction threshold must be positive');
        }
    }

    public function path(): string
    {
        return $this->journal->path();
    }

    /**
     * @return array<string, mixed>
     */
    public function all(): array
    {
        $this->ensureFresh();

        return $this->state;
    }

    public function get(string $id): mixed
    {
        $this->ensureFresh();

        return $this->state[$id] ?? null;
    }

    public function put(string $id, mixed $value): void
    {
        $this->transact(static function (array &$state) use ($id, $value): null {
            $state[$id] = $value;

            return null;
        });
    }

    public function remove(string $id): bool
    {
        return $this->transact(static function (array &$state) use ($id): bool {
            if (!array_key_exists($id, $state)) {
                return false;
            }

            unset($state[$id]);

            return true;
        });
    }

    /**
     * @param callable(array<string, mixed>&): mixed $mutator
     */
    public function transact(callable $mutator): mixed
    {
        return $this->journal->withExclusive(function () use ($mutator): mixed {
            $this->syncLocked(true);
            $before = $this->state;
            $state = $this->state;
            $result = $mutator($state);
            $this->state = $state;
            $puts = [];
            $deletes = [];

            foreach ($state as $id => $value) {
                if (!array_key_exists($id, $before) || $before[$id] !== $value) {
                    $puts[$id] = $value;
                }
            }

            foreach ($before as $id => $unused) {
                if (!array_key_exists($id, $state)) {
                    $deletes[] = $id;
                }
            }

            if ($puts !== [] || $deletes !== []) {
                $this->appendChanges($puts, $deletes);

                if ($this->shouldCompact()) {
                    $this->compactLocked();
                }
            }

            return $result;
        });
    }

    public function compact(): void
    {
        $this->journal->withExclusive(function (): void {
            $this->syncLocked(true);
            $this->compactLocked();
        });
    }

    private function ensureFresh(): void
    {
        if (!$this->loaded) {
            $this->journal->withExclusive(function (): void {
                $this->syncLocked(true);
            });

            return;
        }

        $signature = $this->journal->signature();

        if ($signature === $this->signature) {
            return;
        }

        $this->journal->withExclusive(function (): void {
            if ($this->journal->signature() === $this->signature) {
                return;
            }

            $this->syncLocked(true);
        });
    }

    private function syncLocked(bool $exclusive): void
    {
        $signature = $this->journal->signature();
        $size = $this->journal->size();
        $identity = $this->journal->identity();

        if ($size === null) {
            $this->resetState(null, null, 0, 0);

            return;
        }

        if ($this->loaded && $signature === $this->signature) {
            return;
        }

        if (
            $this->loaded
            && $this->identity === $identity
            && $exclusive
            && $size >= $this->offset
            && $this->offset > 0
        ) {
            if ($size === $this->offset) {
                $this->signature = $signature;

                return;
            }

            $this->applyDeltaLocked($size, $signature, $identity);

            return;
        }

        $this->loadFullLocked($exclusive);
    }

    private function resetState(?string $signature, ?string $identity, int $offset, int $lineCount): void
    {
        $this->state = [];
        $this->loaded = true;
        $this->offset = $offset;
        $this->lineCount = $lineCount;
        $this->signature = $signature;
        $this->identity = $identity;
    }

    private function loadFullLocked(bool $exclusive): void
    {
        $raw = $this->journal->readRaw();

        if (trim($raw) === '') {
            $this->resetState($this->journal->signature(), $this->journal->identity(), 0, 0);

            return;
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $decoded = null;
        }

        if ($decoded !== null) {
            if (!is_array($decoded)) {
                throw new WebhookStoreException('Invalid JSON store ' . $this->journal->path() . ': expected object');
            }

            if (array_key_exists('op', $decoded)) {
                $state = [];
                $this->parseJournalLine($decoded, $state, 1);

                $this->state = $state;

                if ($exclusive && substr($raw, -1) !== "\n") {
                    $this->journal->appendLine('');
                    $raw .= "\n";
                }

                $this->loaded = true;
                $this->offset = strlen($raw);
                $this->lineCount = 1;
                $this->signature = $this->journal->signature();
                $this->identity = $this->journal->identity();

                return;
            }

            $decodeLegacy = $this->decodeLegacy;
            $state = $decodeLegacy($decoded);

            if ($exclusive) {
                $this->state = $state;
                $this->compactLocked();
            } else {
                $this->state = $state;
                $this->loaded = true;
            }

            return;
        }

        [$state, $lineCount, $validOffset] = $this->parseJournalText($raw, []);

        if ($exclusive && $validOffset < strlen($raw)) {
            $this->journal->truncate($validOffset);
        }

        $this->state = $state;
        $this->loaded = true;
        $this->offset = $validOffset;
        $this->lineCount = $lineCount;
        $this->signature = $this->journal->signature();
        $this->identity = $this->journal->identity();
    }

    private function applyDeltaLocked(int $size, ?string $signature, ?string $identity): void
    {
        $raw = $this->journal->readFrom($this->offset);

        if ($raw !== '') {
            [$delta, $deltaLines, $validDelta] = $this->parseJournalText($raw, $this->state);
            $this->state = $delta;
            $this->lineCount += $deltaLines;

            if ($validDelta < strlen($raw)) {
                $this->journal->truncate($this->offset + $validDelta);
                $signature = $this->journal->signature();
                $identity = $this->journal->identity();
            }

            $this->offset += $validDelta;
        }

        $this->signature = $signature ?? $this->journal->signature();
        $this->identity = $identity ?? $this->journal->identity();
    }

    /**
     * @param array<string, mixed> $initial
     * @return array{0: array<string, mixed>, 1: int, 2: int}
     */
    private function parseJournalText(string $raw, array $initial): array
    {
        $state = $initial;
        $length = strlen($raw);
        $offset = 0;
        $lineNumber = $this->lineCount;
        $lineCount = 0;
        $validOffset = 0;
        $seenLine = $initial !== [];

        while ($offset < $length) {
            $newline = strpos($raw, "\n", $offset);

            if ($newline === false) {
                $line = substr($raw, $offset);
                $lineEnd = $length;
                $hasNewline = false;
            } else {
                $line = substr($raw, $offset, $newline - $offset);
                $lineEnd = $newline + 1;
                $hasNewline = true;
            }

            $trimmed = trim($line);

            if ($trimmed === '') {
                $offset = $lineEnd;
                $validOffset = $lineEnd;

                continue;
            }

            $lineNumber++;
            $isTail = !$hasNewline && $lineEnd === $length;

            try {
                $decoded = json_decode($trimmed, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $error) {
                if ($isTail && $seenLine) {
                    break;
                }

                if (!$seenLine) {
                    throw new WebhookStoreException(
                        'Invalid JSON store ' . $this->journal->path() . ': ' . $error->getMessage(),
                        0,
                        $error,
                    );
                }

                throw new WebhookStoreException(
                    sprintf('Corrupt webhook %s journal at line %d: %s', $this->type, $lineNumber, $error->getMessage()),
                    0,
                    $error,
                );
            }

            if (!is_array($decoded) || !isset($decoded['op']) || !is_string($decoded['op'])) {
                if ($isTail && $seenLine) {
                    break;
                }

                if (!$seenLine) {
                    throw new WebhookStoreException(
                        'Invalid JSON store ' . $this->journal->path() . ': journal entry must be a JSON object',
                    );
                }

                throw new WebhookStoreException(
                    sprintf('Corrupt webhook %s journal at line %d: malformed entry', $this->type, $lineNumber),
                );
            }

            try {
                $this->parseJournalLine($decoded, $state, $lineNumber);
            } catch (WebhookStoreException $error) {
                if (!$seenLine) {
                    throw $error;
                }

                throw new WebhookStoreException(
                    sprintf('Corrupt webhook %s journal at line %d: %s', $this->type, $lineNumber, $error->getMessage()),
                    0,
                    $error,
                );
            } catch (Throwable $error) {
                throw new WebhookStoreException(
                    sprintf('Corrupt webhook %s journal at line %d: %s', $this->type, $lineNumber, $error->getMessage()),
                    0,
                    $error,
                );
            }

            $seenLine = true;
            $lineCount++;
            $offset = $lineEnd;
            $validOffset = $lineEnd;
        }

        return [$state, $lineCount, $validOffset];
    }

    /**
     * @param array<array-key, mixed> $decoded
     * @param array<string, mixed> $state
     */
    private function parseJournalLine(array $decoded, array &$state, int $lineNumber): void
    {
        $op = $decoded['op'] ?? null;

        if ($op === 'meta') {
            $format = $decoded['format'] ?? null;
            $type = $decoded['type'] ?? null;

            if ($format !== self::FORMAT || $type !== $this->type) {
                throw new WebhookStoreException(
                    sprintf('Unsupported webhook %s journal metadata at line %d', $this->type, $lineNumber),
                );
            }

            return;
        }

        if ($op === 'put') {
            $id = $decoded['id'] ?? null;

            if (!is_string($id) || $id === '' || !array_key_exists('value', $decoded)) {
                throw new WebhookStoreException('Journal put entry requires string id and value');
            }

            $decodeValue = $this->decodeValue;
            $state[$id] = $decodeValue($decoded['value']);

            return;
        }

        if ($op === 'delete') {
            $id = $decoded['id'] ?? null;

            if (!is_string($id) || $id === '') {
                throw new WebhookStoreException('Journal delete entry requires string id');
            }

            unset($state[$id]);

            return;
        }

        throw new WebhookStoreException('Unknown journal operation: ' . var_export($op, true));
    }

    /**
     * @param array<string, mixed> $puts
     * @param list<string> $deletes
     */
    private function appendChanges(array $puts, array $deletes): void
    {
        $added = 0;

        if ($this->journal->size() === null || $this->journal->size() === 0) {
            $this->journal->appendLine($this->metaLine());
            $added++;
        }

        foreach ($puts as $id => $value) {
            $this->journal->appendLine($this->putLine($id, $value));
            $added++;
        }

        foreach ($deletes as $id) {
            $this->journal->appendLine($this->deleteLine($id));
            $added++;
        }

        $this->lineCount += $added;
        $this->offset = $this->journal->size() ?? 0;
        $this->signature = $this->journal->signature();
        $this->identity = $this->journal->identity();
    }

    private function shouldCompact(): bool
    {
        if ($this->lineCount >= $this->compactAfterOps) {
            return true;
        }

        return $this->lineCount > max(64, count($this->state) * 4);
    }

    private function compactLocked(): void
    {
        $lines = [$this->metaLine()];
        $state = $this->state;
        ksort($state, SORT_STRING);

        foreach ($state as $id => $value) {
            $lines[] = $this->putLine($id, $value);
        }

        $this->journal->replaceLines($lines);
        $this->offset = $this->journal->size() ?? 0;
        $this->lineCount = count($lines);
        $this->signature = $this->journal->signature();
        $this->identity = $this->journal->identity();
    }

    private function metaLine(): string
    {
        try {
            return json_encode(
                ['op' => 'meta', 'format' => self::FORMAT, 'type' => $this->type],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            );
        } catch (JsonException $error) {
            throw new WebhookStoreException('Unable to encode journal metadata: ' . $error->getMessage(), 0, $error);
        }
    }

    private function putLine(string $id, mixed $value): string
    {
        $encodeValue = $this->encodeValue;

        try {
            return json_encode(
                ['op' => 'put', 'id' => $id, 'value' => $encodeValue($value)],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            );
        } catch (JsonException $error) {
            throw new WebhookStoreException('Unable to encode journal entry: ' . $error->getMessage(), 0, $error);
        }
    }

    private function deleteLine(string $id): string
    {
        try {
            return json_encode(
                ['op' => 'delete', 'id' => $id],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            );
        } catch (JsonException $error) {
            throw new WebhookStoreException('Unable to encode journal entry: ' . $error->getMessage(), 0, $error);
        }
    }
}
