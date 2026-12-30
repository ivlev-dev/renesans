<?php

declare(strict_types=1);

namespace Renesans\Observability\Otlp;

use InvalidArgumentException;
use JsonException;
use Psr\Http\Client\ClientInterface;
use Renesans\Http\Client\HttpClient;
use Renesans\Http\Client\HttpClientOptions;
use Renesans\Http\Message\Request;
use Renesans\Observability\Tracing\Span;
use Renesans\Observability\Tracing\SpanKind;
use Renesans\Observability\Tracing\SpanStatus;
use Throwable;

final class OtlpExporter
{
    private readonly ClientInterface $client;

    private readonly OtlpExporterOptions $options;

    private ?string $lastError = null;

    private ?int $lastStatusCode = null;

    /**
     * @var list<array{key: string, value: array<string, mixed>}>|null
     */
    private ?array $encodedResourceAttributes = null;

    /**
     * @var array{name: string, version?: string}|null
     */
    private ?array $scope = null;

    private ?string $resourceAttributesJson = null;

    private ?string $scopeJson = null;

    /**
     * @var array<string, array<string, mixed>>
     */
    private array $encodedValues = [];

    /**
     * @var array<string, string>
     */
    private array $jsonStrings = [];

    public function __construct(
        ?ClientInterface $client = null,
        ?OtlpExporterOptions $options = null,
    ) {
        $this->options = $options ?? new OtlpExporterOptions();
        $this->client = $client ?? new HttpClient((new HttpClientOptions(
            connectTimeout: $this->options->timeout,
            requestTimeout: $this->options->timeout,
        ))->withRedirectsDisabled());
    }

    public function getOptions(): OtlpExporterOptions
    {
        return $this->options;
    }

    public function getLastError(): ?string
    {
        return $this->lastError;
    }

    public function getLastStatusCode(): ?int
    {
        return $this->lastStatusCode;
    }

    /**
     * @param list<Span> $spans
     */
    public function export(array $spans): bool
    {
        $this->lastError = null;
        $this->lastStatusCode = null;

        if ($spans === []) {
            return true;
        }

        try {
            $body = $this->toJson($spans);
            $headers = ['Content-Type' => 'application/json', 'Accept' => 'application/json'];

            foreach ($this->options->headers as $name => $value) {
                $headers[$name] = $value;
            }

            $headers['Content-Type'] = 'application/json';

            $request = new Request('POST', $this->options->tracesEndpoint(), $headers, $body);
            $response = $this->client->sendRequest($request);
            $status = $response->getStatusCode();
            $this->lastStatusCode = $status;

            if ($status < 200 || $status >= 300) {
                $this->lastError = 'OTLP export failed with HTTP status ' . $status;

                return false;
            }

            return true;
        } catch (Throwable $exception) {
            $this->lastError = $exception->getMessage();

            return false;
        }
    }

    /**
     * @param list<Span> $spans
     * @return array<string, mixed>
     */
    public function buildPayload(array $spans): array
    {
        if ($spans === []) {
            return ['resourceSpans' => []];
        }

        if ($this->encodedResourceAttributes === null) {
            $this->encodedResourceAttributes = $this->encodeAttributes($this->resourceAttributes());
            $scope = ['name' => $this->options->scopeName];

            if ($this->options->scopeVersion !== null && $this->options->scopeVersion !== '') {
                $scope['version'] = $this->options->scopeVersion;
            }

            $this->scope = $scope;
        }

        $encodedSpans = [];

        foreach ($spans as $span) {
            $encodedSpans[] = $this->encodeSpan($span);
        }

        return [
            'resourceSpans' => [
                [
                    'resource' => [
                        'attributes' => $this->encodedResourceAttributes,
                    ],
                    'scopeSpans' => [
                        [
                            'scope' => $this->scope,
                            'spans' => $encodedSpans,
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * @param list<Span> $spans
     * @throws JsonException
     */
    public function toJson(array $spans): string
    {
        if ($spans === []) {
            return '{"resourceSpans":[]}';
        }

        if ($this->resourceAttributesJson === null) {
            $this->resourceAttributesJson = $this->encodeAttributesJson($this->resourceAttributes());
            $scopeJson = '{"name":' . $this->jsonString($this->options->scopeName);

            if ($this->options->scopeVersion !== null && $this->options->scopeVersion !== '') {
                $scopeJson .= ',"version":' . $this->jsonString($this->options->scopeVersion);
            }

            $this->scopeJson = $scopeJson . '}';
        }

        $json = '{"resourceSpans":[{"resource":{"attributes":' . $this->resourceAttributesJson
            . '},"scopeSpans":[{"scope":' . $this->scopeJson . ',"spans":[';

        $first = true;

        foreach ($spans as $span) {
            if (!$first) {
                $json .= ',';
            }

            $first = false;
            $json .= $this->encodeSpanJson($span);
        }

        return $json . ']}]}]}';
    }

    /**
     * @return array<string, string|int|float|bool>
     */
    private function resourceAttributes(): array
    {
        $resourceAttributes = $this->options->resourceAttributes;

        if (!array_key_exists('service.name', $resourceAttributes)) {
            $resourceAttributes = ['service.name' => $this->options->serviceName] + $resourceAttributes;
        }

        return $resourceAttributes;
    }

    private function encodeSpanJson(Span $span): string
    {
        $context = $span->getContext();
        $startTime = $span->getStartTime();
        $endTime = $span->getEndTime() ?? $startTime;
        $kind = match ($span->getKind()) {
            SpanKind::Internal => 1,
            SpanKind::Server => 2,
            SpanKind::Client => 3,
            SpanKind::Producer => 4,
            SpanKind::Consumer => 5,
        };
        $status = $span->getStatus();
        $statusCode = match ($status) {
            SpanStatus::Unset => 0,
            SpanStatus::Ok => 1,
            SpanStatus::Error => 2,
        };

        $spanName = $span->getName();
        $spanNameJson = $this->jsonStrings[$spanName] ?? $this->jsonString($spanName);

        $json = '{"traceId":"' . $context->traceId
            . '","spanId":"' . $context->spanId
            . '","name":' . $spanNameJson
            . ',"kind":' . $kind
            . ',"startTimeUnixNano":"' . self::unixNano($startTime)
            . '","endTimeUnixNano":"' . self::unixNano($endTime)
            . '","attributes":' . $this->encodeAttributesJson($span->getAttributes())
            . ',"status":{"code":' . $statusCode;

        $description = $span->getStatusDescription();

        if ($description !== null && $description !== '') {
            $json .= ',"message":' . ($this->jsonStrings[$description] ?? $this->jsonString($description));
        }

        $json .= '}';

        $parent = $span->getParentContext();

        if ($parent !== null) {
            $json .= ',"parentSpanId":"' . $parent->spanId . '"';
        }

        $events = $span->getEvents();

        if ($events !== []) {
            $json .= ',"events":[';

            $firstEvent = true;

            foreach ($events as $event) {
                if (!$firstEvent) {
                    $json .= ',';
                }

                $firstEvent = false;
                $eventName = $event->name;
                $json .= '{"timeUnixNano":"' . self::unixNano($event->timestamp)
                    . '","name":' . ($this->jsonStrings[$eventName] ?? $this->jsonString($eventName))
                    . ',"attributes":' . $this->encodeAttributesJson($event->attributes)
                    . '}';
            }

            $json .= ']';
        }

        return $json . '}';
    }

    /**
     * @return array<string, mixed>
     */
    private function encodeSpan(Span $span): array
    {
        $context = $span->getContext();
        $startTime = $span->getStartTime();
        $endTime = $span->getEndTime() ?? $startTime;
        $kind = match ($span->getKind()) {
            SpanKind::Internal => 1,
            SpanKind::Server => 2,
            SpanKind::Client => 3,
            SpanKind::Producer => 4,
            SpanKind::Consumer => 5,
        };
        $status = $span->getStatus();
        $statusCode = match ($status) {
            SpanStatus::Unset => 0,
            SpanStatus::Ok => 1,
            SpanStatus::Error => 2,
        };
        $encodedStatus = ['code' => $statusCode];
        $description = $span->getStatusDescription();

        if ($description !== null && $description !== '') {
            $encodedStatus['message'] = $description;
        }

        $data = [
            'traceId' => $context->traceId,
            'spanId' => $context->spanId,
            'name' => $span->getName(),
            'kind' => $kind,
            'startTimeUnixNano' => self::unixNano($startTime),
            'endTimeUnixNano' => self::unixNano($endTime),
            'attributes' => $this->encodeAttributes($span->getAttributes()),
            'status' => $encodedStatus,
        ];

        $parent = $span->getParentContext();

        if ($parent !== null) {
            $data['parentSpanId'] = $parent->spanId;
        }

        $events = [];

        foreach ($span->getEvents() as $event) {
            $events[] = [
                'timeUnixNano' => self::unixNano($event->timestamp),
                'name' => $event->name,
                'attributes' => $this->encodeAttributes($event->attributes),
            ];
        }

        if ($events !== []) {
            $data['events'] = $events;
        }

        return $data;
    }

    private static function unixNano(float $timestamp): string
    {
        $seconds = $timestamp >= 0.0 ? (int) $timestamp : (int) floor($timestamp);
        $nanos = (int) (($timestamp - $seconds) * 1_000_000_000 + 0.5);

        if ($nanos >= 1_000_000_000) {
            $seconds++;
            $nanos -= 1_000_000_000;
        }

        return (string) ($seconds * 1_000_000_000 + $nanos);
    }

    /**
     * @param array<string, string|int|float|bool> $attributes
     * @return list<array{key: string, value: array<string, mixed>}>
     */
    private function encodeAttributes(array $attributes): array
    {
        $encoded = [];

        foreach ($attributes as $key => $value) {
            if (is_string($value)) {
                if (strlen($value) <= 128) {
                    $cacheKey = 's' . $value;
                    $encodedValue = $this->encodedValues[$cacheKey] ?? null;

                    if ($encodedValue === null) {
                        $encodedValue = ['stringValue' => $value];

                        if (count($this->encodedValues) >= 512) {
                            $this->encodedValues = [];
                        }

                        $this->encodedValues[$cacheKey] = $encodedValue;
                    }
                } else {
                    $encodedValue = ['stringValue' => $value];
                }
            } elseif (is_bool($value)) {
                $cacheKey = $value ? 'b1' : 'b0';
                $encodedValue = $this->encodedValues[$cacheKey] ?? ['boolValue' => $value];
                $this->encodedValues[$cacheKey] = $encodedValue;
            } elseif (is_int($value)) {
                $cacheKey = 'i' . $value;
                $encodedValue = $this->encodedValues[$cacheKey] ?? null;

                if ($encodedValue === null) {
                    $encodedValue = ['intValue' => (string) $value];

                    if (count($this->encodedValues) >= 512) {
                        $this->encodedValues = [];
                    }

                    $this->encodedValues[$cacheKey] = $encodedValue;
                }
            } else {
                if (!is_finite($value)) {
                    throw new InvalidArgumentException('OTLP double attribute must be finite');
                }

                $encodedValue = ['doubleValue' => $value];
            }

            $encoded[] = [
                'key' => (string) $key,
                'value' => $encodedValue,
            ];
        }

        return $encoded;
    }

    /**
     * @param array<string, string|int|float|bool> $attributes
     * @throws JsonException
     */
    private function encodeAttributesJson(array $attributes): string
    {
        $json = '[';
        $first = true;

        foreach ($attributes as $key => $value) {
            if (!$first) {
                $json .= ',';
            }

            $first = false;
            $keyString = (string) $key;
            $json .= '{"key":' . ($this->jsonStrings[$keyString] ?? $this->jsonString($keyString)) . ',"value":';

            if (is_string($value)) {
                $json .= '{"stringValue":' . ($this->jsonStrings[$value] ?? $this->jsonString($value)) . '}';
            } elseif (is_bool($value)) {
                $json .= $value ? '{"boolValue":true}' : '{"boolValue":false}';
            } elseif (is_int($value)) {
                $json .= '{"intValue":"' . $value . '"}';
            } else {
                if (!is_finite($value)) {
                    throw new InvalidArgumentException('OTLP double attribute must be finite');
                }

                $json .= '{"doubleValue":' . json_encode(
                    $value,
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
                ) . '}';
            }

            $json .= '}';
        }

        return $json . ']';
    }

    /**
     * @throws JsonException
     */
    private function jsonString(string $value): string
    {
        $length = strlen($value);

        if ($length <= 256) {
            $cached = $this->jsonStrings[$value] ?? null;

            if ($cached !== null) {
                return $cached;
            }
        }

        if ($value === '') {
            $encoded = '""';
        } elseif (preg_match('/[\x00-\x1F"\\\\\x80-\xFF]/', $value) === 0) {
            $encoded = '"' . $value . '"';
        } else {
            $encoded = json_encode(
                $value,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            );
        }

        if ($length <= 256) {
            if (count($this->jsonStrings) >= 512) {
                $this->jsonStrings = [];
            }

            $this->jsonStrings[$value] = $encoded;
        }

        return $encoded;
    }
}
