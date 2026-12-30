<?php

declare(strict_types=1);

namespace Renesans\OpenApi\Validation;

use JsonSerializable;

/**
 * A single runtime validation error with both a JSON Pointer into the
 * request/response payload and a dotted field name suitable for form-like
 * error maps (e.g. "body.user.email" or "query.page").
 */
final readonly class ValidationError implements JsonSerializable
{
    public const string LOCATION_PATH = 'path';

    public const string LOCATION_QUERY = 'query';

    public const string LOCATION_HEADER = 'header';

    public const string LOCATION_COOKIE = 'cookie';

    public const string LOCATION_BODY = 'body';

    public const string LOCATION_RESPONSE = 'response';

    public const string LOCATION_ROUTE = 'route';

    public function __construct(
        public string $location,
        public string $pointer,
        public string $field,
        public string $message,
    ) {
    }

    /**
     * @return array{location: string, pointer: string, field: string, message: string}
     */
    public function toArray(): array
    {
        return [
            'location' => $this->location,
            'pointer' => $this->pointer,
            'field' => $this->field,
            'message' => $this->message,
        ];
    }

    /**
     * @return array{location: string, pointer: string, field: string, message: string}
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
