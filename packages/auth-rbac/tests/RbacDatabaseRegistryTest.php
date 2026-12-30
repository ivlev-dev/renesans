<?php

declare(strict_types=1);

namespace Renesans\Auth\Rbac\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Renesans\Auth\Audit\AuditAction;
use Renesans\Auth\Audit\AuditOutcome;
use Renesans\Auth\Audit\AuditQuery;
use Renesans\Auth\Audit\InMemoryAuditLog;
use Renesans\Auth\Contracts\AuthException;
use Renesans\Auth\Rbac\AccessControl;
use Renesans\Auth\Rbac\ConnectionAccessControlExecutor;
use Renesans\Auth\Rbac\DatabaseAccessControlRegistry;
use Renesans\Auth\Rbac\RbacSchema;
use Renesans\Auth\Rbac\RbacSqlExecutorInterface;
use Renesans\Auth\Rbac\Tests\Support\RbacDatabaseTestCase;
use Renesans\Auth\Rbac\Tests\Support\RecordingRbacExecutor;
use Renesans\Database\ConnectionInterface;

final class RbacDatabaseRegistryTest extends RbacDatabaseTestCase
{
    #[Test]
    public function supportsCrudHierarchyImplicationsAndUserAssignments(): void
    {
        $this->runSqlite(function (ConnectionInterface $connection): void {
            $now = 1000;
            $clock = static function () use (&$now): int {
                return $now;
            };
            $audit = new InMemoryAuditLog();
            $registry = new DatabaseAccessControlRegistry(
                new ConnectionAccessControlExecutor($connection),
                '',
                $audit,
                $clock,
            );
            $registry->ensureSchema();

            self::assertSame(0, $registry->revision());
            self::assertSame([], $registry->roles());
            self::assertSame([], $registry->permissions());
            self::assertNull($registry->getRole('missing'));
            self::assertNull($registry->getPermission('missing'));
            self::assertFalse($registry->hasRole(''));
            self::assertFalse($registry->hasRole("bad\0role"));
            self::assertFalse($registry->hasPermission('missing'));
            self::assertSame([], $registry->parentsOf('missing'));
            self::assertSame([], $registry->permissionsOf('missing'));
            self::assertSame([], $registry->implicationsOf('missing'));
            self::assertSame([], $registry->rolesForUser('missing'));
            self::assertSame([], $registry->usersForRole('missing'));

            $registry->createRole('user', 'Base role', [], ['posts.read']);

            $now = 1001;
            $registry->addRole('editor', ['user'], ['posts.update', 'reports.*']);

            $now = 1002;
            $registry->createRole('admin', 'Admin', ['editor'], []);
            $registry->createPermission('users.manage', 'Manage users');

            $now = 1003;
            $registry->addPermissionToRole('admin', 'users.manage');

            self::assertSame(['admin', 'editor', 'user'], $registry->getRoles());
            self::assertTrue($registry->hasRole('admin'));
            self::assertFalse($registry->hasRole('ghost'));
            self::assertSame(['editor'], $registry->parentsOf('admin'));
            self::assertSame(['admin'], $registry->childrenOf('editor'));
            self::assertSame(['editor'], $registry->childrenOf('user'));
            self::assertSame(['posts.read'], $registry->permissionsOf('user'));
            self::assertSame(['posts.update', 'reports.*'], $registry->permissionsOf('editor'));
            self::assertSame(['users.manage'], $registry->permissionsOf('admin'));
            self::assertSame(
                ['posts.read', 'posts.update', 'reports.*', 'users.manage'],
                $registry->getPermissions(),
            );
            self::assertTrue($registry->hasPermission('users.manage'));
            self::assertFalse($registry->hasPermission('ghost'));
            self::assertSame([], $registry->implicationsOf('users.manage'));

            $editor = $registry->getRole('editor');
            self::assertSame('editor', $editor['name'] ?? null);
            self::assertNull($editor['description'] ?? null);
            self::assertSame(['user'], $editor['parents']);
            self::assertSame(['posts.update', 'reports.*'], $editor['permissions']);
            self::assertSame(1001, $editor['created_at']);
            self::assertSame(1001, $editor['updated_at']);

            $admin = $registry->getRole('admin');
            self::assertSame('Admin', $admin['description'] ?? null);
            self::assertSame(['editor'], $admin['parents']);
            self::assertSame(['users.manage'], $admin['permissions']);
            self::assertSame(1002, $admin['created_at']);
            self::assertSame(1003, $admin['updated_at']);

            $permission = $registry->getPermission('users.manage');
            self::assertSame('users.manage', $permission['name'] ?? null);
            self::assertSame('Manage users', $permission['description'] ?? null);
            self::assertSame([], $permission['implies']);
            self::assertSame(['admin'], $permission['roles']);
            self::assertSame(1002, $permission['created_at']);

            $now = 1010;
            $registry->updateRole('editor', 'Updated editor', ['user'], ['posts.update']);
            $editor = $registry->getRole('editor');
            self::assertSame('Updated editor', $editor['description'] ?? null);
            self::assertSame(['user'], $editor['parents']);
            self::assertSame(['posts.update'], $editor['permissions']);
            self::assertSame(1001, $editor['created_at']);
            self::assertSame(1010, $editor['updated_at']);

            $now = 1011;
            $registry->setRoleParents('admin', ['editor', 'user']);
            self::assertSame(['editor', 'user'], $registry->parentsOf('admin'));

            $now = 1012;
            $registry->addRole('guest', [], []);
            $registry->addRoleParent('admin', 'guest');
            self::assertSame(['editor', 'guest', 'user'], $registry->parentsOf('admin'));
            $revision = $registry->revision();
            $registry->addRoleParent('admin', 'guest');
            self::assertSame($revision, $registry->revision());
            $registry->removeRoleParent('admin', 'guest');
            self::assertSame(['editor', 'user'], $registry->parentsOf('admin'));
            self::assertGreaterThan($revision, $registry->revision());
            $revision = $registry->revision();
            $registry->removeRoleParent('admin', 'guest');
            self::assertSame($revision, $registry->revision());

            $now = 1020;
            $registry->setRolePermissions('admin', ['users.manage', 'audit.*']);
            self::assertSame(['audit.*', 'users.manage'], $registry->permissionsOf('admin'));

            $revision = $registry->revision();
            $registry->grantRolePermission('admin', 'users.manage');
            self::assertSame($revision, $registry->revision());
            $registry->removePermissionFromRole('admin', 'users.manage');
            self::assertSame(['audit.*'], $registry->permissionsOf('admin'));
            self::assertGreaterThan($revision, $registry->revision());
            $revision = $registry->revision();
            $registry->revokeRolePermission('admin', 'users.manage');
            self::assertSame($revision, $registry->revision());
            $registry->addPermissionToRole('admin', 'users.manage');
            self::assertSame(['audit.*', 'users.manage'], $registry->permissionsOf('admin'));

            $now = 1030;
            $registry->setPermissionImplications('super.manage', ['posts.update', 'posts.manage']);
            self::assertSame(['posts.manage', 'posts.update'], $registry->implicationsOf('super.manage'));
            $registry->setPermissionImplications('posts.manage', ['posts.update']);
            self::assertSame(['posts.update'], $registry->implicationsOf('posts.manage'));
            self::assertSame(['posts.update'], $registry->implicationsOf('super.manage') === ['posts.manage', 'posts.update']
                ? ['posts.update']
                : []);
            $registry->setPermissionImplications('super.manage', ['posts.update']);
            self::assertSame(['posts.update'], $registry->implicationsOf('super.manage'));
            $super = $registry->getPermission('super.manage');
            self::assertNotNull($super);
            self::assertSame(['posts.update'], $super['implies']);
            self::assertSame([], $super['roles']);

            $registry->assignRole('u-1', 'admin');
            $registry->assignRole('u-1', 'editor');
            self::assertSame(['admin', 'editor'], $registry->rolesForUser('u-1'));
            self::assertSame(['u-1'], $registry->usersForRole('admin'));
            self::assertTrue($registry->userHasRole('u-1', 'admin'));
            self::assertFalse($registry->userHasRole('u-1', 'user'));
            $revision = $registry->revision();
            $registry->assignRole('u-1', 'admin');
            self::assertSame($revision, $registry->revision());
            $registry->revokeRole('u-1', 'admin');
            self::assertSame(['editor'], $registry->rolesForUser('u-1'));
            self::assertGreaterThan($revision, $registry->revision());
            $revision = $registry->revision();
            $registry->revokeRole('u-1', 'admin');
            self::assertSame($revision, $registry->revision());

            $registry->deletePermission('users.manage');
            self::assertFalse($registry->hasPermission('users.manage'));
            self::assertNull($registry->getPermission('users.manage'));
            self::assertSame(['audit.*'], $registry->permissionsOf('admin'));
            self::assertNotContains('users.manage', $registry->permissions());

            $registry->assignRole('u-2', 'editor');
            $registry->removeRole('editor');
            self::assertFalse($registry->hasRole('editor'));
            self::assertSame(['user'], $registry->parentsOf('admin'));
            self::assertSame(['admin'], $registry->childrenOf('user'));
            self::assertSame([], $registry->permissionsOf('editor'));
            self::assertSame([], $registry->rolesForUser('u-2'));
            self::assertSame([], $registry->usersForRole('editor'));

            $registry->createRole('temp');
            $registry->deleteRole('temp');
            self::assertFalse($registry->hasRole('temp'));

            $actions = array_map(static fn ($event): string => $event->action, $audit->all());

            foreach ([
                AuditAction::RBAC_ROLE_ADDED,
                AuditAction::RBAC_ROLE_REMOVED,
                AuditAction::RBAC_ROLE_PARENTS_UPDATED,
                AuditAction::RBAC_ROLE_PERMISSIONS_UPDATED,
                AuditAction::RBAC_ROLE_PERMISSION_GRANTED,
                AuditAction::RBAC_ROLE_PERMISSION_REVOKED,
                AuditAction::RBAC_PERMISSION_IMPLICATIONS_UPDATED,
                AuditAction::RBAC_PERMISSION_CREATED,
                AuditAction::RBAC_PERMISSION_DELETED,
                AuditAction::RBAC_USER_ROLE_ASSIGNED,
                AuditAction::RBAC_USER_ROLE_REVOKED,
            ] as $action) {
                self::assertContains($action, $actions);
            }

            $assigned = $audit->find(new AuditQuery(action: AuditAction::RBAC_USER_ROLE_ASSIGNED));
            self::assertNotEmpty($assigned);
            self::assertSame('u-1', $assigned[0]->metadata['user_id'] ?? null);
            self::assertSame('admin', $assigned[0]->metadata['role'] ?? null);
            $createdPermission = $audit->find(new AuditQuery(action: AuditAction::RBAC_PERMISSION_CREATED));
            self::assertSame('users.manage', $createdPermission[0]->metadata['permission'] ?? null);
            $deletedPermission = $audit->find(new AuditQuery(action: AuditAction::RBAC_PERMISSION_DELETED));
            self::assertSame('users.manage', $deletedPermission[0]->metadata['permission'] ?? null);
            $revokedRole = $audit->find(new AuditQuery(action: AuditAction::RBAC_USER_ROLE_REVOKED));
            self::assertSame('admin', $revokedRole[0]->metadata['role'] ?? null);

            foreach ($audit->all() as $event) {
                self::assertSame(AuditOutcome::SUCCESS, $event->outcome);
            }
        });
    }

    #[Test]
    public function validatesConfigurationCreatesPrefixedSchemaAndUsesStandardAdapter(): void
    {
        $this->runSqlite(function (ConnectionInterface $connection): void {
            $prefix = 'pref_';
            $registry = new DatabaseAccessControlRegistry(
                new ConnectionAccessControlExecutor($connection),
                $prefix,
            );
            self::assertSame('sqlite', $registry->driverName());
            self::assertSame($prefix, $registry->tablePrefix());
            self::assertSame($prefix . RbacSchema::ROLES, $registry->tables()[RbacSchema::ROLES] ?? null);
            self::assertStringContainsString(
                'CREATE TABLE IF NOT EXISTS "pref_rbac_roles"',
                implode("\n", $registry->schemaSql()),
            );
            self::assertStringContainsString(
                'CREATE TABLE IF NOT EXISTS `pref_rbac_roles`',
                implode("\n", $registry->schemaSql('mysql')),
            );
            self::assertStringContainsString(
                'CREATE TABLE IF NOT EXISTS "pref_rbac_roles"',
                implode("\n", $registry->schemaSql('pgsql')),
            );

            $registry->ensureSchema();
            $registry->ensureSchema();

            $rows = $connection->query(
                "SELECT name FROM sqlite_master WHERE type = 'table' AND name LIKE ? ORDER BY name",
                [$prefix . 'rbac_%'],
            )->rows();
            $names = [];

            foreach ($rows as $row) {
                self::assertIsString($row['name'] ?? null);
                $names[] = $row['name'];
            }

            sort($names);

            $expected = [];

            foreach (RbacSchema::ALL as $table) {
                $expected[] = $prefix . $table;
            }

            sort($expected);
            self::assertSame($expected, $names);
            self::assertSame(0, $registry->revision());

            $registry->createRole('admin');
            self::assertTrue($registry->hasRole('admin'));

            try {
                new DatabaseAccessControlRegistry(
                    new ConnectionAccessControlExecutor($connection),
                    'bad-prefix',
                );
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }

            $oracle = new class () implements RbacSqlExecutorInterface {
                public function select(string $sql, array $params = []): array
                {
                    return [];
                }

                public function execute(string $sql, array $params = []): int
                {
                    return 0;
                }

                public function transaction(callable $callback): mixed
                {
                    return $callback();
                }

                public function driverName(): string
                {
                    return 'oracle';
                }
            };

            try {
                new DatabaseAccessControlRegistry($oracle);
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        });
    }

    #[Test]
    public function rejectsCyclesInvalidNamesAndKeepsStateUnchanged(): void
    {
        $this->runSqlite(function (ConnectionInterface $connection): void {
            $registry = new DatabaseAccessControlRegistry(new ConnectionAccessControlExecutor($connection));
            $registry->ensureSchema();
            $registry->addRole('a');
            $registry->addRole('b', ['a']);
            $registry->addRole('c', ['b']);
            $registry->setPermissionImplications('one', ['two']);
            $registry->createPermission('existing');
            $revision = $registry->revision();

            $cases = [
                static fn () => $registry->createPermission('existing'),
                static fn () => $registry->deletePermission('ghost'),
                static fn () => $registry->addRole('a'),
                static fn () => $registry->addRole('d', ['ghost']),
                static fn () => $registry->addRole('d', ['d']),
                static fn () => $registry->addRole(''),
                static fn () => $registry->addRole('   '),
                static fn () => $registry->addRole("bad\0role"),
                static fn () => $registry->addRole(str_repeat('a', 192)),
                static fn () => (new ReflectionMethod($registry, 'addRole'))->invoke($registry, 'd', ['x' => 'y']),
                static fn () => (new ReflectionMethod($registry, 'addRole'))->invoke($registry, 'd', [123]),
                static fn () => $registry->createRole('r', "bad\0description"),
                static fn () => $registry->updateRole('a', "bad\0description"),
                static fn () => $registry->setRoleParents('a', ['c']),
                static fn () => $registry->setRoleParents('a', ['a']),
                static fn () => $registry->setRoleParents('a', ['ghost']),
                static fn () => $registry->setRoleParents('ghost', []),
                static fn () => $registry->addRoleParent('a', 'c'),
                static fn () => $registry->addRoleParent('a', 'ghost'),
                static fn () => $registry->addRoleParent('a', 'a'),
                static fn () => $registry->removeRoleParent('ghost', 'a'),
                static fn () => $registry->setRolePermissions('ghost', []),
                static fn () => $registry->grantRolePermission('ghost', 'x'),
                static fn () => $registry->grantRolePermission('a', ''),
                static fn () => $registry->revokeRolePermission('ghost', 'x'),
                static fn () => $registry->revokeRolePermission('a', ''),
                static fn () => $registry->removeRole('ghost'),
                static fn () => $registry->updateRole('a', 'description', ['c']),
                static fn () => $registry->setPermissionImplications('two', ['one']),
                static fn () => $registry->setPermissionImplications('one', ['one']),
                static fn () => $registry->setPermissionImplications('', ['two']),
                static fn () => $registry->assignRole('', 'a'),
                static fn () => $registry->assignRole('u-1', 'ghost'),
                static fn () => $registry->revokeRole('', 'a'),
            ];

            foreach ($cases as $case) {
                try {
                    $case();
                    self::fail('Expected InvalidArgumentException.');
                } catch (InvalidArgumentException) {
                    $this->addToAssertionCount(1);
                }
            }

            self::assertSame($revision, $registry->revision());
            self::assertSame([], $registry->parentsOf('a'));
            self::assertSame(['a'], $registry->parentsOf('b'));
            self::assertSame(['b'], $registry->parentsOf('c'));
            self::assertSame(['two'], $registry->implicationsOf('one'));
            self::assertSame([], $registry->implicationsOf('two'));
            self::assertNull($registry->getRole('a')['description'] ?? null);
            self::assertFalse($registry->hasRole('d'));

            $registry->setPermissionImplications('two', ['three']);
            self::assertSame(['three'], $registry->implicationsOf('two'));
            self::assertSame(['one', 'three', 'two'], array_values(array_filter(
                $registry->permissions(),
                static fn (string $permission): bool => in_array($permission, ['one', 'two', 'three'], true),
            )));

            $registry->setRoleParents('c', ['a']);
            self::assertSame(['a'], $registry->parentsOf('c'));
        });
    }

    #[Test]
    public function cacheInvalidatesAcrossInstancesAndSupportsWildcards(): void
    {
        $this->runSqlite(function (ConnectionInterface $connection): void {
            $registryA = new DatabaseAccessControlRegistry(new ConnectionAccessControlExecutor($connection));
            $registryA->ensureSchema();
            $registryB = new DatabaseAccessControlRegistry(new ConnectionAccessControlExecutor($connection));

            $registryA->createRole('user', null, [], ['posts.read']);
            $registryA->createRole('editor', null, ['user'], ['posts.update']);
            $registryA->createRole('root', null, [], ['*']);
            $registryA->setPermissionImplications('posts.manage', ['posts.update', 'posts.delete']);

            self::assertSame($registryA->revision(), $registryB->revision());

            $access = new AccessControl($registryA);
            self::assertSame(['editor', 'user'], $access->effectiveRoles(['editor']));
            self::assertTrue($access->allowsRole(['editor'], 'user'));
            self::assertFalse($access->allowsRole(['user'], 'editor'));
            self::assertTrue($access->allowsPermission(['editor'], [], 'posts.read'));
            self::assertTrue($access->allowsPermission(['editor'], [], 'posts.update'));
            self::assertFalse($access->allowsPermission(['editor'], [], 'posts.delete'));
            self::assertTrue($access->allowsPermission(['root'], [], 'anything.at.all'));
            self::assertTrue($access->allowsPermission([], ['profile.view'], 'profile.view'));

            $revision = $registryA->revision();
            self::assertSame($revision, $registryB->revision());

            $registryB->grantRolePermission('editor', 'posts.manage');
            self::assertGreaterThan($revision, $registryB->revision());
            self::assertSame($registryB->revision(), $registryA->revision());
            self::assertTrue($access->allowsPermission(['editor'], [], 'posts.delete'));
            self::assertTrue($access->allowsPermission(['editor'], [], 'posts.manage'));

            $revision = $registryA->revision();
            $registryB->revokeRolePermission('editor', 'posts.manage');
            self::assertSame($revision + 1, $registryA->revision());
            self::assertFalse($access->allowsPermission(['editor'], [], 'posts.delete'));

            $registryB->grantRolePermission('editor', 'reports.*');
            self::assertTrue($access->allowsPermission(['editor'], [], 'reports.daily'));
            self::assertTrue($access->allowsPermission(['editor'], [], 'reports.daily.summary'));
            self::assertFalse($access->allowsPermission(['editor'], [], 'reports'));
            self::assertFalse($access->allowsPermission(['editor'], [], 'users.manage'));

            $revision = $registryA->revision();
            $registryA->invalidateCache();
            self::assertSame($revision + 1, $registryA->revision());
            self::assertSame($revision + 1, $registryB->revision());
        });
    }

    #[Test]
    public function parameterizesQueriesAndPreventsSqlInjection(): void
    {
        $this->runSqlite(function (ConnectionInterface $connection): void {
            $recording = new RecordingRbacExecutor(new ConnectionAccessControlExecutor($connection));
            $registry = new DatabaseAccessControlRegistry($recording);
            $registry->ensureSchema();

            $evilRole = "admin'; DROP TABLE rbac_roles; --";
            $evilPermission = "p'; DELETE FROM rbac_permissions; --";
            $evilDescription = "x' OR '1'='1";

            $registry->createRole($evilRole, $evilDescription);
            $registry->grantRolePermission($evilRole, $evilPermission);

            self::assertTrue($registry->hasRole($evilRole));
            self::assertContains($evilRole, $registry->roles());
            self::assertContains($evilPermission, $registry->permissions());
            self::assertSame([$evilPermission], $registry->permissionsOf($evilRole));
            $role = $registry->getRole($evilRole);
            self::assertSame($evilDescription, $role['description'] ?? null);

            $registry->createRole('ok');
            self::assertTrue($registry->hasRole('ok'));

            $sawEvilParam = false;

            foreach ($recording->queries as $query) {
                $sql = $query['sql'];

                if (str_starts_with($sql, 'CREATE TABLE') || str_starts_with($sql, 'CREATE INDEX')) {
                    continue;
                }

                self::assertStringNotContainsString($evilRole, $sql);
                self::assertStringNotContainsString($evilPermission, $sql);
                self::assertStringNotContainsString($evilDescription, $sql);
                self::assertStringNotContainsString('DROP TABLE rbac_roles; --', $sql);
                self::assertStringNotContainsString('DELETE FROM rbac_permissions; --', $sql);

                foreach ($query['params'] as $value) {
                    if ($value === $evilRole) {
                        $sawEvilParam = true;
                    }
                }
            }

            self::assertTrue($sawEvilParam);

            $count = $connection->query('SELECT COUNT(*) AS total FROM rbac_roles')->first();
            self::assertSame(2, (int) ($count['total'] ?? 0));
        });
    }

    #[Test]
    public function rollsBackTransactionsWhenRevisionUpdateFails(): void
    {
        $this->runSqlite(function (ConnectionInterface $connection): void {
            $base = new ConnectionAccessControlExecutor($connection);
            $initial = new DatabaseAccessControlRegistry($base);
            $initial->ensureSchema();
            $initial->createRole('base', null, [], ['base.perm']);
            $revision = $initial->revision();

            $failing = new RecordingRbacExecutor(
                $base,
                static fn (string $sql, array $params): bool => str_starts_with($sql, 'UPDATE ')
                    && str_contains($sql, 'meta_value'),
            );
            $registry = new DatabaseAccessControlRegistry($failing);

            try {
                $registry->createRole('rolled', 'desc', ['base'], ['rolled.perm']);
                self::fail('Expected AuthException.');
            } catch (AuthException $error) {
                self::assertStringContainsString('RBAC database operation failed', $error->getMessage());
            }

            self::assertFalse($initial->hasRole('rolled'));
            self::assertFalse($initial->hasPermission('rolled.perm'));
            self::assertSame([], $initial->parentsOf('rolled'));
            self::assertSame($revision, $initial->revision());

            $rolePermissions = $connection->query(
                'SELECT COUNT(*) AS total FROM rbac_role_permissions WHERE role_name = ?',
                ['rolled'],
            )->first();
            self::assertSame(0, (int) ($rolePermissions['total'] ?? 0));

            $permissions = $connection->query(
                'SELECT COUNT(*) AS total FROM rbac_permissions WHERE name = ?',
                ['rolled.perm'],
            )->first();
            self::assertSame(0, (int) ($permissions['total'] ?? 0));

            $initial->addRole('ok', ['base'], ['ok.perm']);
            self::assertTrue($initial->hasRole('ok'));
            self::assertSame($revision + 1, $initial->revision());

            $initial->createPermission('dup');
            $revision = $initial->revision();

            try {
                $initial->createPermission('dup');
                self::fail('Expected InvalidArgumentException.');
            } catch (InvalidArgumentException) {
                self::assertSame($revision, $initial->revision());
            }
        });
    }
}
