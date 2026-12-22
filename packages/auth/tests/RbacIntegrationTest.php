<?php

declare(strict_types=1);

namespace Renesans\Auth\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Auth\AuthContext;
use Renesans\Auth\Gate;
use Renesans\Auth\GenericUser;
use Renesans\Auth\Rbac\InMemoryAccessControlRegistry;
use Renesans\Auth\RequireAbilityMiddleware;
use Renesans\Auth\RequireRoleMiddleware;
use Renesans\Auth\Tests\Support\AuthTestSupport;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;

final class RbacIntegrationTest extends TestCase
{
    use AuthTestSupport;

    #[Test]
    public function gateContextAndMiddlewareUseRegistry(): void
    {
        $registry = new InMemoryAccessControlRegistry([
            'roles' => [
                'user' => ['permissions' => ['posts.read']],
                'editor' => ['parents' => ['user'], 'permissions' => ['posts.update']],
                'admin' => ['parents' => ['editor'], 'permissions' => ['users.manage']],
            ],
        ]);
        $gate = new Gate($registry);
        $editor = new GenericUser('u-1', null, ['editor']);

        self::assertTrue($gate->allows($editor, 'posts.read'));
        self::assertTrue($gate->allows($editor, 'posts.update'));
        self::assertFalse($gate->allows($editor, 'users.manage'));
        self::assertTrue($gate->allowsRole($editor, 'user'));
        self::assertFalse($gate->allowsRole($editor, 'admin'));
        self::assertFalse($gate->allowsPermission(null, 'posts.read'));
        self::assertFalse($gate->allowsRole($editor, ''));

        $context = new AuthContext($editor, 'session', $gate);
        self::assertTrue($context->hasRole('editor'));
        self::assertTrue($context->hasRole('user'));
        self::assertFalse($context->hasRole('admin'));
        self::assertTrue($context->hasPermission('posts.update'));
        self::assertFalse($context->hasPermission('users.manage'));
        self::assertTrue($context->can('posts.read'));

        $scoped = new AuthContext($editor, 'api', $gate, false, ['posts.update']);
        self::assertTrue($scoped->hasPermission('posts.update'));
        self::assertFalse($scoped->hasPermission('posts.read'));
        self::assertFalse($scoped->can('posts.read'));

        $emptyToken = new AuthContext($editor, 'api', $gate, false, []);
        self::assertFalse($emptyToken->hasPermission('posts.update'));
        self::assertFalse($emptyToken->can('posts.update'));

        $unrestrictedToken = new AuthContext($editor, 'api', $gate, false, null);
        self::assertTrue($unrestrictedToken->hasPermission('posts.read'));
        self::assertTrue($unrestrictedToken->can('posts.read'));

        $handler = $this->handler(static fn (): Response => new Response(200, [], 'ok'));
        $request = (new ServerRequest('GET', 'https://example.com/'))->withAttribute(AuthContext::class, $context);

        self::assertSame(200, (new RequireRoleMiddleware('user'))->process($request, $handler)->getStatusCode());
        self::assertSame(403, (new RequireRoleMiddleware('admin'))->process($request, $handler)->getStatusCode());
        self::assertSame(200, (new RequireAbilityMiddleware('posts.update'))->process($request, $handler)->getStatusCode());
        self::assertSame(403, (new RequireAbilityMiddleware('users.manage'))->process($request, $handler)->getStatusCode());
        self::assertSame(401, (new RequireRoleMiddleware('user'))->process(new ServerRequest('GET', 'https://example.com/'), $handler)->getStatusCode());
    }
}
