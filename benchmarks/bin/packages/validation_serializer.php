<?php

declare(strict_types=1);

use Renesans\Http\Message\ServerRequest;
use Renesans\Serializer\Attribute\CollectionOf;
use Renesans\Serializer\Attribute\DateTimeFormat;
use Renesans\Serializer\Attribute\Ignore;
use Renesans\Serializer\Attribute\SerializedName;
use Renesans\Serializer\Attribute\XmlAttribute;
use Renesans\Serializer\Attribute\XmlList;
use Renesans\Serializer\Attribute\XmlRoot;
use Renesans\Serializer\Attribute\XmlValue;
use Renesans\Serializer\Denormalizer;
use Renesans\Serializer\Normalizer;
use Renesans\Serializer\RequestMapper;
use Renesans\Validation\Attribute\Choice;
use Renesans\Validation\Attribute\Each;
use Renesans\Validation\Attribute\Email;
use Renesans\Validation\Attribute\Groups;
use Renesans\Validation\Attribute\Length;
use Renesans\Validation\Attribute\NotBlank;
use Renesans\Validation\Attribute\Range;
use Renesans\Validation\Attribute\Regex;
use Renesans\Validation\Attribute\Required;
use Renesans\Validation\Attribute\Valid;
use Renesans\Validation\Validator;

ini_set('display_errors', 'stderr');

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 3) . '/vendor/autoload.php';

enum BenchStatus: string
{
    case Active = 'active';
    case Archived = 'archived';
}

enum BenchPriority: int
{
    case Low = 1;
    case High = 10;
}

final class BenchSimpleDto
{
    #[Required]
    #[NotBlank]
    #[Length(min: 2, max: 50)]
    public ?string $name = null;

    #[Required]
    #[Email]
    public ?string $email = null;

    #[Range(min: 0, max: 150)]
    public int|float|null $age = null;

    #[Regex('/^[A-Z]{2}-\d{4}$/')]
    public ?string $code = null;

    #[Choice(['basic', 'premium'])]
    public ?string $plan = null;
}

final class BenchValidItem
{
    #[NotBlank]
    #[Length(min: 2, max: 20)]
    public string $title = '';
}

final class BenchValidAddress
{
    #[NotBlank]
    public string $street = '';

    #[Length(min: 2, max: 10)]
    public string $zip = '';
}

final class BenchNestedDto
{
    #[Valid]
    public ?BenchValidAddress $address = null;

    #[Each([new NotBlank(), new Length(min: 2, max: 12)])]
    #[CollectionOf(BenchValidItem::class)]
    public array $tags = [];

    #[Valid]
    #[CollectionOf(BenchValidItem::class)]
    public array $items = [];
}

final class BenchGroupsDto
{
    #[Required]
    #[Groups('create')]
    public ?string $name = null;

    #[NotBlank]
    #[Groups('update')]
    public string $nickname = '';

    #[Required]
    public ?string $always = null;

    #[Email]
    #[Groups('admin')]
    public ?string $email = null;

    #[NotBlank]
    #[Groups('create', 'admin')]
    public string $code = '';
}

final class BenchJsonAddress
{
    #[Required]
    #[NotBlank]
    public string $street = '';

    #[Required]
    #[Length(min: 2, max: 40)]
    public string $city = '';

    public ?string $postalCode = null;
}

final class BenchJsonItem
{
    #[Required]
    #[Range(min: 1)]
    public int $price = 1;

    public int $quantity = 1;
}

final class BenchJsonOrder
{
    public int $id = 0;

    #[SerializedName('customer_name')]
    #[Required]
    #[Length(min: 2, max: 50)]
    public string $customerName = '';

    #[SerializedName('customer_email')]
    #[Required]
    #[Email]
    public string $customerEmail = '';

    #[SerializedName('address')]
    #[Valid]
    public BenchJsonAddress $address;

    #[CollectionOf(BenchJsonItem::class)]
    #[Valid]
    public array $items = [];

    public ?BenchStatus $status = null;

    public ?BenchPriority $priority = null;

    #[DateTimeFormat('Y-m-d')]
    public ?DateTimeImmutable $createdAt = null;

    #[Ignore]
    public string $internal = 'secret';
}

final class BenchXmlCustomer
{
    #[Required]
    #[Length(min: 2, max: 50)]
    public string $name = '';

    #[Required]
    #[Email]
    public string $email = '';
}

final class BenchXmlItem
{
    #[Required]
    #[Range(min: 1)]
    public int $price = 1;

    public int $quantity = 1;
}

final class BenchXmlNote
{
    #[XmlAttribute('lang')]
    public ?string $language = null;

    #[XmlValue]
    public string $text = '';
}

#[XmlRoot('order')]
final class BenchXmlOrder
{
    #[XmlAttribute]
    public int $id = 0;

    #[XmlAttribute('lang')]
    #[NotBlank]
    public string $language = 'en';

    #[SerializedName('customer')]
    #[Valid]
    public BenchXmlCustomer $customer;

    #[XmlList('item', 'items')]
    #[CollectionOf(BenchXmlItem::class)]
    public array $items = [];

    #[XmlList('tag', 'tags')]
    #[Each([new NotBlank(), new Length(min: 2, max: 20)])]
    public array $tags = [];

    public ?BenchStatus $status = null;

    #[DateTimeFormat('Y-m-d')]
    public ?DateTimeImmutable $createdAt = null;

    #[SerializedName('note')]
    public ?BenchXmlNote $note = null;
}

final class ValidationSerializerBench
{
    private const EPSILON = 1.0e-9;

    private bool $quick;

    public function __construct(array $argv)
    {
        $this->quick = in_array('--quick', array_slice($argv, 1), true);
    }

    public function run(): void
    {
        $validator = new Validator();
        $normalizer = new Normalizer();
        $denormalizer = new Denormalizer();
        $mapper = new RequestMapper($validator);
        $plainMapper = new RequestMapper(null, $denormalizer);

        $simple = new BenchSimpleDto();
        $simple->name = 'Alice';
        $simple->email = 'alice@example.com';
        $simple->age = 30;
        $simple->code = 'AB-1234';
        $simple->plan = 'premium';

        $nested = new BenchNestedDto();
        $nested->address = new BenchValidAddress();
        $nested->address->street = 'Main Street';
        $nested->address->zip = '12345';
        $nested->tags = ['alpha', 'beta', 'gamma'];
        $nested->items = [];
        for ($i = 0; $i < 4; $i++) {
            $item = new BenchValidItem();
            $item->title = 'Item ' . $i;
            $nested->items[] = $item;
        }

        $grouped = new BenchGroupsDto();
        $grouped->name = 'Alice';
        $grouped->nickname = 'Ali';
        $grouped->always = 'yes';
        $grouped->email = 'alice@example.com';
        $grouped->code = 'code-1';

        $json = json_encode([
            'id' => 42,
            'customer_name' => 'Alice',
            'customer_email' => 'alice@example.com',
            'address' => ['street' => 'Main Street', 'city' => 'Paris', 'postalCode' => '75001'],
            'items' => [
                ['price' => 100, 'quantity' => 2],
                ['price' => 250, 'quantity' => 1],
                ['price' => 50, 'quantity' => 4],
                ['price' => 15, 'quantity' => 10],
            ],
            'status' => 'active',
            'priority' => 10,
            'createdAt' => '2024-05-06',
            'internal' => 'hidden',
        ], JSON_THROW_ON_ERROR);

        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<order id="42" lang="en">
    <customer>
        <name>Alice</name>
        <email>alice@example.com</email>
    </customer>
    <items>
        <item><price>100</price><quantity>2</quantity></item>
        <item><price>250</price><quantity>1</quantity></item>
        <item><price>50</price><quantity>4</quantity></item>
        <item><price>15</price><quantity>10</quantity></item>
    </items>
    <tags>
        <tag>vip</tag>
        <tag>fast</tag>
        <tag>gift</tag>
    </tags>
    <status>active</status>
    <createdAt>2024-05-06</createdAt>
    <note lang="ru">Hello world</note>
</order>
XML;

        $jsonRequest = new ServerRequest('POST', '/orders', ['Content-Type' => 'application/json; charset=utf-8'], $json);
        $xmlRequest = new ServerRequest('POST', '/orders', ['Content-Type' => 'application/xml; charset=utf-8'], $xml);

        $jsonOrder = $plainMapper->map($jsonRequest, BenchJsonOrder::class);
        $xmlOrder = $plainMapper->map($xmlRequest, BenchXmlOrder::class);

        if (!$jsonOrder instanceof BenchJsonOrder || !$xmlOrder instanceof BenchXmlOrder) {
            throw new RuntimeException('Fixture mapping failed');
        }

        $this->bench(
            'validation_simple',
            'validation',
            'ops=validations; 5 properties, 8 constraints; valid DTO',
            static function () use ($validator, $simple): void {
                $result = $validator->validate($simple);
                if (!$result->isValid()) {
                    throw new RuntimeException('BenchSimpleDto must be valid');
                }
            },
        );

        $this->bench(
            'validation_nested',
            'validation',
            'ops=validations; 1 nested object, 3 tags with Each, 4 nested items with Valid',
            static function () use ($validator, $nested): void {
                $result = $validator->validate($nested);
                if (!$result->isValid()) {
                    throw new RuntimeException('BenchNestedDto must be valid');
                }
            },
            true,
        );

        $this->bench(
            'validation_groups',
            'validation',
            'ops=validations; groups=create,update; grouped DTO with 5 properties',
            static function () use ($validator, $grouped): void {
                $result = $validator->validate($grouped, ['create', 'update']);
                if (!$result->isValid()) {
                    throw new RuntimeException('BenchGroupsDto must be valid');
                }
            },
        );

        $this->bench(
            'serializer_json_map',
            'serializer',
            'ops=mappings; JSON ServerRequest to complex DTO with nested DTO, collection, enums, DateTime',
            static function () use ($plainMapper, $jsonRequest): void {
                $order = $plainMapper->map($jsonRequest, BenchJsonOrder::class);
                if (!$order instanceof BenchJsonOrder) {
                    throw new RuntimeException('JSON mapping failed');
                }
            },
            true,
        );

        $this->bench(
            'serializer_xml_map',
            'serializer',
            'ops=mappings; XML ServerRequest to DTO with attributes, nested objects, XmlList, XmlValue, enum, DateTime',
            static function () use ($plainMapper, $xmlRequest): void {
                $order = $plainMapper->map($xmlRequest, BenchXmlOrder::class);
                if (!$order instanceof BenchXmlOrder) {
                    throw new RuntimeException('XML mapping failed');
                }
            },
        );

        $index = 0;
        $this->bench(
            'serializer_map_and_validate',
            'serializer',
            'ops=requests; alternating JSON and XML RequestMapper::mapAndValidate with Validator',
            static function () use ($mapper, $jsonRequest, $xmlRequest, &$index): void {
                if (($index++ & 1) === 0) {
                    $mapper->mapAndValidate($jsonRequest, BenchJsonOrder::class);
                    return;
                }
                $mapper->mapAndValidate($xmlRequest, BenchXmlOrder::class);
            },
        );

        $this->bench(
            'serializer_normalize_json',
            'serializer',
            'ops=normalizations; Normalizer::normalizeJson of complex DTO',
            static function () use ($normalizer, $jsonOrder): void {
                $normalized = $normalizer->normalizeJson($jsonOrder);
                if ($normalized === '') {
                    throw new RuntimeException('JSON normalization failed');
                }
            },
        );

        $this->bench(
            'serializer_normalize_xml',
            'serializer',
            'ops=normalizations; Normalizer::normalizeXml of complex DTO with XmlRoot, attributes, lists',
            static function () use ($normalizer, $xmlOrder): void {
                $normalized = $normalizer->normalizeXml($xmlOrder);
                if ($normalized === '') {
                    throw new RuntimeException('XML normalization failed');
                }
            },
        );

        $this->bench(
            'serializer_json_roundtrip',
            'serializer',
            'ops=roundtrips; DTO to JSON to DTO via Normalizer and RequestMapper',
            static function () use ($normalizer, $plainMapper, $jsonOrder): void {
                $encoded = $normalizer->normalizeJson($jsonOrder);
                $restored = $plainMapper->mapJson($encoded, BenchJsonOrder::class);
                if (!$restored instanceof BenchJsonOrder) {
                    throw new RuntimeException('JSON roundtrip failed');
                }
            },
            true,
        );
    }

    private function bench(
        string $benchmark,
        string $package,
        string $notes,
        callable $operation,
        bool $latency = false,
    ): void {
        try {
            $operation();
            $operation();

            $target = $this->quick ? 0.2 : 1.0;
            $latencies = [];
            $ops = 0;
            $started = hrtime(true);

            do {
                if ($latency) {
                    $opStarted = hrtime(true);
                    $operation();
                    $latencies[] = (hrtime(true) - $opStarted) / 1_000_000;
                } else {
                    $operation();
                }

                $ops++;
                $seconds = (hrtime(true) - $started) / 1_000_000_000;
            } while ($seconds < $target);

            $this->emit($benchmark, $package, $ops, $seconds, $latencies, $notes);
        } catch (Throwable $error) {
            fwrite(STDERR, $benchmark . ': ' . $error->getMessage() . PHP_EOL);
            $this->skip($benchmark, $package, $error->getMessage());
        }
    }

    private function emit(
        string $benchmark,
        string $package,
        int $ops,
        float $seconds,
        array $latencies,
        string $notes,
    ): void {
        $seconds = max($seconds, self::EPSILON);
        $avg = null;
        $p99 = null;

        if ($latencies !== []) {
            $count = count($latencies);
            $sum = array_sum($latencies);
            sort($latencies);
            $index = (int) ceil(0.99 * $count) - 1;
            $index = max(0, min($count - 1, $index));
            $avg = round($sum / $count, 4);
            $p99 = round($latencies[$index], 4);
        }

        $payload = [
            'benchmark' => $benchmark,
            'package' => $package,
            'ops' => $ops,
            'seconds' => round($seconds, 6),
            'ops_per_sec' => round($ops / $seconds, 2),
            'rtt_avg_ms' => $avg,
            'rtt_p99_ms' => $p99,
            'memory_peak_bytes' => memory_get_peak_usage(true),
            'notes' => $notes,
        ];

        echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), PHP_EOL;
    }

    private function skip(string $benchmark, string $package, string $reason): void
    {
        echo json_encode([
            'benchmark' => $benchmark,
            'package' => $package,
            'ops' => 0,
            'seconds' => 0.0,
            'ops_per_sec' => 0.0,
            'rtt_avg_ms' => null,
            'rtt_p99_ms' => null,
            'memory_peak_bytes' => null,
            'notes' => 'skipped: ' . $reason,
            'skipped' => true,
            'reason' => $reason,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), PHP_EOL;
    }
}

(new ValidationSerializerBench($argv))->run();
