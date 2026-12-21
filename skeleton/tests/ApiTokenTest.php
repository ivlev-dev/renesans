<?php

declare(strict_types=1);

namespace Skeleton\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Skeleton\Tests\Support\ApiTestClient;
use Skeleton\Tests\Support\InteractsWithApp;

final class ApiTokenTest extends TestCase
{
    use InteractsWithApp;

    protected function tearDown(): void
    {
        $this->tearDownApp();
    }

    #[Test]
    public function itIssuesListsUsesAndRevokesApiTokensWithPermissionChecks(): void
    {
        $this->bootApp();
        $client = $this->client();

        $register = $client->request('POST', '/auth/register', [
            'name' => 'Frank',
            'email' => 'frank@example.com',
            'password' => 'Secret123',
        ], $client->withCsrf());
        self::assertSame(201, $register->getStatusCode());

        $login = $client->request('POST', '/auth/login', [
            'email' => 'frank@example.com',
            'password' => 'Secret123',
        ], $client->withCsrf());
        self::assertSame(200, $login->getStatusCode());

        $withoutCsrf = $client->request('POST', '/api-tokens', ['name' => 'CLI']);
        self::assertSame(403, $withoutCsrf->getStatusCode());
        self::assertSame('csrf_failed', ApiTestClient::decode($withoutCsrf)['error'] ?? null);

        $invalidName = $client->request('POST', '/api-tokens', ['name' => ''], $client->withCsrf());
        self::assertSame(422, $invalidName->getStatusCode());
        self::assertArrayHasKey('name', ApiTestClient::decode($invalidName)['details'] ?? []);

        $invalidPermission = $client->request('POST', '/api-tokens', [
            'name' => 'Admin',
            'permissions' => ['admin.access'],
        ], $client->withCsrf());
        self::assertSame(422, $invalidPermission->getStatusCode());
        self::assertArrayHasKey('permissions', ApiTestClient::decode($invalidPermission)['details'] ?? []);

        $invalidExpires = $client->request('POST', '/api-tokens', [
            'name' => 'Short',
            'expires_in' => 0,
        ], $client->withCsrf());
        self::assertSame(422, $invalidExpires->getStatusCode());
        self::assertArrayHasKey('expires_in', ApiTestClient::decode($invalidExpires)['details'] ?? []);

        $issue = $client->request('POST', '/api-tokens', [
            'name' => 'CLI',
            'permissions' => ['profile.view'],
            'expires_in' => 3600,
        ], $client->withCsrf());
        self::assertSame(201, $issue->getStatusCode());
        $issued = ApiTestClient::decode($issue);
        self::assertIsString($issued['token'] ?? null);
        self::assertStringStartsWith('rnsp_', $issued['token']);
        self::assertIsArray($issued['api_token'] ?? null);
        self::assertSame('CLI', $issued['api_token']['name'] ?? null);
        self::assertSame(['profile.view'], $issued['api_token']['permissions'] ?? null);
        self::assertIsString($issued['api_token']['expires_at'] ?? null);
        self::assertIsString($issued['api_token']['created_at'] ?? null);
        self::assertArrayNotHasKey('token_hash', $issued['api_token']);
        $tokenId = $issued['api_token']['id'] ?? null;
        self::assertIsString($tokenId);
        $plainToken = $issued['token'];

        $list = $client->request('GET', '/api-tokens');
        self::assertSame(200, $list->getStatusCode());
        $tokens = ApiTestClient::decode($list)['tokens'] ?? null;
        self::assertIsArray($tokens);
        self::assertCount(1, $tokens);
        self::assertSame($tokenId, $tokens[0]['id'] ?? null);
        self::assertArrayNotHasKey('token_hash', $tokens[0]);

        $apiClient = $this->newClient();
        $me = $apiClient->request('GET', '/api/me', null, [
            'Authorization' => 'Bearer ' . $plainToken,
        ]);
        self::assertSame(200, $me->getStatusCode());
        $mePayload = ApiTestClient::decode($me);
        self::assertSame('frank@example.com', $mePayload['user']['email'] ?? null);
        self::assertSame($tokenId, $mePayload['token']['id'] ?? null);
        self::assertSame('CLI', $mePayload['token']['name'] ?? null);
        self::assertSame(['profile.view'], $mePayload['token']['permissions'] ?? null);
        self::assertIsString($mePayload['token']['last_used_at'] ?? null);

        $meViaApiKey = $apiClient->request('GET', '/api/me', null, [
            'X-API-Key' => $plainToken,
        ]);
        self::assertSame(200, $meViaApiKey->getStatusCode());

        $authMeViaToken = $apiClient->request('GET', '/auth/me', null, [
            'Authorization' => 'Bearer ' . $plainToken,
        ]);
        self::assertSame(200, $authMeViaToken->getStatusCode());
        $authMePayload = ApiTestClient::decode($authMeViaToken);
        self::assertSame('api', $authMePayload['auth']['guard'] ?? null);
        self::assertSame($tokenId, $authMePayload['auth']['api_token']['id'] ?? null);

        $guest = $this->newClient();
        $noToken = $guest->request('GET', '/api/me');
        self::assertSame(401, $noToken->getStatusCode());
        self::assertSame('unauthenticated', ApiTestClient::decode($noToken)['error'] ?? null);

        $garbage = $guest->request('GET', '/api/me', null, ['Authorization' => 'Bearer invalid-token']);
        self::assertSame(401, $garbage->getStatusCode());

        $sessionContext = $client->request('GET', '/api/me');
        self::assertSame(401, $sessionContext->getStatusCode());
        self::assertSame('api_token_required', ApiTestClient::decode($sessionContext)['error'] ?? null);

        $tokenWithoutProfile = $client->request('POST', '/api-tokens', [
            'name' => 'Only manage',
            'permissions' => ['api-tokens.manage'],
        ], $client->withCsrf());
        self::assertSame(201, $tokenWithoutProfile->getStatusCode());
        $tokenWithoutProfilePayload = ApiTestClient::decode($tokenWithoutProfile);
        $manageToken = $tokenWithoutProfilePayload['token'] ?? null;
        self::assertIsString($manageToken);
        $manageTokenId = $tokenWithoutProfilePayload['api_token']['id'] ?? null;
        self::assertIsString($manageTokenId);

        $forbidden = $guest->request('GET', '/api/me', null, ['Authorization' => 'Bearer ' . $manageToken]);
        self::assertSame(403, $forbidden->getStatusCode());
        self::assertSame('forbidden', ApiTestClient::decode($forbidden)['error'] ?? null);

        $forbiddenList = $guest->request('GET', '/api-tokens', null, ['Authorization' => 'Bearer ' . $plainToken]);
        self::assertSame(403, $forbiddenList->getStatusCode());
        self::assertSame('forbidden', ApiTestClient::decode($forbiddenList)['error'] ?? null);

        $manageApiClient = $this->newClient();
        $manageList = $manageApiClient->request('GET', '/api-tokens', null, ['Authorization' => 'Bearer ' . $manageToken]);
        self::assertSame(403, $manageList->getStatusCode());
        self::assertSame('session_required', ApiTestClient::decode($manageList)['error'] ?? null);

        $manageCsrfHeaders = $manageApiClient->withCsrf(['Authorization' => 'Bearer ' . $manageToken]);
        $scopeEscalation = $manageApiClient->request('POST', '/api-tokens', [
            'name' => 'Escalated',
            'permissions' => ['profile.view', 'api-tokens.manage'],
        ], $manageCsrfHeaders);
        self::assertSame(403, $scopeEscalation->getStatusCode());
        self::assertSame('session_required', ApiTestClient::decode($scopeEscalation)['error'] ?? null);

        $manageDelete = $manageApiClient->request('DELETE', '/api-tokens/' . $tokenId, null, $manageCsrfHeaders);
        self::assertSame(403, $manageDelete->getStatusCode());
        self::assertSame('session_required', ApiTestClient::decode($manageDelete)['error'] ?? null);

        $emptyPermissions = $client->request('POST', '/api-tokens', [
            'name' => 'No permissions',
        ], $client->withCsrf());
        self::assertSame(201, $emptyPermissions->getStatusCode());
        $emptyPermissionsPayload = ApiTestClient::decode($emptyPermissions);
        self::assertSame([], $emptyPermissionsPayload['api_token']['permissions'] ?? null);
        $emptyToken = $emptyPermissionsPayload['token'] ?? null;
        self::assertIsString($emptyToken);

        $emptyMe = $manageApiClient->request('GET', '/api/me', null, [
            'Authorization' => 'Bearer ' . $emptyToken,
        ]);
        self::assertSame(403, $emptyMe->getStatusCode());
        self::assertSame('forbidden', ApiTestClient::decode($emptyMe)['error'] ?? null);

        $otherClient = $this->newClient();
        $otherRegister = $otherClient->request('POST', '/auth/register', [
            'name' => 'Grace',
            'email' => 'grace@example.com',
            'password' => 'Secret123',
        ], $otherClient->withCsrf());
        self::assertSame(201, $otherRegister->getStatusCode());
        $otherLogin = $otherClient->request('POST', '/auth/login', [
            'email' => 'grace@example.com',
            'password' => 'Secret123',
        ], $otherClient->withCsrf());
        self::assertSame(200, $otherLogin->getStatusCode());
        $foreignDelete = $otherClient->request('DELETE', '/api-tokens/' . $tokenId, null, $otherClient->withCsrf());
        self::assertSame(404, $foreignDelete->getStatusCode());
        self::assertSame('not_found', ApiTestClient::decode($foreignDelete)['error'] ?? null);

        $deleteWithoutCsrf = $client->request('DELETE', '/api-tokens/' . $tokenId);
        self::assertSame(403, $deleteWithoutCsrf->getStatusCode());

        $delete = $client->request('DELETE', '/api-tokens/' . $tokenId, null, $client->withCsrf());
        self::assertSame(204, $delete->getStatusCode());
        self::assertSame('', (string) $delete->getBody());

        $revokedMe = $guest->request('GET', '/api/me', null, ['Authorization' => 'Bearer ' . $plainToken]);
        self::assertSame(401, $revokedMe->getStatusCode());

        $missing = $client->request('DELETE', '/api-tokens/missing-id', null, $client->withCsrf());
        self::assertSame(404, $missing->getStatusCode());

        $listAfter = $client->request('GET', '/api-tokens');
        self::assertSame(200, $listAfter->getStatusCode());
        $remaining = ApiTestClient::decode($listAfter)['tokens'] ?? [];
        self::assertIsArray($remaining);
        self::assertCount(3, $remaining);
        $byId = [];

        foreach ($remaining as $item) {
            if (is_array($item) && is_string($item['id'] ?? null)) {
                $byId[$item['id']] = $item;
            }
        }

        self::assertIsString($byId[$tokenId]['revoked_at'] ?? null);
        self::assertSame('CLI', $byId[$tokenId]['name'] ?? null);
        self::assertArrayHasKey($manageTokenId, $byId);
        self::assertArrayHasKey('revoked_at', $byId[$manageTokenId]);
        self::assertNull($byId[$manageTokenId]['revoked_at']);
    }

    #[Test]
    public function itRequiresAnInteractiveSessionRatherThanRememberMeForApiTokenManagement(): void
    {
        $this->bootApp();
        $client = $this->client();

        $register = $client->request('POST', '/auth/register', [
            'name' => 'Henry',
            'email' => 'henry@example.com',
            'password' => 'Secret123',
        ], $client->withCsrf());
        self::assertSame(201, $register->getStatusCode());

        $login = $client->request('POST', '/auth/login', [
            'email' => 'henry@example.com',
            'password' => 'Secret123',
            'remember' => true,
        ], $client->withCsrf());
        self::assertSame(200, $login->getStatusCode());
        $remember = $client->cookie('renesans_remember');
        self::assertIsString($remember);

        $rememberClient = $this->newClient();
        $rememberClient->setCookie('renesans_remember', $remember);
        $list = $rememberClient->request('GET', '/api-tokens');
        self::assertSame(403, $list->getStatusCode());
        self::assertSame('session_required', ApiTestClient::decode($list)['error'] ?? null);
    }
}
