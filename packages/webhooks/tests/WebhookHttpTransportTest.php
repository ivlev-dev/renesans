<?php

declare(strict_types=1);

namespace Renesans\Webhooks\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Renesans\Http\Client\HttpClient;
use Renesans\Http\Client\HttpClientOptions;
use Renesans\Webhooks\Internal\WebhookHttpTransport;
use Renesans\Http\Message\Response;
use Renesans\Webhooks\SafeWebhookHttpClientInterface;
use Renesans\Webhooks\SafeWebhookUrlPolicy;
use Renesans\Webhooks\Tests\Support\FakeHttpClient;

final class WebhookHttpTransportTest extends TestCase
{
    #[Test]
    public function forcesRedirectsOffAndPinsAddressesForInjectedHttpClient(): void
    {
        $client = new HttpClient(new HttpClientOptions(
            followRedirects: true,
            maxRedirects: 10,
        ));
        $transport = new WebhookHttpTransport($client, new SafeWebhookUrlPolicy());
        $effective = $transport->getEffectiveClient();

        try {
            self::assertInstanceOf(HttpClient::class, $effective);
            self::assertNotSame($client, $effective);
            $options = $effective->getOptions();
            self::assertFalse($options->followRedirects);
            self::assertSame(0, $options->maxRedirects);
            self::assertNotNull($options->addressFilter);

            $filter = $options->addressFilter;
            self::assertFalse($filter('127.0.0.1'));
            self::assertFalse($filter('10.0.0.5'));
            self::assertFalse($filter('169.254.169.254'));
            self::assertFalse($filter('::ffff:127.0.0.1'));
            self::assertFalse($filter('fc00::1'));
            self::assertTrue($filter('93.184.216.34'));
            self::assertTrue($filter('2606:4700:4700::1111'));
        } finally {
            $client->close();
            unset($transport);
        }
    }

    #[Test]
    public function respectsAllowPrivatePolicyAndPassesThroughCustomPsr18Clients(): void
    {
        $policy = new SafeWebhookUrlPolicy(allowPrivate: true);
        $client = new HttpClient(new HttpClientOptions(followRedirects: true));

        try {
            $transport = new WebhookHttpTransport($client, $policy);
            $effective = $transport->getEffectiveClient();
            self::assertInstanceOf(HttpClient::class, $effective);
            $filter = $effective->getOptions()->addressFilter;
            self::assertNotNull($filter);
            self::assertTrue($filter('127.0.0.1'));
            self::assertTrue($filter('10.0.0.5'));
            self::assertTrue($filter('::1'));
            self::assertFalse($filter('169.254.169.254'));
            self::assertFalse($filter('100.100.100.200'));
            self::assertFalse($filter('fe80::1'));
            self::assertFalse($filter('fd00:ec2::254'));
            self::assertFalse($filter('::ffff:169.254.169.254'));
            unset($transport);
        } finally {
            $client->close();
        }

        $fake = new FakeHttpClient();
        $wrapped = new WebhookHttpTransport($fake, $policy);
        self::assertSame($fake, $wrapped->getEffectiveClient());
        self::assertInstanceOf(SafeWebhookHttpClientInterface::class, $wrapped);
    }

    #[Test]
    public function rejectsCustomClientsWithoutSafeMarkerUnlessExplicitlyOptedIn(): void
    {
        $client = new class () implements ClientInterface {
            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                return new Response(302, ['Location' => 'http://169.254.169.254/latest/meta-data'], 'moved');
            }
        };

        try {
            new WebhookHttpTransport($client, new SafeWebhookUrlPolicy());
            self::fail('Expected InvalidArgumentException for unsafe PSR-18 client');
        } catch (InvalidArgumentException $error) {
            self::assertStringContainsString('SafeWebhookHttpClientInterface', $error->getMessage());
            self::assertStringContainsString('allowUnsafeRedirectingClient', $error->getMessage());
        }

        $transport = new WebhookHttpTransport(
            $client,
            new SafeWebhookUrlPolicy(),
            allowUnsafeRedirectingClient: true,
        );
        self::assertSame($client, $transport->getEffectiveClient());
    }
}
