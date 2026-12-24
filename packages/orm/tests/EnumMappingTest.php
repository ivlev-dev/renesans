<?php

declare(strict_types=1);

namespace Renesans\Orm\Tests;

require_once __DIR__ . '/TestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Orm\QueryBuilder;
use Renesans\Orm\Tests\Fixtures\EnumRecord;
use Renesans\Orm\Tests\Fixtures\RecordPriority;
use Renesans\Orm\Tests\Fixtures\RecordStatus;

final class EnumMappingTest extends TestCase
{
    #[Test]
    public function itPersistsQueriesAndHydratesBackedEnums(): void
    {
        $this->runCoroutine(function (): void {
            $em = $this->createManager([EnumRecord::class]);
            $record = new EnumRecord(RecordStatus::Published, RecordPriority::High);
            $em->persist($record);
            $em->flush();
            $id = $record->getId();
            self::assertNotNull($id);

            $raw = $em->getConnection()->query(
                'SELECT status, priority FROM enum_records WHERE id = ?',
                [$id],
            )->first();
            self::assertIsArray($raw);
            self::assertArrayHasKey('status', $raw);
            self::assertArrayHasKey('priority', $raw);
            self::assertSame('published', $raw['status']);
            self::assertSame(2, (int) $raw['priority']);

            $em->clear();
            $loaded = $em->find(EnumRecord::class, $id);
            self::assertInstanceOf(EnumRecord::class, $loaded);
            self::assertSame(RecordStatus::Published, $loaded->getStatus());
            self::assertSame(RecordPriority::High, $loaded->getPriority());

            $byCriteria = $em->findBy(EnumRecord::class, ['status' => RecordStatus::Published]);
            self::assertCount(1, $byCriteria);
            self::assertSame($loaded, $byCriteria[0]);

            $byList = $em->findBy(EnumRecord::class, [
                'status' => [RecordStatus::Draft, RecordStatus::Published],
                'priority' => RecordPriority::High,
            ]);
            self::assertCount(1, $byList);

            $byQuery = (new QueryBuilder($em, EnumRecord::class, 'e'))
                ->where('e.status = ?', RecordStatus::Published)
                ->andWhere('e.priority = ?', RecordPriority::High)
                ->getResult();
            self::assertCount(1, $byQuery);
            self::assertSame($loaded, $byQuery[0]);

            $byQueryCriteria = (new QueryBuilder($em, EnumRecord::class, 'e'))
                ->whereCriteria(['status' => RecordStatus::Published])
                ->getResult();
            self::assertCount(1, $byQueryCriteria);

            $rows = (new QueryBuilder($em, EnumRecord::class, 'e'))
                ->whereCriteria(['status' => RecordStatus::Published])
                ->getArrayResult();
            self::assertCount(1, $rows);
            self::assertSame(RecordStatus::Published, $rows[0]['status']);
            self::assertSame(RecordPriority::High, $rows[0]['priority']);

            $loaded->setStatus(RecordStatus::Draft);
            $loaded->setPriority(RecordPriority::Low);
            $em->flush();

            $updated = $em->getConnection()->query(
                'SELECT status, priority FROM enum_records WHERE id = ?',
                [$id],
            )->first();
            self::assertIsArray($updated);
            self::assertArrayHasKey('status', $updated);
            self::assertArrayHasKey('priority', $updated);
            self::assertSame('draft', $updated['status']);
            self::assertSame(1, (int) $updated['priority']);

            $em->clear();
            $reloaded = $em->find(EnumRecord::class, $id);
            self::assertInstanceOf(EnumRecord::class, $reloaded);
            self::assertSame(RecordStatus::Draft, $reloaded->getStatus());
            self::assertSame(RecordPriority::Low, $reloaded->getPriority());
            self::assertSame([], $em->findBy(EnumRecord::class, ['status' => RecordStatus::Published]));
        });
    }
}
