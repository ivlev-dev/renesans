<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Odm\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Renesans\MongoDb\Odm\ClassMetadata;
use Renesans\MongoDb\Odm\Exception\OdmException;
use Renesans\MongoDb\Odm\Internal\DocumentMapper;
use Renesans\MongoDb\Odm\MetadataFactory;
use Renesans\MongoDb\Odm\Tests\Fixtures\EmbeddedDoc;
use Renesans\MongoDb\Odm\Tests\Fixtures\Profile;
use Renesans\MongoDb\Odm\Tests\Fixtures\User;

final class CriteriaMappingTest extends TestCase
{
    private MetadataFactory $factory;

    private DocumentMapper $mapper;

    private ClassMetadata $userMetadata;

    private ClassMetadata $embeddedMetadata;

    protected function setUp(): void
    {
        $this->factory = new MetadataFactory();
        $this->mapper = new DocumentMapper($this->factory);
        $this->userMetadata = $this->factory->getMetadata(User::class);
        $this->embeddedMetadata = $this->factory->getMetadata(EmbeddedDoc::class);
    }

    #[Test]
    public function itMapsWhitelistedConditionOperatorsAndLogicalBranches(): void
    {
        $profile = (new ReflectionClass(Profile::class))->newInstanceWithoutConstructor();
        $profile->id = 'profile-1';

        $mapped = $this->mapper->mapCriteria($this->userMetadata, [
            'id' => ['$in' => ['user-1', 'user-2']],
            'name' => ['$regex' => '^A', '$options' => 'i'],
            'age' => ['$gte' => 18, '$lt' => 65],
            'email' => ['$ne' => null],
            'createdAt' => ['$exists' => true, '$type' => 'date'],
            'profile' => ['$in' => [$profile]],
            'posts' => ['$size' => 2],
            '$or' => [
                ['name' => 'Bob'],
                ['$and' => [
                    ['age' => ['$lte' => 40]],
                    ['email' => ['$eq' => 'bob@example.com']],
                ]],
            ],
            '$nor' => [['profile' => null]],
        ]);

        self::assertSame([
            '_id' => ['$in' => ['user-1', 'user-2']],
            'name' => ['$regex' => '^A', '$options' => 'i'],
            'age_years' => ['$gte' => 18, '$lt' => 65],
            'email' => ['$ne' => null],
            'createdAt' => ['$exists' => true, '$type' => 'date'],
            'profile' => ['$in' => ['profile-1']],
            'post_ids' => ['$size' => 2],
            '$or' => [
                ['name' => 'Bob'],
                ['$and' => [
                    ['age_years' => ['$lte' => 40]],
                    ['email' => ['$eq' => 'bob@example.com']],
                ]],
            ],
            '$nor' => [['profile' => null]],
        ], $mapped);
    }

    #[Test]
    public function itKeepsScalarsAndDollarFreeArraysAsLiteralValues(): void
    {
        $mapped = $this->mapper->mapCriteria($this->embeddedMetadata, [
            'optional' => null,
            'data' => ['nested' => 'value', 'list' => ['a', 'b']],
            'meta' => ['tags' => ['one']],
        ]);

        self::assertSame([
            'optional' => null,
            'data' => ['nested' => 'value', 'list' => ['a', 'b']],
            'meta' => ['tags' => ['one']],
        ], $mapped);
    }

    #[Test]
    public function itResolvesDottedPathsAndRawFieldNamesThroughMetadata(): void
    {
        $mapped = $this->mapper->mapCriteria($this->embeddedMetadata, [
            'data.nested.key' => 'value',
            'id' => 'embedded-1',
        ]);

        self::assertSame(['data.nested.key' => 'value', '_id' => 'embedded-1'], $mapped);

        $byRawField = $this->mapper->mapCriteria($this->userMetadata, [
            'age_years' => ['$gte' => 21],
            'post_ids' => ['$size' => 1],
        ]);

        self::assertSame(['age_years' => ['$gte' => 21], 'post_ids' => ['$size' => 1]], $byRawField);
    }

    #[Test]
    public function itRejectsServerSideOperatorsOnTopLevel(): void
    {
        foreach (['$where', '$expr', '$function', '$accumulator', '$jsonSchema'] as $operator) {
            $exception = $this->captureCriteriaException($this->userMetadata, [$operator => 'sleep(5000)']);

            self::assertStringContainsString($operator, $exception->getMessage());
        }
    }

    #[Test]
    public function itRejectsUnknownTopLevelDollarKey(): void
    {
        $exception = $this->captureCriteriaException($this->userMetadata, ['$unknown' => 1]);

        self::assertStringContainsString('$unknown', $exception->getMessage());
    }

    #[Test]
    public function itRejectsServerSideOperatorsInsideLogicalBranches(): void
    {
        $exception = $this->captureCriteriaException($this->userMetadata, [
            '$or' => [['$where' => 'sleep(5000)'], ['name' => 'Bob']],
        ]);

        self::assertStringContainsString('$where', $exception->getMessage());

        $nested = $this->captureCriteriaException($this->userMetadata, [
            '$and' => [['$nor' => [['$expr' => ['$gt' => [1, 2]]]]]],
        ]);

        self::assertStringContainsString('$expr', $nested->getMessage());
    }

    #[Test]
    public function itRejectsLogicalBranchesThatAreNotDocuments(): void
    {
        $this->expectException(OdmException::class);
        $this->mapper->mapCriteria($this->userMetadata, ['$and' => ['sleep(5000)']]);
    }

    #[Test]
    public function itRejectsEmptyLogicalBranchList(): void
    {
        $this->expectException(OdmException::class);
        $this->mapper->mapCriteria($this->userMetadata, ['$or' => []]);
    }

    #[Test]
    public function itRejectsConditionOperatorsOutsideWhitelist(): void
    {
        $cases = [
            '$elemMatch' => ['age' => ['$elemMatch' => ['$gt' => 1]]],
            '$mod' => ['age' => ['$mod' => [4, 0]]],
            '$not' => ['age' => ['$not' => ['$gt' => 5]]],
            '$all' => ['posts' => ['$all' => ['a']]],
            '$text' => ['name' => ['$text' => 'search']],
            '$where' => ['name' => ['$where' => 'this.x > 1']],
            '$expr' => ['name' => ['$expr' => true]],
        ];

        foreach ($cases as $operator => $criteria) {
            $exception = $this->captureCriteriaException($this->userMetadata, $criteria);

            self::assertStringContainsString($operator, $exception->getMessage());
        }
    }

    #[Test]
    public function itRejectsOperatorsNestedInsideOperatorOperands(): void
    {
        $exception = $this->captureCriteriaException($this->userMetadata, [
            'email' => ['$in' => [['$exists' => true]]],
        ]);

        self::assertStringContainsString('$exists', $exception->getMessage());
    }

    #[Test]
    public function itRejectsValuesMixingOperatorsWithLiteralKeys(): void
    {
        $this->expectException(OdmException::class);
        $this->mapper->mapCriteria($this->userMetadata, ['email' => ['$ne' => null, 'raw' => 'value']]);
    }

    #[Test]
    public function itRejectsOperatorsNestedInsideLiteralDocumentValues(): void
    {
        $exception = $this->captureCriteriaException($this->embeddedMetadata, [
            'data' => ['nested' => ['$where' => 'sleep(5000)']],
        ]);

        self::assertStringContainsString('$where', $exception->getMessage());
    }

    #[Test]
    public function itRejectsUnknownCriteriaFields(): void
    {
        $exception = $this->captureCriteriaException($this->userMetadata, ['external' => 'kept']);

        self::assertStringContainsString('external', $exception->getMessage());

        $nested = $this->captureCriteriaException($this->userMetadata, ['secret.value' => 'kept']);

        self::assertStringContainsString('secret.value', $nested->getMessage());
    }

    #[Test]
    public function itRejectsCriteriaKeysContainingDollarInsidePath(): void
    {
        $exception = $this->captureCriteriaException($this->userMetadata, ['profile.$where' => 'x']);

        self::assertStringContainsString('must not contain "$"', $exception->getMessage());
    }

    #[Test]
    public function itRejectsCriteriaKeysWithEmptyPathSegments(): void
    {
        $this->expectException(OdmException::class);
        $this->mapper->mapCriteria($this->embeddedMetadata, ['data..nested' => 'x']);
    }

    #[Test]
    public function itRejectsNonStringCriteriaKeys(): void
    {
        $this->expectException(OdmException::class);
        $this->mapper->mapCriteria($this->userMetadata, [0 => 'name']);
    }

    #[Test]
    public function itMapsSortForKnownFieldsAndWhitelistedDirections(): void
    {
        self::assertSame(
            ['age_years' => -1, '_id' => 1, 'name' => 'descending', 'createdAt' => 1],
            $this->mapper->mapSort($this->userMetadata, [
                'age' => -1,
                'id' => 1,
                'name' => 'DESCENDING',
                'createdAt' => 1,
            ]),
        );

        self::assertSame(
            ['name' => ['$meta' => 'textScore']],
            $this->mapper->mapSort($this->userMetadata, ['name' => ['$meta' => 'textScore']]),
        );
    }

    #[Test]
    public function itRejectsSortOnUnknownField(): void
    {
        $exception = $this->captureSortException(['external' => 1]);

        self::assertStringContainsString('external', $exception->getMessage());
    }

    #[Test]
    public function itRejectsSortKeyContainingDollar(): void
    {
        $exception = $this->captureSortException(['profile.$where' => 1]);

        self::assertStringContainsString('must not contain "$"', $exception->getMessage());
    }

    #[Test]
    public function itRejectsSortValueThatIsAnOperatorDocument(): void
    {
        $exception = $this->captureSortException(['name' => ['$where' => 'sleep(5000)']]);

        self::assertStringContainsString('$where', $exception->getMessage());
    }

    #[Test]
    public function itRejectsUnsupportedSortDirections(): void
    {
        foreach ([5, 0, true, 'sideways', ['$meta' => 'nope'], [], ['$meta' => 'textScore', 'x' => 1]] as $direction) {
            $exception = $this->captureSortException(['name' => $direction]);

            self::assertStringContainsString('name', $exception->getMessage());
        }
    }

    /**
     * @param array<array-key, mixed> $criteria
     */
    private function captureCriteriaException(ClassMetadata $metadata, array $criteria): OdmException
    {
        try {
            $this->mapper->mapCriteria($metadata, $criteria);
        } catch (OdmException $exception) {
            return $exception;
        }

        self::fail('OdmException expected for criteria');
    }

    /**
     * @param array<array-key, mixed> $sort
     */
    private function captureSortException(array $sort): OdmException
    {
        try {
            $this->mapper->mapSort($this->userMetadata, $sort);
        } catch (OdmException $exception) {
            return $exception;
        }

        self::fail('OdmException expected for sort');
    }
}
