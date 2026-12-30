<?php

declare(strict_types=1);

namespace Renesans\Manticore\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Manticore\Exception\ManticoreException;
use Renesans\Manticore\Internal\SqlBuilder;
use Renesans\Manticore\ManticoreClient;

final class SqlBuilderTest extends TestCase
{
    #[Test]
    public function buildsCreateTableWithAssociativeColumnsAndOptions(): void
    {
        $sql = SqlBuilder::createTable(
            'products',
            ['title' => 'text', 'price' => 'float', 'created_at' => 'timestamp'],
            [
                'morphology' => 'stem_en',
                'min_word_len' => 2,
                'stored' => true,
                'ignored' => false,
            ],
        );

        $this->assertSame(
            "CREATE TABLE products (title text, price float, created_at timestamp)"
                . " morphology='stem_en' min_word_len='2' stored",
            $sql,
        );
    }

    #[Test]
    public function buildsCreateTableWithListColumnsAndOptions(): void
    {
        $sql = SqlBuilder::createTable(
            'articles',
            ['title text', 'price float', 'category string attribute'],
            ["morphology='stem_en'", "min_word_len='2'"],
        );

        $this->assertSame(
            'CREATE TABLE articles (title text, price float, category string attribute)'
                . " morphology='stem_en' min_word_len='2'",
            $sql,
        );
    }

    #[Test]
    public function buildsDropTableStatement(): void
    {
        $this->assertSame('DROP TABLE IF EXISTS products', SqlBuilder::dropTable('products'));
    }

    #[Test]
    public function escapesStringValues(): void
    {
        $this->assertSame("O\\'Reilly", SqlBuilder::escapeString("O'Reilly"));

        $sql = SqlBuilder::createTable('docs', ['title' => 'text'], ['charset_table' => "a'b"]);
        $this->assertSame(
            "CREATE TABLE docs (title text) charset_table='a\\'b'",
            $sql,
        );
    }

    #[Test]
    public function rejectsInvalidIdentifiersAndDefinitions(): void
    {
        $invalidCalls = [
            static fn (): string => SqlBuilder::createTable('1table', ['title' => 'text']),
            static fn (): string => SqlBuilder::createTable('bad-name', ['title' => 'text']),
            static fn (): string => SqlBuilder::createTable('t; DROP TABLE x', ['title' => 'text']),
            static fn (): string => SqlBuilder::createTable('valid', []),
            static fn (): string => SqlBuilder::createTable('valid', ['bad-name' => 'text']),
            static fn (): string => SqlBuilder::createTable('valid', ['title' => 'text; DROP']),
            static fn (): string => SqlBuilder::createTable('valid', ['title' => '']),
            static fn (): string => SqlBuilder::createTable('valid', ['title']),
            static fn (): string => SqlBuilder::createTable('valid', ['title text'], ['bad-option' => 'x']),
            static fn (): string => SqlBuilder::createTable(
                'valid',
                ['title text'],
                ['morphology; DROP TABLE x'],
            ),
            static fn (): mixed => (new \ReflectionMethod(SqlBuilder::class, 'createTable'))->invoke(
                null,
                'valid',
                ['title text'],
                ['option' => new \stdClass()],
            ),
            static fn (): string => SqlBuilder::dropTable('bad name'),
        ];

        foreach ($invalidCalls as $call) {
            try {
                $call();
                $this->fail('Expected ManticoreException');
            } catch (ManticoreException $exception) {
                $this->assertNotSame('', $exception->getMessage());
            }
        }
    }

    #[Test]
    public function rejectsUnsafeRawOptionStringsAndEscapesControlCharacters(): void
    {
        foreach ([
            "morphology='x' -- comment",
            "morphology='x'; DROP TABLE t",
            "`morphology`='x'",
            "morphology=\"x\"",
            "morphology='line\nbreak'",
            "morphology='x'/*y*/",
            "bad option",
        ] as $option) {
            try {
                SqlBuilder::createTable('docs', ['title' => 'text'], [$option]);
                self::fail('Unsafe raw option must be rejected: ' . $option);
            } catch (ManticoreException) {
                self::addToAssertionCount(1);
            }
        }

        self::assertSame("a\\nb\\rc\\td\\0", SqlBuilder::escapeString("a\nb\rc\td\0"));
        self::assertSame(
            "CREATE TABLE docs (title text) morphology='stem_en' min_word_len='2'",
            SqlBuilder::createTable('docs', ['title' => 'text'], ["morphology='stem_en'", "min_word_len='2'"]),
        );
    }

    #[Test]
    public function replaceRejectsLeadingZeroDocumentIds(): void
    {
        $client = new ManticoreClient('http://127.0.0.1:1', null, null, true);

        try {
            foreach (['00042', '0', '00', '123456789012345678901'] as $id) {
                try {
                    $client->replace('docs', ['id' => $id, 'title' => 'x']);
                    self::fail('Invalid id must be rejected: ' . $id);
                } catch (ManticoreException) {
                    self::addToAssertionCount(1);
                }
            }
        } finally {
            $client->close();
        }
    }

    #[Test]
    public function clientValidatesIdentifiersBeforeSendingRequest(): void
    {
        $client = new ManticoreClient('http://127.0.0.1:1', null, null, true);

        try {
            try {
                $client->createTable('bad-name', ['title' => 'text']);
                $this->fail('Expected ManticoreException for invalid table identifier');
            } catch (ManticoreException $exception) {
                $this->assertStringContainsString('Invalid table identifier', $exception->getMessage());
            }

            try {
                $client->createTable('valid_name', ['bad-column' => 'text']);
                $this->fail('Expected ManticoreException for invalid column identifier');
            } catch (ManticoreException $exception) {
                $this->assertStringContainsString('Invalid column identifier', $exception->getMessage());
            }

            try {
                $client->dropTable('bad name');
                $this->fail('Expected ManticoreException for invalid table identifier');
            } catch (ManticoreException $exception) {
                $this->assertStringContainsString('Invalid table identifier', $exception->getMessage());
            }
        } finally {
            $client->close();
        }
    }

    #[Test]
    public function rejectsInvalidBaseUrl(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ManticoreClient('ftp://manticore:9308');
    }

    #[Test]
    public function validatesBaseUrlTlsDefaultAndComponents(): void
    {
        $client = new ManticoreClient('https://manticore.example:9308');

        try {
            $baseUrl = new \ReflectionProperty(ManticoreClient::class, 'baseUrl');
            $this->assertSame('https://manticore.example:9308', $baseUrl->getValue($client));
        } finally {
            $client->close();
        }

        $invalid = [
            'http://manticore:9308',
            'https://user:pass@manticore:9308',
            'https://manticore:9308/?x=1',
            'https://manticore:9308/#fragment',
            'https://',
        ];

        foreach ($invalid as $baseUrl) {
            try {
                new ManticoreClient($baseUrl);
                $this->fail('Expected InvalidArgumentException for ' . $baseUrl);
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $dev = new ManticoreClient('http://manticore:9308', null, null, true);
        $dev->close();
    }
}
