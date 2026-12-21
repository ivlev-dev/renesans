<?php

declare(strict_types=1);

namespace Renesans\WebSocket\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\WebSocket\Hub\InMemoryPresenceStore;

final class PresenceTest extends TestCase
{
    #[Test]
    public function inMemoryStoreReturnsSnapshotsAndDeduplicatesParticipants(): void
    {
        $store = new InMemoryPresenceStore();

        $store->join('chat', 'u1', ['name' => 'Alice', 'roles' => ['admin']]);
        $store->join('chat', 'u1', ['name' => 'Alice Updated', 'roles' => ['admin']]);
        $store->join('chat', 'u2', ['name' => 'Bob']);
        $store->join('other', 'u3', ['name' => 'Carol']);

        self::assertSame(
            [
                'u1' => ['name' => 'Alice Updated', 'roles' => ['admin']],
                'u2' => ['name' => 'Bob'],
            ],
            $store->snapshot('chat'),
        );

        $snapshot = $store->snapshot('chat');
        $snapshot['u1']['name'] = 'Tampered';
        unset($snapshot['u2']);
        self::assertSame('Alice Updated', $store->snapshot('chat')['u1']['name']);
        self::assertArrayHasKey('u2', $store->snapshot('chat'));

        $store->update('chat', 'u2', ['name' => 'Bobby']);
        self::assertSame(['name' => 'Bobby'], $store->snapshot('chat')['u2']);

        $store->leave('chat', 'u1');
        self::assertSame(['u2' => ['name' => 'Bobby']], $store->snapshot('chat'));

        $store->leave('chat', 'u2');
        self::assertSame([], $store->snapshot('chat'));
        self::assertSame(['u3' => ['name' => 'Carol']], $store->snapshot('other'));

        $store->leave('missing', 'nobody');
        self::assertSame([], $store->snapshot('missing'));
    }
}
