<?php

declare(strict_types=1);

namespace Renesans\OpenApi\Tests\Fixtures;

use DateTimeImmutable;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\OpenApi\Attribute\ApiExample;
use Renesans\OpenApi\Attribute\ApiHide;
use Renesans\OpenApi\Attribute\ApiOperation;
use Renesans\OpenApi\Attribute\ApiParam;
use Renesans\OpenApi\Attribute\ApiProperty;
use Renesans\OpenApi\Attribute\ApiRequestBody;
use Renesans\OpenApi\Attribute\ApiResponse;
use Renesans\OpenApi\Attribute\ApiResponses;
use Renesans\OpenApi\Attribute\ApiSchema;
use Renesans\OpenApi\Attribute\ApiSecurity;
use Renesans\OpenApi\Attribute\ApiTag;
use Renesans\Serializer\Attribute\DateTimeFormat;
use Renesans\Serializer\Attribute\Ignore;
use Renesans\Serializer\Attribute\SerializedName;
use Renesans\Validation\Attribute\Boolean;
use Renesans\Validation\Attribute\Choice;
use Renesans\Validation\Attribute\Count;
use Renesans\Validation\Attribute\DateTime;
use Renesans\Validation\Attribute\Each;
use Renesans\Validation\Attribute\Email;
use Renesans\Validation\Attribute\Groups;
use Renesans\Validation\Attribute\Integer;
use Renesans\Validation\Attribute\Length;
use Renesans\Validation\Attribute\NotBlank;
use Renesans\Validation\Attribute\Numeric;
use Renesans\Validation\Attribute\Positive;
use Renesans\Validation\Attribute\Range;
use Renesans\Validation\Attribute\Regex;
use Renesans\Validation\Attribute\Required;
use Renesans\Validation\Attribute\Url;
use Renesans\Validation\Attribute\Uuid;
use Renesans\Validation\Attribute\Valid;

enum StatusEnum: string
{
    case Active = 'active';
    case Blocked = 'blocked';
}

enum PriorityEnum: int
{
    case Low = 1;
    case High = 2;
}

enum UnitSuitEnum
{
    case Hearts;
    case Spades;
}

#[ApiSchema(description: 'Postal address')]
final class AddressDto
{
    public function __construct(
        public string $city,
        public ?string $zip = null,
    ) {
    }
}

final class ConstraintsDto
{
    /**
     * @param array<mixed> $count
     * @param array<mixed> $each
     */
    public function __construct(
        #[Required]
        public string $required,
        #[NotBlank]
        public string $notBlank,
        #[Length(min: 2, max: 10)]
        public string $length,
        #[Range(min: 1, max: 5)]
        public int $range,
        #[Email]
        public string $email,
        #[Url]
        public string $url,
        #[Regex('/^[a-z]+$/')]
        public string $regex,
        #[Choice(['a', 'b'])]
        public string $choice,
        #[Integer]
        public int $integer,
        #[Numeric]
        public float $numeric,
        #[Positive]
        public int $positive,
        #[Positive(allowZero: true)]
        public int $positiveZero,
        #[Boolean]
        public bool $boolean,
        #[DateTime]
        public string $dateTime,
        #[Uuid]
        public string $uuid,
        #[Count(min: 1, max: 3)]
        public array $count = [],
        #[Each([new Email()])]
        public array $each = [],
        #[Valid]
        public AddressDto $valid = new AddressDto('x'),
        #[Groups('create')]
        public string $grouped = 'g',
    ) {
    }
}

final class GenericDto
{
    /** @var list<AddressDto> */
    public array $list = [];

    /** @var array<string, AddressDto> */
    public array $map = [];

    /** @var array<int, string> */
    public array $intMap = [];

    /** @var AddressDto[] */
    public array $nestedList = [];

    /** @var array<string, list<int>> */
    public array $nestedGeneric = [];

    /** @var list<AddressDto>|null */
    public ?array $optionalList = null;

    public ?AddressDto $single = null;
}

final class ConstructorDocDto
{
    /**
     * @param list<AddressDto> $items
     */
    public function __construct(
        public array $items,
    ) {
    }
}

final class SerializationDto
{
    #[SerializedName('user_name')]
    public string $name = '';

    #[Ignore]
    public string $secret = '';

    #[ApiHide]
    public string $hidden = '';

    #[DateTimeFormat('Y-m-d')]
    public DateTimeImmutable $birthday;

    #[ApiExample('abc')]
    public string $example = '';

    public string $plain = '';
}

final class RecursiveNodeDto
{
    public function __construct(
        public string $name,
        public ?RecursiveNodeDto $next = null,
    ) {
    }
}

final class SelfRefDto
{
    public ?self $parent = null;
}

#[ApiSchema(
    name: 'CustomSchema',
    title: 'Custom',
    description: 'Custom desc',
    example: ['value' => 'x'],
    deprecated: true,
    additionalProperties: false,
)]
final class SchemaMetaDto
{
    #[ApiProperty(
        name: 'renamed',
        description: 'desc',
        type: 'string',
        format: 'custom',
        example: 'ex',
        default: 'd',
        enum: ['d', 'x'],
        nullable: true,
        readOnly: true,
        writeOnly: false,
        deprecated: true,
    )]
    public ?string $value = null;

    #[ApiProperty(required: false)]
    public string $optional = 'o';
}

final class UnionDto
{
    public string|int $id;
    public ?AddressDto $address;
    public string|AddressDto $mixedValue;
}

final class EnumBucketDto
{
    public StatusEnum $status = StatusEnum::Active;
    public PriorityEnum $priority = PriorityEnum::Low;
}

final class UnitEnumDto
{
    public UnitSuitEnum $suit;
}

final class CreateUserRequest
{
    #[Required]
    public string $name;

    #[Email]
    public string $email;
}

final class UserResponse
{
    public function __construct(
        public int $id,
        public string $name,
    ) {
    }
}

final class UserListResponse
{
    /** @var list<UserResponse> */
    public array $items = [];
}

#[ApiTag('users')]
#[ApiSecurity('apiKey')]
final class UserController
{
    #[ApiOperation(
        operationId: 'getUser',
        summary: 'Get user',
        description: 'Returns a single user',
        tags: ['users'],
    )]
    #[ApiResponse(status: 200, description: 'User found', type: UserResponse::class, headers: ['X-Rate-Limit' => ['schema' => ['type' => 'integer']]])]
    #[ApiResponse(status: 404, description: 'Not found')]
    #[ApiParam(name: 'id', in: 'path', description: 'User id', required: true, type: 'integer', example: 42)]
    #[ApiParam(name: 'include', in: 'query', type: 'string', required: false, example: 'profile', default: 'basic')]
    #[ApiParam(name: 'X-Trace', in: 'header', type: 'string')]
    #[ApiSecurity('bearerAuth', ['read'])]
    public function show(int $id): UserResponse
    {
        return new UserResponse($id, 'name');
    }

    #[ApiOperation(operationId: 'createUser', tags: ['users'])]
    #[ApiRequestBody(description: 'New user payload', required: true)]
    public function create(CreateUserRequest $request): UserResponse
    {
        return new UserResponse(1, $request->name);
    }

    #[ApiOperation(operationId: 'createUserForm')]
    #[ApiRequestBody(description: 'Form payload', contentType: 'application/x-www-form-urlencoded')]
    public function createForm(CreateUserRequest $request): UserResponse
    {
        return new UserResponse(1, $request->name);
    }

    #[ApiOperation(operationId: 'createParamBody')]
    public function createParamBody(
        #[ApiRequestBody(description: 'Param body', required: false)]
        CreateUserRequest $request,
    ): UserResponse {
        return new UserResponse(1, $request->name);
    }

    #[ApiOperation(operationId: 'deleteUser')]
    public function delete(int $id): void
    {
    }

    #[ApiOperation(operationId: 'searchUsers')]
    public function search(int $limit = 10, ?string $q = null): UserListResponse
    {
        return new UserListResponse();
    }

    #[ApiOperation(operationId: 'genericResponse')]
    public function generic(ServerRequestInterface $request): ResponseInterface
    {
        throw new \RuntimeException();
    }

    #[ApiOperation(operationId: 'withResponses', summary: 'Container responses', description: 'Uses ApiResponses')]
    #[ApiResponses([
        new ApiResponse(status: 200, description: 'Ok', type: UserResponse::class),
        new ApiResponse(status: 400, description: 'Bad request'),
    ])]
    public function withResponses(): UserResponse
    {
        return new UserResponse(1, 'x');
    }

    #[ApiOperation(operationId: 'parameterAttr')]
    public function parameterAttr(#[ApiParam(name: 'id', in: 'path', type: 'integer', description: 'From param')] int $id): UserResponse
    {
        return new UserResponse($id, 'x');
    }

    /** @return array<string, mixed> */
    #[ApiOperation(operationId: 'publicPing', security: [])]
    public function publicPing(): array
    {
        return [];
    }

    #[ApiOperation(operationId: 'oldMethod', summary: 'Old', deprecated: true)]
    public function oldMethod(): void
    {
    }

    #[ApiHide]
    #[ApiOperation(operationId: 'hiddenMethod')]
    public function hiddenMethod(): UserResponse
    {
        return new UserResponse(1, 'x');
    }
}

final class InvokableController
{
    #[ApiOperation(operationId: 'invokeUser')]
    public function __invoke(CreateUserRequest $request): UserResponse
    {
        return new UserResponse(1, $request->name);
    }
}

#[ApiParam(name: 'tenant', in: 'header', description: 'Tenant id', required: true, type: 'string')]
final class TenantController
{
    public function index(): UserListResponse
    {
        return new UserListResponse();
    }
}

#[ApiHide]
final class HiddenController
{
    public function index(): UserResponse
    {
        return new UserResponse(1, 'x');
    }
}

final class PrivatePromotedDto
{
    public function __construct(
        public string $visible = 'visible',
        private string $hidden = 'hidden',
        protected int $protectedValue = 1,
    ) {
    }

    public function getHidden(): string
    {
        return $this->hidden;
    }
}
