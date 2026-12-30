<?php

declare(strict_types=1);

namespace Renesans\Auth\Rbac\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Auth\Audit\AuditAction;
use Renesans\Auth\Audit\AuditOutcome;
use Renesans\Auth\Audit\AuditQuery;
use Renesans\Auth\Audit\InMemoryAuditLog;
use Renesans\Auth\Contracts\AuthorizationException;
use Renesans\Auth\Contracts\UserInterface;
use Renesans\Auth\Rbac\AccessControl;
use Renesans\Auth\Rbac\Gate;
use Renesans\Auth\Rbac\InMemoryAccessControlRegistry;
use Renesans\Auth\Rbac\PermissionMatcher;
use Renesans\Auth\Rbac\RevisionAwareAccessControlRegistryInterface;

final class RbacTest extends TestCase
{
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

        $editor = new TestUser('u-1', ['editor'], ['posts.update']);
        self::assertTrue($access->allowsRoleForUser($editor, 'user'));
        self::assertTrue($access->allowsPermissionForUser($editor, 'posts.read'));
        self::assertFalse($access->allowsPermissionForUser($editor, 'users.manage'));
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
        $user = new TestUser('u-1', ['editor'], ['posts.*', 'posts.read']);

        self::assertTrue($gate->allows($user, 'posts.read'));
        self::assertFalse($gate->allows($user, 'posts.delete'));
        self::assertTrue($gate->allows($user, 'posts.*'));
        self::assertTrue($gate->allows(new TestUser('u-2', [], ['*']), 'posts.delete'));
        self::assertTrue($gate->allows($user, 'posts.publish'));
    }

    #[Test]
    public function gateWithRegistryAllowsRolesAndPermissionsFromHierarchy(): void
    {
        $registry = new InMemoryAccessControlRegistry([
            'roles' => [
                'user' => ['permissions' => ['posts.read']],
                'editor' => ['parents' => ['user'], 'permissions' => ['posts.update']],
                'admin' => ['parents' => ['editor'], 'permissions' => ['users.manage']],
            ],
        ]);
        $gate = new Gate($registry);
        $editor = new TestUser('u-1', ['editor']);

        self::assertTrue($gate->allows($editor, 'posts.read'));
        self::assertTrue($gate->allows($editor, 'posts.update'));
        self::assertFalse($gate->allows($editor, 'users.manage'));
        self::assertTrue($gate->allowsRole($editor, 'user'));
        self::assertFalse($gate->allowsRole($editor, 'admin'));
        self::assertFalse($gate->allowsPermission(null, 'posts.read'));
        self::assertFalse($gate->allowsRole($editor, ''));
        self::assertSame($gate, $gate->useAccessControl($registry));
        self::assertNotNull($gate->accessControl());

        try {
            $gate->authorize($editor, 'users.manage');
            self::fail('Expected AuthorizationException');
        } catch (AuthorizationException $exception) {
            self::assertSame('users.manage', $exception->getAbility());
            self::assertSame($editor, $exception->getUser());
            self::assertSame(403, $exception->getCode());
        }
    }

    #[Test]
    public function apiTokenPermissionsRestrictGateAbilities(): void
    {
        $gate = new Gate();
        $user = new TestUser('u-1', ['editor'], ['posts.read', 'posts.update']);

        self::assertTrue($gate->allowsWithPermissions($user, null, 'posts.read'));
        self::assertTrue($gate->allowsWithPermissions($user, ['posts.read'], 'posts.read'));
        self::assertFalse($gate->allowsWithPermissions($user, ['posts.read'], 'posts.update'));
        self::assertFalse($gate->allowsWithPermissions($user, [], 'posts.read'));
        self::assertTrue($gate->allowsWithPermissions($user, ['*'], 'posts.update'));
        $gate->authorizeWithPermissions($user, ['posts.read'], 'posts.read');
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
    public function permissionCheckQueriesRevisionOnceAndBoundsCache(): void
    {
        $spy = new SpyAccessControlRegistry();
        $access = new AccessControl($spy);
        $user = new TestUser('u-1', ['editor'], []);

        self::assertTrue($access->allowsPermissionForUser($user, 'posts.read'));
        self::assertSame(1, $spy->revisionCalls);

        self::assertTrue($access->allowsPermissionForUser($user, 'posts.read'));
        self::assertSame(2, $spy->revisionCalls);

        for ($index = 0; $index < 1500; $index++) {
            $access->allowsRole(['role-' . $index], 'role-' . $index);
        }

        $roleCache = (new \ReflectionProperty(AccessControl::class, 'effectiveRoleCache'))->getValue($access);
        self::assertIsArray($roleCache);
        self::assertLessThanOrEqual(1024, count($roleCache));

        $spy->invalidateCache();
        self::assertTrue($access->allowsRole(['editor'], 'user'));
        $roleCache = (new \ReflectionProperty(AccessControl::class, 'effectiveRoleCache'))->getValue($access);
        self::assertIsArray($roleCache);
        self::assertLessThanOrEqual(2, count($roleCache));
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
        $clock = static function () use (&$now): int {
            return $now;
        };
        $registry = new InMemoryAccessControlRegistry(
            [
                'roles' => [
                    'user' => ['permissions' => ['posts.read']],
                    'editor' => ['parents' => ['user'], 'permissions' => ['posts.update']],
                ],
            ],
            $log,
            $clock,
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

final class TestUser implements UserInterface
{
    /**
     * @param list<string> $roles
     * @param list<string> $permissions
     */
    public function __construct(
        private readonly string $id,
        private readonly array $roles = [],
        private readonly array $permissions = [],
        private readonly ?string $passwordHash = null,
    ) {
    }

    public function getAuthIdentifier(): string
    {
        return $this->id;
    }

    public function getAuthPassword(): ?string
    {
        return $this->passwordHash;
    }

    public function getRoles(): array
    {
        return $this->roles;
    }

    public function getPermissions(): array
    {
        return $this->permissions;
    }

    public function withPassword(string $passwordHash): static
    {
        return new self($this->id, $this->roles, $this->permissions, $passwordHash);
    }
}

final class SpyAccessControlRegistry implements RevisionAwareAccessControlRegistryInterface
{
    public int $permissionsOfCalls = 0;

    public int $revisionCalls = 0;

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
        ++$this->revisionCalls;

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
