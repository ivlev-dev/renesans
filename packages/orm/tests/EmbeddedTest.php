<?php

declare(strict_types=1);

namespace Renesans\Orm\Tests;

require_once __DIR__ . '/TestCase.php';
require_once __DIR__ . '/Fixtures/RecordingConnection.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Orm\EntityManager;
use Renesans\Orm\Metadata\MetadataFactory;
use Renesans\Orm\SchemaTool;
use Renesans\Orm\Tests\Fixtures\Address;
use Renesans\Orm\Tests\Fixtures\Contact;
use Renesans\Orm\Tests\Fixtures\FakeConnection;
use Renesans\Orm\Tests\Fixtures\GeoPoint;
use Renesans\Orm\Tests\Fixtures\RecordingConnection;

final class EmbeddedTest extends TestCase
{
    #[Test]
    public function itMapsEmbeddedValueObjectPropertiesToPrefixedColumns(): void
    {
        $metadata = (new MetadataFactory())->getMetadata(Contact::class);

        self::assertSame('home_city', $metadata->getColumnName('home.city'));
        self::assertSame('home_postal', $metadata->getColumnName('home.zip'));
        self::assertSame('home_geo_lat', $metadata->getColumnName('home.geo.lat'));
        self::assertSame('home_geo_lng', $metadata->getColumnName('home.geo.lng'));
        self::assertSame('work_city', $metadata->getColumnName('work.city'));
        self::assertSame('work_postal', $metadata->getColumnName('work.zip'));
        self::assertSame('work_geo_lat', $metadata->getColumnName('work.geo.lat'));

        self::assertSame('home.city', $metadata->getPropertyNameByColumn('home_city'));
        self::assertSame('home.zip', $metadata->getPropertyNameByColumn('home_postal'));

        $city = $metadata->getProperty('home.city');
        self::assertNotNull($city);
        self::assertSame('string', $city->type);
        self::assertSame(100, $city->length);
        self::assertSame(Address::class, $city->declaringClass);

        $lat = $metadata->getProperty('home.geo.lat');
        self::assertNotNull($lat);
        self::assertSame('float', $lat->type);
        self::assertTrue($lat->nullable);
        self::assertSame(GeoPoint::class, $lat->declaringClass);
    }

    #[Test]
    public function itGeneratesEmbeddedColumnsInSchemaDdl(): void
    {
        $em = new EntityManager(new FakeConnection('sqlite'));
        $tool = new SchemaTool($em, [Contact::class]);
        $sql = $tool->getCreateSql()[0];

        self::assertStringContainsString('"home_city" VARCHAR(100)', $sql);
        self::assertStringContainsString('"home_postal" VARCHAR(20)', $sql);
        self::assertStringContainsString('"home_geo_lat" REAL', $sql);
        self::assertStringContainsString('"home_geo_lng" REAL', $sql);
        self::assertStringContainsString('"work_city" VARCHAR(100)', $sql);
        self::assertStringContainsString('"work_geo_lat" REAL', $sql);

        $definitions = $tool->getColumnDefinitions('contacts');
        self::assertArrayHasKey('home_city', $definitions);
        self::assertArrayHasKey('home_geo_lng', $definitions);
        self::assertArrayHasKey('work_postal', $definitions);
    }

    #[Test]
    public function itPersistsHydratesAndUpdatesEmbeddedValueObjects(): void
    {
        $this->runCoroutine(function (): void {
            $inner = $this->sqliteConnection();
            $connection = new RecordingConnection($inner);
            $em = $this->createManager([Contact::class], $connection);

            $contact = new Contact(
                'Alice',
                new Address('Moscow', '101000', new GeoPoint(55.75, 37.61)),
                new Address('SPb'),
            );
            $em->persist($contact);
            $em->flush();
            $id = $contact->getId();
            self::assertNotNull($id);

            $row = $inner->query(
                'SELECT home_city, home_postal, home_geo_lat, home_geo_lng, work_city, work_postal, work_geo_lat, work_geo_lng FROM contacts WHERE id = ?',
                [$id],
            )->first();
            self::assertNotNull($row);
            self::assertSame('Moscow', $row['home_city']);
            self::assertSame('101000', $row['home_postal']);
            self::assertSame(55.75, $row['home_geo_lat']);
            self::assertSame(37.61, $row['home_geo_lng']);
            self::assertSame('SPb', $row['work_city']);
            self::assertNull($row['work_postal']);
            self::assertNull($row['work_geo_lat']);
            self::assertNull($row['work_geo_lng']);

            $em->clear();
            $loaded = $em->find(Contact::class, $id);
            self::assertInstanceOf(Contact::class, $loaded);
            self::assertSame('Alice', $loaded->getName());

            $home = $loaded->getHome();
            self::assertInstanceOf(Address::class, $home);
            self::assertSame('Moscow', $home->getCity());
            self::assertSame('101000', $home->getZip());
            $geo = $home->getGeo();
            self::assertInstanceOf(GeoPoint::class, $geo);
            self::assertSame(55.75, $geo->getLat());
            self::assertSame(37.61, $geo->getLng());

            $work = $loaded->getWork();
            self::assertInstanceOf(Address::class, $work);
            self::assertSame('SPb', $work->getCity());
            self::assertNull($work->getZip());
            self::assertNull($work->getGeo());

            $loaded->getHome()?->setCity('Kazan');
            $connection->reset();
            $em->flush();
            self::assertCount(1, $connection->executed);
            $updateSql = $connection->executed[0]['sql'];
            self::assertStringContainsString('"home_city" = ?', $updateSql);
            self::assertStringNotContainsString('"work_city" = ?', $updateSql);

            $em->clear();
            $updated = $em->findBy(Contact::class, ['home.city' => 'Kazan']);
            self::assertCount(1, $updated);
            self::assertInstanceOf(Contact::class, $updated[0]);
            self::assertSame('Kazan', $updated[0]->getHome()?->getCity());
            self::assertSame('SPb', $updated[0]->getWork()?->getCity());

            $empty = new Contact('Bob');
            $em->persist($empty);
            $em->flush();
            $em->clear();
            $reloadedEmpty = $em->find(Contact::class, $empty->getId());
            self::assertInstanceOf(Contact::class, $reloadedEmpty);
            self::assertNull($reloadedEmpty->getHome());
            self::assertNull($reloadedEmpty->getWork());
        });
    }
}
