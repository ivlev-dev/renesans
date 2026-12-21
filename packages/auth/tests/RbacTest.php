<?php

declare(strict_types=1);

namespace Renesans\Auth\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Auth\Audit\AuditAction;
use Renesans\Auth\Audit\AuditOutcome;
use Renesans\Auth\Audit\AuditQuery;
use Renesans\Auth\Audit\InMemoryAuditLog;
use Renesans\Auth\AuthContext;
use Renesans\Auth\Gate;
use Renesans\Auth\GenericUser;
use Renesans\Auth\RequireAbilityMiddleware;
use Renesans\Auth\RequireRoleMiddleware;
use Renesans\Auth\Rbac\AccessControl;
use Renesans\Auth\Rbac\InMemoryAccessControlRegistry;
use Renesans\Auth\Rbac\PermissionMatcher;
use Renesans\Auth\Rbac\RevisionAwareAccessControlRegistryInterface;
use Renesans\Auth\Tests\Support\AuthTestSupport;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;

final class RbacTest extends TestCase
{
    use AuthTestSupport;

    #[Test]
    public function registrySupportsRoleHierarchyWithoutUpwardEscalation(): void
    {
        $registry = new InMemoryAccessControlRegistry([
            'roles' => [
                'user' => ['permissions' => ['posts.read']],
                'editor' => ['parents' => ['user'], 'permissions' => ['posts.update']],
                'admin' => ['inherits' => ['editor'], 'permissions' => ['users.manage']],
            ],
        ]);
        $access = new AccessControl($registry);

        self::assertSame(['user', 'editor', 'admin'], $registry->roles());
        self::assertTrue($registry->hasRole('admin'));
        self::assertFalse($registry->hasRole('ghost'));
        self::assertSame(['editor'], $registry->parentsOf('admin'));
        self::assertSame(['users.manage'], $registry->permissionsOf('admin'));
        self::assertSame(['admin', 'editor', 'user'], $access->effectiveRoles(['admin']));
        self::assertTrue($access->allowsRole(['admin'], 'admin'));
        self::assertTrue($access->allowsRole(['admin'], 'editor'));
        self::assertTrue($access->allowsRole(['admin'], 'user'));
        self::assertFalse($access->allowsRole(['editor'], 'admin'));
        self::assertFalse($access->allowsRole(['user'], 'editor'));
        self::assertFalse($access->allowsRole([], 'user'));
        self::assertFalse($access->allowsRole(['admin'], ''));

        self::assertTrue($access->allowsPermission(['admin'], [], 'posts.read'));
        self::assertTrue($access->allowsPermission(['admin'], [], 'posts.update'));
        self::assertTrue($access->allowsPermission(['admin'], [], 'users.manage'));
        self::assertFalse($access->allowsPermission(['editor'], [], 'users.manage'));
        self::assertFalse($access->allowsPermission(['user'], [], 'posts.update'));
        self::assertFalse($access->allowsPermission([], [], 'posts.read'));
        self::assertTrue($access->allowsPermission([], ['posts.read'], 'posts.read'));
    }

    #[Test]
    public function permissionImplicationsAndWildcardsAreSupported(): void
    {
        $registry = new InMemoryAccessControlRegistry([
            'roles' => [
                'user' => ['permissions' => ['posts.read']],
                'editor' => ['parents' => ['user'], 'permissions' => ['posts.manage', 'reports.*']],
                'root' => ['permissions' => ['*']],
            ],
            'permissions' => [
                'super.manage' => ['posts.manage'],
                'posts.manage' => ['posts.update', 'posts.delete'],
            ],
        ]);
        $access = new AccessControl($registry);

        $permissions = $access->effectivePermissions(['editor']);
        self::assertContains('posts.read', $permissions);
        self::assertContains('posts.manage', $permissions);
        self::assertContains('posts.update', $permissions);
        self::assertContains('posts.delete', $permissions);
        self::assertContains('reports.*', $permissions);

        self::assertTrue($access->allowsPermission(['editor'], [], 'posts.update'));
        self::assertTrue($access->allowsPermission(['editor'], [], 'reports.daily'));
        self::assertFalse($access->allowsPermission(['editor'], [], 'users.manage'));
        self::assertTrue($access->allowsPermission(['root'], [], 'anything.at.all'));

        self::assertTrue($access->allowsPermission([], ['super.manage'], 'posts.update'));
        self::assertTrue($access->allowsPermission([], ['super.manage'], 'posts.delete'));
        self::assertTrue(PermissionMatcher::matches('posts.*', 'posts.update'));
        self::assertTrue(PermissionMatcher::matches('*', 'posts.update'));
        self::assertFalse(PermissionMatcher::matches('posts.*', 'users.update'));
        self::assertFalse(PermissionMatcher::matches('posts.*', 'posts'));
        self::assertFalse(PermissionMatcher::matches('', 'posts.read'));
        self::assertTrue(PermissionMatcher::matchesLegacy('posts.update', 'posts.update'));
        self::assertFalse(PermissionMatcher::matchesLegacy('posts.*', 'posts.update'));
        self::assertTrue(PermissionMatcher::matchesLegacy('*', 'anything'));
    }

    #[Test]
    public function legacyBehaviorWithoutRegistryIsPreserved(): void
    {
        $gate = new Gate();
        $gate->define('posts.publish', static fn (): bool => true);
        $user = new GenericUser('u-1', null, ['editor'], ['posts.*', 'posts.read']);

        self::assertTrue($gate->allows($user, 'posts.read'));
        self::assertFalse($gate->allows($user, 'posts.delete'));
        self::assertTrue($gate->allows($user, 'posts.*'));
        self::assertTrue($gate->allows(new GenericUser('u-2', null, [], ['*']), 'posts.delete'));
        self::assertTrue($gate->allows($user, 'posts.publish'));

        $context = new AuthContext($user, 'session', $gate);
        self::assertTrue($context->hasRole('editor'));
        self::assertFalse($context->hasRole('admin'));
        self::assertTrue($context->hasPermission('posts.read'));
        self::assertFalse($context->hasPermission('posts.delete'));
        self::assertTrue($context->hasPermission('posts.*'));
        self::assertTrue($context->can('posts.publish'));
    }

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

    #[Test]
    public function cacheIsUsedAndInvalidatedOnMutationOrExplicitCall(): void
    {
        $spy = new SpyAccessControlRegistry();
        $access = new AccessControl($spy);

        self::assertFalse($access->allowsPermission(['editor'], [], 'posts.delete'));
        $initialLookups = $spy->permissionsOfCalls;
        self::assertFalse($access->allowsPermission(['editor'], [], 'posts.delete'));
        self::assertSame($initialLookups, $spy->permissionsOfCalls);

        $spy->grantWithoutRevision('editor', 'posts.delete');
        self::assertFalse($access->allowsPermission(['editor'], [], 'posts.delete'));
        self::assertSame($initialLookups, $spy->permissionsOfCalls);

        $access->invalidateCache();
        self::assertTrue($access->allowsPermission(['editor'], [], 'posts.delete'));
        self::assertGreaterThan($initialLookups, $spy->permissionsOfCalls);

        $spy->removeLastPermission('editor', 'posts.delete');
        self::assertTrue($access->allowsPermission(['editor'], [], 'posts.delete'));
        $spy->invalidateCache();
        self::assertFalse($access->allowsPermission(['editor'], [], 'posts.delete'));

        $mutable = new InMemoryAccessControlRegistry([
            'roles' => ['editor' => ['permissions' => ['posts.update']]],
        ]);
        $mutableAccess = new AccessControl($mutable);
        self::assertFalse($mutableAccess->allowsPermission(['editor'], [], 'posts.delete'));
        $mutable->grantRolePermission('editor', 'posts.delete');
        self::assertTrue($mutableAccess->allowsPermission(['editor'], [], 'posts.delete'));
        $mutable->revokeRolePermission('editor', 'posts.delete');
        self::assertFalse($mutableAccess->allowsPermission(['editor'], [], 'posts.delete'));
    }

    #[Test]
    public function registryRejectsInvalidHierarchyAndCycles(): void
    {
        $registry = new InMemoryAccessControlRegistry([
            'roles' => [
                'a' => [],
                'b' => ['parents' => ['a']],
                'c' => ['parents' => ['b']],
            ],
            'permissions' => [
                'one' => ['two'],
                'two' => ['three'],
            ],
        ]);

        $cases = [
            static fn () => $registry->setRoleParents('a', ['c']),
            static fn () => $registry->setRoleParents('a', ['a']),
            static fn () => $registry->setRoleParents('a', ['ghost']),
            static fn () => $registry->addRole('a'),
            static fn () => $registry->addRole('d', ['ghost']),
            static fn () => $registry->addRole('d', ['d']),
            static fn () => $registry->setRoleParents('ghost', []),
            static fn () => $registry->grantRolePermission('ghost', 'x'),
            static fn () => $registry->grantRolePermission('a', ''),
            static fn () => $registry->removeRole('ghost'),
            static fn () => $registry->setPermissionImplications('three', ['one']),
            static fn () => $registry->setPermissionImplications('one', ['one']),
            static fn () => new InMemoryAccessControlRegistry(['unknown' => []]),
            static fn () => new InMemoryAccessControlRegistry(['roles' => ['x' => ['parents' => ['missing']]]]),
            static fn () => new InMemoryAccessControlRegistry(['roles' => ['x' => ['parents' => ['y']], 'y' => ['parents' => ['x']]]]),
        ];

        foreach ($cases as $call) {
            try {
                $call();
                self::fail('Expected InvalidArgumentException.');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }

        $registry->removeRole('b');
        self::assertSame([], $registry->parentsOf('c'));
    }

    #[Test]
    public function registryMutationsAreAudited(): void
    {
        $log = new InMemoryAuditLog();
        $now = 500;
        $registry = new InMemoryAccessControlRegistry(
            [
                'roles' => [
                    'user' => ['permissions' => ['posts.read']],
                    'editor' => ['parents' => ['user'], 'permissions' => ['posts.update']],
                ],
            ],
            $log,
            $this->clock($now),
        );

        $registry->addRole('admin', ['editor'], ['users.manage']);
        $registry->setRoleParents('admin', ['editor', 'user']);
        $registry->grantRolePermission('editor', 'posts.delete');
        $registry->revokeRolePermission('editor', 'posts.delete');
        $registry->setPermissionImplications('posts.manage', ['posts.update']);
        $registry->removeRole('admin');

        $actions = array_map(static fn ($event): string => $event->action, $log->all());
        self::assertSame([
            AuditAction::RBAC_ROLE_ADDED,
            AuditAction::RBAC_ROLE_PARENTS_UPDATED,
            AuditAction::RBAC_ROLE_PERMISSION_GRANTED,
            AuditAction::RBAC_ROLE_PERMISSION_REVOKED,
            AuditAction::RBAC_PERMISSION_IMPLICATIONS_UPDATED,
            AuditAction::RBAC_ROLE_REMOVED,
        ], $actions);
        self::assertSame(AuditOutcome::SUCCESS, $log->all()[0]->outcome);
        self::assertSame(500, $log->all()[0]->timestamp);
        self::assertSame('admin', $log->find(new AuditQuery(action: AuditAction::RBAC_ROLE_ADDED))[0]->metadata['role'] ?? null);
        self::assertSame(
            'posts.delete',
            $log->find(new AuditQuery(action: AuditAction::RBAC_ROLE_PERMISSION_GRANTED))[0]->metadata['permission'] ?? null,
        );
    }
}

final class SpyAccessControlRegistry implements RevisionAwareAccessControlRegistryInterface
{
    public int $permissionsOfCalls = 0;

    private int $revision = 0;

    /**
     * @var array<string, list<string>>
     */
    private array $parents = ['editor' => ['user'], 'user' => []];

    /**
     * @var array<string, list<string>>
     */
    private array $permissions = ['editor' => ['posts.update'], 'user' => ['posts.read']];

    public function roles(): array
    {
        return array_keys($this->parents);
    }

    public function hasRole(string $role): bool
    {
        return isset($this->parents[$role]);
    }

    public function parentsOf(string $role): array
    {
        return $this->parents[$role] ?? [];
    }

    public function permissionsOf(string $role): array
    {
        ++$this->permissionsOfCalls;

        return $this->permissions[$role] ?? [];
    }

    public function implicationsOf(string $permission): array
    {
        return [];
    }

    public function permissions(): array
    {
        return ['posts.update', 'posts.read', 'posts.delete'];
    }

    public function revision(): int
    {
        return $this->revision;
    }

    public function grantWithoutRevision(string $role, string $permission): void
    {
        $this->permissions[$role][] = $permission;
    }

    public function removeLastPermission(string $role, string $permission): void
    {
        $this->permissions[$role] = array_values(array_filter(
            $this->permissions[$role],
            static fn (string $item): bool => $item !== $permission,
        ));
    }

    public function invalidateCache(): void
    {
        ++$this->revision;
    }
}
