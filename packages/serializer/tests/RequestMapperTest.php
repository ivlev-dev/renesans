<?php

declare(strict_types=1);

namespace Renesans\Serializer\Tests;

use LogicException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Http\Message\ServerRequest;
use Renesans\Serializer\Exception\MalformedPayloadException;
use Renesans\Serializer\Exception\MappingException;
use Renesans\Serializer\Exception\UnsupportedMediaTypeException;
use Renesans\Serializer\Denormalizer;
use Renesans\Serializer\RequestMapper;
use Renesans\Serializer\Tests\Fixtures\AddressDto;
use Renesans\Serializer\Tests\Fixtures\StatusEnum;
use Renesans\Serializer\Tests\Fixtures\UserDto;
use Renesans\Serializer\Tests\Fixtures\ValidatedUserDto;
use Renesans\Serializer\Tests\Fixtures\XmlOrderDto;
use Renesans\Serializer\Tests\Fixtures\XmlUserDto;
use Renesans\Validation\ValidationException;
use Renesans\Validation\Validator;

final class RequestMapperTest extends TestCase
{
    private function request(string $contentType, string $body): ServerRequest
    {
        return new ServerRequest('POST', '/users', ['Content-Type' => $contentType], $body);
    }

    #[Test]
    public function parsesJsonAndJsonSuffixMediaTypesWithParameters(): void
    {
        $mapper = new RequestMapper();

        foreach ([
            'application/json',
            'application/json; charset=utf-8',
            'application/vnd.api+json',
            'APPLICATION/VND.API+JSON; charset=UTF-8',
        ] as $contentType) {
            $parsed = $mapper->parse($this->request($contentType, '{"id":1,"user_name":"Alice"}'));
            self::assertSame(['id' => 1, 'user_name' => 'Alice'], $parsed);
        }
    }

    #[Test]
    public function parsesXmlAndXmlSuffixMediaTypesWithParameters(): void
    {
        $mapper = new RequestMapper();

        foreach ([
            'application/xml',
            'text/xml',
            'application/xml; charset=utf-8',
            'application/atom+xml',
        ] as $contentType) {
            $parsed = $mapper->parse($this->request($contentType, '<user id="1"><name>Alice</name></user>'));
            self::assertSame([
                '@id' => '1',
                'name' => 'Alice',
            ], $parsed);
        }
    }

    #[Test]
    public function mapsJsonRequestToDto(): void
    {
        $mapper = new RequestMapper();
        $user = $mapper->map(
            $this->request(
                'application/json; charset=utf-8',
                json_encode([
                    'id' => 7,
                    'user_name' => 'Alice',
                    'status' => 'active',
                    'tags' => [['name' => 'vip']],
                ], JSON_THROW_ON_ERROR),
            ),
            UserDto::class,
        );

        self::assertInstanceOf(UserDto::class, $user);
        self::assertSame(7, $user->id);
        self::assertSame('Alice', $user->name);
        self::assertSame(StatusEnum::Active, $user->status);
        self::assertSame('vip', $user->tags[0]->name);
    }

    #[Test]
    public function mapsVendorJsonRequestToDto(): void
    {
        $mapper = new RequestMapper();
        $user = $mapper->map(
            $this->request('application/vnd.api+json', '{"id":2,"user_name":"Bob"}'),
            UserDto::class,
        );

        self::assertInstanceOf(UserDto::class, $user);
        self::assertSame(2, $user->id);
        self::assertSame('Bob', $user->name);
    }

    #[Test]
    public function mapsXmlRequestToDto(): void
    {
        $mapper = new RequestMapper();
        $user = $mapper->map(
            $this->request(
                'application/xml; charset=utf-8',
                '<user id="7" lang="fr"><name>Alice</name><tags><tag><name>vip</name></tag></tags><status>active</status></user>',
            ),
            XmlUserDto::class,
        );

        self::assertInstanceOf(XmlUserDto::class, $user);
        self::assertSame(7, $user->id);
        self::assertSame('fr', $user->language);
        self::assertSame('Alice', $user->name);
        self::assertSame(StatusEnum::Active, $user->status);
        self::assertSame('vip', $user->tags[0]->name);
    }

    #[Test]
    public function mapsTextXmlAndVendorXmlSuffix(): void
    {
        $mapper = new RequestMapper();
        $body = '<order id="5"><item>a</item><item>b</item><links><link>l</link></links></order>';

        foreach (['text/xml', 'application/vnd.order+xml'] as $contentType) {
            $order = $mapper->map($this->request($contentType, $body), XmlOrderDto::class);
            self::assertInstanceOf(XmlOrderDto::class, $order);
            self::assertSame(5, $order->id);
            self::assertSame(['a', 'b'], $order->items);
            self::assertSame(['l'], $order->links);
        }
    }

    #[Test]
    public function mapsJsonAndXmlStringsDirectly(): void
    {
        $mapper = new RequestMapper();

        $user = $mapper->mapJson('{"id":3,"user_name":"Carl"}', UserDto::class);
        self::assertInstanceOf(UserDto::class, $user);
        self::assertSame(3, $user->id);

        $xmlUser = $mapper->mapXml('<user id="4"><name>Dora</name></user>', XmlUserDto::class);
        self::assertInstanceOf(XmlUserDto::class, $xmlUser);
        self::assertSame(4, $xmlUser->id);
        self::assertSame('Dora', $xmlUser->name);
    }

    #[Test]
    public function exposesValidatorAndDenormalizer(): void
    {
        $validator = new Validator();
        $mapper = new RequestMapper($validator);

        self::assertSame($validator, $mapper->getValidator());
        self::assertInstanceOf(Denormalizer::class, $mapper->getDenormalizer());
    }

    #[Test]
    public function mapAndValidateReturnsValidObject(): void
    {
        $mapper = new RequestMapper(new Validator());
        $user = $mapper->mapAndValidate(
            $this->request(
                'application/json',
                '{"name":"Alice","email":"alice@example.com","address":{"street":"Main","city":"Paris"}}',
            ),
            ValidatedUserDto::class,
        );

        self::assertInstanceOf(ValidatedUserDto::class, $user);
        self::assertSame('Alice', $user->name);
        self::assertSame('alice@example.com', $user->email);
        self::assertInstanceOf(AddressDto::class, $user->address);
        self::assertSame('Main', $user->address->street);
    }

    #[Test]
    public function mapAndValidateThrowsValidationExceptionWithNestedErrors(): void
    {
        $mapper = new RequestMapper(new Validator());

        try {
            $mapper->mapAndValidate(
                $this->request(
                    'application/json',
                    '{"name":"A","email":"not-an-email","address":{"street":"Main"}}',
                ),
                ValidatedUserDto::class,
            );
            self::fail('Expected ValidationException');
        } catch (ValidationException $exception) {
            $errors = $exception->getErrors();
            self::assertArrayHasKey('name', $errors);
            self::assertArrayHasKey('email', $errors);
            self::assertArrayHasKey('address.city', $errors);
            self::assertNotSame('', $errors['name'][0]);
            self::assertNotSame('', $errors['email'][0]);
            self::assertNotSame('', $errors['address.city'][0]);
        }
    }

    #[Test]
    public function mapAndValidateTreatsUninitializedRequiredPropertiesAsMissing(): void
    {
        $mapper = new RequestMapper(new Validator());

        try {
            $mapper->mapAndValidate($this->request('application/json', '{}'), ValidatedUserDto::class);
            self::fail('Expected ValidationException');
        } catch (ValidationException $exception) {
            $errors = $exception->getErrors();
            self::assertArrayHasKey('name', $errors);
            self::assertArrayHasKey('email', $errors);
        }
    }

    #[Test]
    public function mapAndValidateWorksWithXmlRequest(): void
    {
        $mapper = new RequestMapper(new Validator());
        $user = $mapper->mapAndValidate(
            $this->request(
                'application/xml',
                '<user id="1"><name>Alice</name></user>',
            ),
            XmlUserDto::class,
        );

        self::assertInstanceOf(XmlUserDto::class, $user);
        self::assertSame('Alice', $user->name);
    }

    #[Test]
    public function rejectsUnsupportedMediaType(): void
    {
        $mapper = new RequestMapper();

        try {
            $mapper->map($this->request('text/plain; charset=utf-8', '{"id":1}'), UserDto::class);
            self::fail('Expected UnsupportedMediaTypeException');
        } catch (UnsupportedMediaTypeException $exception) {
            self::assertSame('text/plain', $exception->getContentType());
            self::assertStringContainsString('text/plain', $exception->getMessage());
        }
    }

    #[Test]
    public function rejectsMissingContentType(): void
    {
        $mapper = new RequestMapper();
        $request = new ServerRequest('POST', '/users', [], '{"id":1}');

        try {
            $mapper->parse($request);
            self::fail('Expected UnsupportedMediaTypeException');
        } catch (UnsupportedMediaTypeException $exception) {
            self::assertSame('', $exception->getContentType());
        }
    }

    #[Test]
    public function rejectsEmptyBody(): void
    {
        $mapper = new RequestMapper();

        $this->expectException(MalformedPayloadException::class);

        $mapper->parse($this->request('application/json', ''));
    }

    #[Test]
    public function rejectsWhitespaceOnlyBody(): void
    {
        $mapper = new RequestMapper();

        $this->expectException(MalformedPayloadException::class);

        $mapper->parse($this->request('application/xml', "  \n "));
    }

    #[Test]
    public function rejectsMalformedJsonBody(): void
    {
        $mapper = new RequestMapper();

        $this->expectException(MalformedPayloadException::class);

        $mapper->map($this->request('application/json', '{broken'), UserDto::class);
    }

    #[Test]
    public function rejectsMalformedXmlBody(): void
    {
        $mapper = new RequestMapper();

        $this->expectException(MalformedPayloadException::class);

        $mapper->map($this->request('application/xml', '<user><name>Alice</user>'), XmlUserDto::class);
    }

    #[Test]
    public function rejectsXmlPayloadWithDoctype(): void
    {
        $mapper = new RequestMapper();

        $this->expectException(MalformedPayloadException::class);

        $mapper->parse($this->request(
            'application/xml',
            '<!DOCTYPE note [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><note>&xxe;</note>',
        ));
    }

    #[Test]
    public function propagatesMappingException(): void
    {
        $mapper = new RequestMapper();

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('id');

        $mapper->map($this->request('application/json', '{"id":"abc","user_name":"A"}'), UserDto::class);
    }

    #[Test]
    public function mapAndValidateRequiresConfiguredValidator(): void
    {
        $mapper = new RequestMapper();

        $this->expectException(LogicException::class);

        $mapper->mapAndValidate(
            $this->request('application/json', '{"name":"Alice","email":"alice@example.com"}'),
            ValidatedUserDto::class,
        );
    }
}
