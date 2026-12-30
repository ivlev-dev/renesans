<?php

declare(strict_types=1);

namespace Renesans\Auth\Rbac;

use Closure;
use InvalidArgumentException;
use Renesans\Auth\Audit\AuditAction;
use Renesans\Auth\Audit\AuditLogInterface;
use Renesans\Auth\Audit\AuditTrail;
use Renesans\Auth\Contracts\AuthException;

final class DatabaseAccessControlRegistry implements MutableAccessControlRegistryInterface, RevisionAwareAccessControlRegistryInterface
{
    private const string REVISION_KEY = 'revision';

    private const int MAX_NAME_LENGTH = 191;

    private readonly RbacSchema $schema;

    private readonly string $driver;

    private readonly AuditTrail $audit;

    /**
     * @var Closure(): int
     */
    private readonly Closure $clock;

    /**
     * @param Closure(): int|null $clock
     */
    public function __construct(
        private readonly RbacSqlExecutorInterface $executor,
        string $tablePrefix = '',
        AuditLogInterface|AuditTrail|null $audit = null,
        ?Closure $clock = null,
    ) {
        $this->schema = new RbacSchema($tablePrefix);
        $this->driver = RbacSchema::normalizeDriver($executor->driverName());
        $this->audit = AuditTrail::resolve($audit, $clock);
        $this->clock = $clock ?? static fn (): int => time();
    }

    public function tablePrefix(): string
    {
        return $this->schema->tablePrefix();
    }

    /**
     * @return array<string, string>
     */
    public function tables(): array
    {
        return $this->schema->tables();
    }

    public function driverName(): string
    {
        return $this->driver;
    }

    /**
     * @return list<string>
     */
    public function schemaSql(?string $driver = null): array
    {
        return $this->schema->upSql($driver ?? $this->driver);
    }

    public function ensureSchema(): void
    {
        $this->run(function (): void {
            foreach ($this->schemaSql() as $statement) {
                $this->executor->execute($statement);
            }

            $this->ensureRevisionRow();
        });
    }

    /**
     * @return list<string>
     */
    public function roles(): array
    {
        return $this->run(function (): array {
            $rows = $this->executor->select(
                'SELECT ' . $this->column('name')
                . ' FROM ' . $this->table(RbacSchema::ROLES)
                . ' ORDER BY ' . $this->column('name') . ' ASC',
            );
            $roles = [];

            foreach ($rows as $row) {
                $roles[] = self::decodeString($row['name'] ?? null, 'name');
            }

            return $roles;
        });
    }

    /**
     * @return list<string>
     */
    public function getRoles(): array
    {
        return $this->roles();
    }

    public function hasRole(string $role): bool
    {
        if (!self::isValidName($role)) {
            return false;
        }

        return $this->run(fn (): bool => $this->roleExists($role));
    }

    /**
     * @return array{
     *     name: string,
     *     description: ?string,
     *     parents: list<string>,
     *     permissions: list<string>,
     *     created_at: int,
     *     updated_at: int
     * }|null
     */
    public function getRole(string $role): ?array
    {
        if (!self::isValidName($role)) {
            return null;
        }

        return $this->run(function () use ($role): ?array {
            $rows = $this->executor->select(
                'SELECT ' . $this->column('name') . ', ' . $this->column('description') . ', '
                . $this->column('created_at') . ', ' . $this->column('updated_at')
                . ' FROM ' . $this->table(RbacSchema::ROLES)
                . ' WHERE ' . $this->column('name') . ' = ?',
                [$role],
            );
            $row = $rows[0] ?? null;

            if ($row === null) {
                return null;
            }

            return [
                'name' => self::decodeString($row['name'] ?? null, 'name'),
                'description' => self::decodeNullableString($row['description'] ?? null, 'description'),
                'parents' => $this->fetchRoleParents($role),
                'permissions' => $this->fetchRolePermissions($role),
                'created_at' => self::decodeInt($row['created_at'] ?? null, 'created_at'),
                'updated_at' => self::decodeInt($row['updated_at'] ?? null, 'updated_at'),
            ];
        });
    }

    /**
     * @return list<string>
     */
    public function parentsOf(string $role): array
    {
        if (!self::isValidName($role)) {
            return [];
        }

        return $this->run(fn (): array => $this->fetchRoleParents($role));
    }

    /**
     * @return list<string>
     */
    public function childrenOf(string $role): array
    {
        if (!self::isValidName($role)) {
            return [];
        }

        return $this->run(function () use ($role): array {
            $rows = $this->executor->select(
                'SELECT ' . $this->column('role_name')
                . ' FROM ' . $this->table(RbacSchema::ROLE_PARENTS)
                . ' WHERE ' . $this->column('parent_role_name') . ' = ?'
                . ' ORDER BY ' . $this->column('role_name') . ' ASC',
                [$role],
            );
            $roles = [];

            foreach ($rows as $row) {
                $roles[] = self::decodeString($row['role_name'] ?? null, 'role_name');
            }

            return $roles;
        });
    }

    /**
     * @return list<string>
     */
    public function permissionsOf(string $role): array
    {
        if (!self::isValidName($role)) {
            return [];
        }

        return $this->run(fn (): array => $this->fetchRolePermissions($role));
    }

    /**
     * @return list<string>
     */
    public function implicationsOf(string $permission): array
    {
        if (!self::isValidName($permission)) {
            return [];
        }

        return $this->run(fn (): array => $this->fetchPermissionImplications($permission));
    }

    /**
     * @return list<string>
     */
    public function permissions(): array
    {
        return $this->run(function (): array {
            $rows = $this->executor->select(
                'SELECT ' . $this->column('name')
                . ' FROM ' . $this->table(RbacSchema::PERMISSIONS)
                . ' ORDER BY ' . $this->column('name') . ' ASC',
            );
            $permissions = [];

            foreach ($rows as $row) {
                $permissions[] = self::decodeString($row['name'] ?? null, 'name');
            }

            return $permissions;
        });
    }

    /**
     * @return list<string>
     */
    public function getPermissions(): array
    {
        return $this->permissions();
    }

    public function hasPermission(string $permission): bool
    {
        if (!self::isValidName($permission)) {
            return false;
        }

        return $this->run(fn (): bool => $this->permissionExists($permission));
    }

    /**
     * @return array{
     *     name: string,
     *     description: ?string,
     *     implies: list<string>,
     *     roles: list<string>,
     *     created_at: int,
     *     updated_at: int
     * }|null
     */
    public function getPermission(string $permission): ?array
    {
        if (!self::isValidName($permission)) {
            return null;
        }

        return $this->run(function () use ($permission): ?array {
            $rows = $this->executor->select(
                'SELECT ' . $this->column('name') . ', ' . $this->column('description') . ', '
                . $this->column('created_at') . ', ' . $this->column('updated_at')
                . ' FROM ' . $this->table(RbacSchema::PERMISSIONS)
                . ' WHERE ' . $this->column('name') . ' = ?',
                [$permission],
            );
            $row = $rows[0] ?? null;

            if ($row === null) {
                return null;
            }

            $roleRows = $this->executor->select(
                'SELECT ' . $this->column('role_name')
                . ' FROM ' . $this->table(RbacSchema::ROLE_PERMISSIONS)
                . ' WHERE ' . $this->column('permission_name') . ' = ?'
                . ' ORDER BY ' . $this->column('role_name') . ' ASC',
                [$permission],
            );
            $roles = [];

            foreach ($roleRows as $roleRow) {
                $roles[] = self::decodeString($roleRow['role_name'] ?? null, 'role_name');
            }

            return [
                'name' => self::decodeString($row['name'] ?? null, 'name'),
                'description' => self::decodeNullableString($row['description'] ?? null, 'description'),
                'implies' => $this->fetchPermissionImplications($permission),
                'roles' => $roles,
                'created_at' => self::decodeInt($row['created_at'] ?? null, 'created_at'),
                'updated_at' => self::decodeInt($row['updated_at'] ?? null, 'updated_at'),
            ];
        });
    }

    public function revision(): int
    {
        return $this->run(function (): int {
            $rows = $this->executor->select(
                'SELECT ' . $this->column('meta_value')
                . ' FROM ' . $this->table(RbacSchema::META)
                . ' WHERE ' . $this->column('meta_key') . ' = ?',
                [self::REVISION_KEY],
            );
            $row = $rows[0] ?? null;

            if ($row === null) {
                return 0;
            }

            return self::decodeInt($row['meta_value'] ?? null, 'meta_value');
        });
    }

    /**
     * @param list<string> $parents
     * @param list<string> $permissions
     */
    public function addRole(string $role, array $parents = [], array $permissions = []): void
    {
        $this->createRole($role, null, $parents, $permissions);
    }

    /**
     * @param list<string> $parents
     * @param list<string> $permissions
     */
    public function createRole(
        string $role,
        ?string $description = null,
        array $parents = [],
        array $permissions = [],
    ): void {
        $role = self::assertName($role, 'Role');
        $description = self::assertDescription($description);
        $normalizedParents = self::normalizeList($parents, 'Role parents');
        $normalizedPermissions = self::normalizeList($permissions, 'Role permissions');

        $this->run(function () use ($role, $description, $normalizedParents, $normalizedPermissions): void {
            $this->executor->transaction(function () use ($role, $description, $normalizedParents, $normalizedPermissions): void {
                if ($this->roleExists($role)) {
                    throw new InvalidArgumentException(sprintf('Role "%s" is already defined.', $role));
                }

                $this->assertParentsValid($role, $normalizedParents);
                $now = $this->now();

                $this->executor->execute(
                    'INSERT INTO ' . $this->table(RbacSchema::ROLES)
                    . ' (' . $this->column('name') . ', ' . $this->column('description') . ', '
                    . $this->column('created_at') . ', ' . $this->column('updated_at') . ')'
                    . ' VALUES (?, ?, ?, ?)',
                    [$role, $description, $now, $now],
                );

                foreach ($normalizedParents as $parent) {
                    $this->executor->execute(
                        'INSERT INTO ' . $this->table(RbacSchema::ROLE_PARENTS)
                        . ' (' . $this->column('role_name') . ', ' . $this->column('parent_role_name') . ')'
                        . ' VALUES (?, ?)',
                        [$role, $parent],
                    );
                }

                $this->replaceRolePermissions($role, $normalizedPermissions);
                $this->incrementRevision();
            });
        });

        $this->audit->record(
            AuditAction::RBAC_ROLE_ADDED,
            resource: 'role:' . $role,
            metadata: ['role' => $role, 'parents' => $normalizedParents, 'permissions' => $normalizedPermissions],
        );
    }

    public function removeRole(string $role): void
    {
        $role = self::assertName($role, 'Role');

        $this->run(function () use ($role): void {
            $this->executor->transaction(function () use ($role): void {
                $this->assertRoleExists($role);
                $this->executor->execute(
                    'DELETE FROM ' . $this->table(RbacSchema::ROLE_PERMISSIONS)
                    . ' WHERE ' . $this->column('role_name') . ' = ?',
                    [$role],
                );
                $this->executor->execute(
                    'DELETE FROM ' . $this->table(RbacSchema::ROLE_PARENTS)
                    . ' WHERE ' . $this->column('role_name') . ' = ?'
                    . ' OR ' . $this->column('parent_role_name') . ' = ?',
                    [$role, $role],
                );
                $this->executor->execute(
                    'DELETE FROM ' . $this->table(RbacSchema::USER_ROLES)
                    . ' WHERE ' . $this->column('role_name') . ' = ?',
                    [$role],
                );
                $this->executor->execute(
                    'DELETE FROM ' . $this->table(RbacSchema::ROLES)
                    . ' WHERE ' . $this->column('name') . ' = ?',
                    [$role],
                );
                $this->incrementRevision();
            });
        });

        $this->audit->record(
            AuditAction::RBAC_ROLE_REMOVED,
            resource: 'role:' . $role,
            metadata: ['role' => $role],
        );
    }

    public function deleteRole(string $role): void
    {
        $this->removeRole($role);
    }

    /**
     * @param list<string>|null $parents
     * @param list<string>|null $permissions
     */
    public function updateRole(
        string $role,
        ?string $description = null,
        ?array $parents = null,
        ?array $permissions = null,
    ): void {
        $role = self::assertName($role, 'Role');
        $description = self::assertDescription($description);
        $normalizedParents = $parents === null ? null : self::normalizeList($parents, 'Role parents');
        $normalizedPermissions = $permissions === null
            ? null
            : self::normalizeList($permissions, 'Role permissions');

        $this->run(function () use ($role, $description, $normalizedParents, $normalizedPermissions): void {
            $this->executor->transaction(function () use ($role, $description, $normalizedParents, $normalizedPermissions): void {
                $this->assertRoleExists($role);

                if ($description === null && $normalizedParents === null && $normalizedPermissions === null) {
                    return;
                }

                if ($normalizedParents !== null) {
                    $this->assertParentsValid($role, $normalizedParents);

                    if ($this->wouldCreateRoleCycle($role, $normalizedParents)) {
                        throw new InvalidArgumentException(sprintf(
                            'Role hierarchy cycle detected while updating role "%s".',
                            $role,
                        ));
                    }
                }

                if ($description !== null) {
                    $this->executor->execute(
                        'UPDATE ' . $this->table(RbacSchema::ROLES)
                        . ' SET ' . $this->column('description') . ' = ?, '
                        . $this->column('updated_at') . ' = ?'
                        . ' WHERE ' . $this->column('name') . ' = ?',
                        [$description, $this->now(), $role],
                    );
                }

                if ($normalizedParents !== null) {
                    $this->replaceRoleParents($role, $normalizedParents);
                    $this->touchRole($role);
                }

                if ($normalizedPermissions !== null) {
                    $this->replaceRolePermissions($role, $normalizedPermissions);
                    $this->touchRole($role);
                }

                $this->incrementRevision();
            });
        });

        if ($normalizedParents !== null) {
            $this->audit->record(
                AuditAction::RBAC_ROLE_PARENTS_UPDATED,
                resource: 'role:' . $role,
                metadata: ['role' => $role, 'parents' => $normalizedParents],
            );
        }

        if ($normalizedPermissions !== null) {
            $this->audit->record(
                AuditAction::RBAC_ROLE_PERMISSIONS_UPDATED,
                resource: 'role:' . $role,
                metadata: ['role' => $role, 'permissions' => $normalizedPermissions],
            );
        }
    }

    /**
     * @param list<string> $parents
     */
    public function setRoleParents(string $role, array $parents): void
    {
        $role = self::assertName($role, 'Role');
        $normalized = self::normalizeList($parents, 'Role parents');

        $this->run(function () use ($role, $normalized): void {
            $this->executor->transaction(function () use ($role, $normalized): void {
                $this->assertRoleExists($role);
                $this->assertParentsValid($role, $normalized);

                if ($this->wouldCreateRoleCycle($role, $normalized)) {
                    throw new InvalidArgumentException(sprintf(
                        'Role hierarchy cycle detected while updating role "%s".',
                        $role,
                    ));
                }

                $this->replaceRoleParents($role, $normalized);
                $this->touchRole($role);
                $this->incrementRevision();
            });
        });

        $this->audit->record(
            AuditAction::RBAC_ROLE_PARENTS_UPDATED,
            resource: 'role:' . $role,
            metadata: ['role' => $role, 'parents' => $normalized],
        );
    }

    public function addRoleParent(string $role, string $parent): void
    {
        $role = self::assertName($role, 'Role');
        $parent = self::assertName($parent, 'Role parent');
        $changed = false;
        $finalParents = [];

        $this->run(function () use ($role, $parent, &$changed, &$finalParents): void {
            $this->executor->transaction(function () use ($role, $parent, &$changed, &$finalParents): void {
                $this->assertRoleExists($role);

                if ($parent === $role) {
                    throw new InvalidArgumentException(sprintf('Role "%s" cannot inherit itself.', $role));
                }

                if (!$this->roleExists($parent)) {
                    throw new InvalidArgumentException(sprintf(
                        'Unknown parent role "%s" for role "%s".',
                        $parent,
                        $role,
                    ));
                }

                $existing = $this->executor->select(
                    'SELECT 1 AS present FROM ' . $this->table(RbacSchema::ROLE_PARENTS)
                    . ' WHERE ' . $this->column('role_name') . ' = ?'
                    . ' AND ' . $this->column('parent_role_name') . ' = ?',
                    [$role, $parent],
                );

                if ($existing !== []) {
                    return;
                }

                $current = $this->fetchRoleParents($role);
                $candidate = [...$current, $parent];

                if ($this->wouldCreateRoleCycle($role, $candidate)) {
                    throw new InvalidArgumentException(sprintf(
                        'Role hierarchy cycle detected while updating role "%s".',
                        $role,
                    ));
                }

                $this->executor->execute(
                    'INSERT INTO ' . $this->table(RbacSchema::ROLE_PARENTS)
                    . ' (' . $this->column('role_name') . ', ' . $this->column('parent_role_name') . ')'
                    . ' VALUES (?, ?)',
                    [$role, $parent],
                );
                $this->touchRole($role);
                $this->incrementRevision();
                $changed = true;
                $finalParents = $this->fetchRoleParents($role);
            });
        });

        if ($changed) {
            $this->audit->record(
                AuditAction::RBAC_ROLE_PARENTS_UPDATED,
                resource: 'role:' . $role,
                metadata: ['role' => $role, 'parents' => $finalParents],
            );
        }
    }

    public function removeRoleParent(string $role, string $parent): void
    {
        $role = self::assertName($role, 'Role');
        $parent = self::assertName($parent, 'Role parent');
        $changed = false;
        $finalParents = [];

        $this->run(function () use ($role, $parent, &$changed, &$finalParents): void {
            $this->executor->transaction(function () use ($role, $parent, &$changed, &$finalParents): void {
                $this->assertRoleExists($role);
                $deleted = $this->executor->execute(
                    'DELETE FROM ' . $this->table(RbacSchema::ROLE_PARENTS)
                    . ' WHERE ' . $this->column('role_name') . ' = ?'
                    . ' AND ' . $this->column('parent_role_name') . ' = ?',
                    [$role, $parent],
                );

                if ($deleted === 0) {
                    return;
                }

                $this->touchRole($role);
                $this->incrementRevision();
                $changed = true;
                $finalParents = $this->fetchRoleParents($role);
            });
        });

        if ($changed) {
            $this->audit->record(
                AuditAction::RBAC_ROLE_PARENTS_UPDATED,
                resource: 'role:' . $role,
                metadata: ['role' => $role, 'parents' => $finalParents],
            );
        }
    }

    /**
     * @param list<string> $permissions
     */
    public function setRolePermissions(string $role, array $permissions): void
    {
        $role = self::assertName($role, 'Role');
        $normalized = self::normalizeList($permissions, 'Role permissions');

        $this->run(function () use ($role, $normalized): void {
            $this->executor->transaction(function () use ($role, $normalized): void {
                $this->assertRoleExists($role);
                $this->replaceRolePermissions($role, $normalized);
                $this->touchRole($role);
                $this->incrementRevision();
            });
        });

        $this->audit->record(
            AuditAction::RBAC_ROLE_PERMISSIONS_UPDATED,
            resource: 'role:' . $role,
            metadata: ['role' => $role, 'permissions' => $normalized],
        );
    }

    public function grantRolePermission(string $role, string $permission): void
    {
        $role = self::assertName($role, 'Role');
        $permission = self::assertName($permission, 'Permission');
        $changed = false;

        $this->run(function () use ($role, $permission, &$changed): void {
            $this->executor->transaction(function () use ($role, $permission, &$changed): void {
                $this->assertRoleExists($role);
                $existing = $this->executor->select(
                    'SELECT 1 AS present FROM ' . $this->table(RbacSchema::ROLE_PERMISSIONS)
                    . ' WHERE ' . $this->column('role_name') . ' = ?'
                    . ' AND ' . $this->column('permission_name') . ' = ?',
                    [$role, $permission],
                );

                if ($existing !== []) {
                    return;
                }

                $this->ensurePermissionRow($permission);
                $this->executor->execute(
                    'INSERT INTO ' . $this->table(RbacSchema::ROLE_PERMISSIONS)
                    . ' (' . $this->column('role_name') . ', ' . $this->column('permission_name') . ')'
                    . ' VALUES (?, ?)',
                    [$role, $permission],
                );
                $this->touchRole($role);
                $this->incrementRevision();
                $changed = true;
            });
        });

        if ($changed) {
            $this->audit->record(
                AuditAction::RBAC_ROLE_PERMISSION_GRANTED,
                resource: 'role:' . $role,
                metadata: ['role' => $role, 'permission' => $permission],
            );
        }
    }

    public function addPermissionToRole(string $role, string $permission): void
    {
        $this->grantRolePermission($role, $permission);
    }

    public function revokeRolePermission(string $role, string $permission): void
    {
        $role = self::assertName($role, 'Role');
        $permission = self::assertName($permission, 'Permission');
        $changed = false;

        $this->run(function () use ($role, $permission, &$changed): void {
            $this->executor->transaction(function () use ($role, $permission, &$changed): void {
                $this->assertRoleExists($role);
                $deleted = $this->executor->execute(
                    'DELETE FROM ' . $this->table(RbacSchema::ROLE_PERMISSIONS)
                    . ' WHERE ' . $this->column('role_name') . ' = ?'
                    . ' AND ' . $this->column('permission_name') . ' = ?',
                    [$role, $permission],
                );

                if ($deleted === 0) {
                    return;
                }

                $this->touchRole($role);
                $this->incrementRevision();
                $changed = true;
            });
        });

        if ($changed) {
            $this->audit->record(
                AuditAction::RBAC_ROLE_PERMISSION_REVOKED,
                resource: 'role:' . $role,
                metadata: ['role' => $role, 'permission' => $permission],
            );
        }
    }

    public function removePermissionFromRole(string $role, string $permission): void
    {
        $this->revokeRolePermission($role, $permission);
    }

    public function createPermission(string $permission, ?string $description = null): void
    {
        $permission = self::assertName($permission, 'Permission');
        $description = self::assertDescription($description);

        $this->run(function () use ($permission, $description): void {
            $this->executor->transaction(function () use ($permission, $description): void {
                if ($this->permissionExists($permission)) {
                    throw new InvalidArgumentException(sprintf(
                        'Permission "%s" is already defined.',
                        $permission,
                    ));
                }

                $now = $this->now();
                $this->executor->execute(
                    'INSERT INTO ' . $this->table(RbacSchema::PERMISSIONS)
                    . ' (' . $this->column('name') . ', ' . $this->column('description') . ', '
                    . $this->column('created_at') . ', ' . $this->column('updated_at') . ')'
                    . ' VALUES (?, ?, ?, ?)',
                    [$permission, $description, $now, $now],
                );
                $this->incrementRevision();
            });
        });

        $this->audit->record(
            AuditAction::RBAC_PERMISSION_CREATED,
            resource: 'permission:' . $permission,
            metadata: ['permission' => $permission, 'description' => $description],
        );
    }

    public function deletePermission(string $permission): void
    {
        $permission = self::assertName($permission, 'Permission');

        $this->run(function () use ($permission): void {
            $this->executor->transaction(function () use ($permission): void {
                $this->assertPermissionExists($permission);
                $this->executor->execute(
                    'DELETE FROM ' . $this->table(RbacSchema::ROLE_PERMISSIONS)
                    . ' WHERE ' . $this->column('permission_name') . ' = ?',
                    [$permission],
                );
                $this->executor->execute(
                    'DELETE FROM ' . $this->table(RbacSchema::PERMISSION_IMPLICATIONS)
                    . ' WHERE ' . $this->column('permission_name') . ' = ?'
                    . ' OR ' . $this->column('implies_permission_name') . ' = ?',
                    [$permission, $permission],
                );
                $this->executor->execute(
                    'DELETE FROM ' . $this->table(RbacSchema::PERMISSIONS)
                    . ' WHERE ' . $this->column('name') . ' = ?',
                    [$permission],
                );
                $this->incrementRevision();
            });
        });

        $this->audit->record(
            AuditAction::RBAC_PERMISSION_DELETED,
            resource: 'permission:' . $permission,
            metadata: ['permission' => $permission],
        );
    }

    /**
     * @param list<string> $implies
     */
    public function setPermissionImplications(string $permission, array $implies): void
    {
        $permission = self::assertName($permission, 'Permission');
        $normalized = self::normalizeList($implies, 'Permission implications');

        $this->run(function () use ($permission, $normalized): void {
            $this->executor->transaction(function () use ($permission, $normalized): void {
                if ($this->wouldCreatePermissionCycle($permission, $normalized)) {
                    throw new InvalidArgumentException(sprintf(
                        'Permission hierarchy cycle detected for "%s".',
                        $permission,
                    ));
                }

                $now = $this->now();
                $this->ensurePermissionRow($permission, $now);

                foreach ($normalized as $implied) {
                    $this->ensurePermissionRow($implied, $now);
                }

                $this->executor->execute(
                    'DELETE FROM ' . $this->table(RbacSchema::PERMISSION_IMPLICATIONS)
                    . ' WHERE ' . $this->column('permission_name') . ' = ?',
                    [$permission],
                );

                foreach ($normalized as $implied) {
                    $this->executor->execute(
                        'INSERT INTO ' . $this->table(RbacSchema::PERMISSION_IMPLICATIONS)
                        . ' (' . $this->column('permission_name') . ', '
                        . $this->column('implies_permission_name') . ')'
                        . ' VALUES (?, ?)',
                        [$permission, $implied],
                    );
                }

                $this->touchPermission($permission);
                $this->incrementRevision();
            });
        });

        $this->audit->record(
            AuditAction::RBAC_PERMISSION_IMPLICATIONS_UPDATED,
            resource: 'permission:' . $permission,
            metadata: ['permission' => $permission, 'implies' => $normalized],
        );
    }

    public function assignRole(string $userId, string $role): void
    {
        $userId = self::assertName($userId, 'User identifier');
        $role = self::assertName($role, 'Role');
        $changed = false;

        $this->run(function () use ($userId, $role, &$changed): void {
            $this->executor->transaction(function () use ($userId, $role, &$changed): void {
                $this->assertRoleExists($role);
                $existing = $this->executor->select(
                    'SELECT 1 AS present FROM ' . $this->table(RbacSchema::USER_ROLES)
                    . ' WHERE ' . $this->column('user_id') . ' = ?'
                    . ' AND ' . $this->column('role_name') . ' = ?',
                    [$userId, $role],
                );

                if ($existing !== []) {
                    return;
                }

                $this->executor->execute(
                    'INSERT INTO ' . $this->table(RbacSchema::USER_ROLES)
                    . ' (' . $this->column('user_id') . ', ' . $this->column('role_name') . ')'
                    . ' VALUES (?, ?)',
                    [$userId, $role],
                );
                $this->incrementRevision();
                $changed = true;
            });
        });

        if ($changed) {
            $this->audit->record(
                AuditAction::RBAC_USER_ROLE_ASSIGNED,
                resource: 'user:' . $userId,
                metadata: ['user_id' => $userId, 'role' => $role],
            );
        }
    }

    public function revokeRole(string $userId, string $role): void
    {
        $userId = self::assertName($userId, 'User identifier');
        $role = self::assertName($role, 'Role');
        $changed = false;

        $this->run(function () use ($userId, $role, &$changed): void {
            $this->executor->transaction(function () use ($userId, $role, &$changed): void {
                $deleted = $this->executor->execute(
                    'DELETE FROM ' . $this->table(RbacSchema::USER_ROLES)
                    . ' WHERE ' . $this->column('user_id') . ' = ?'
                    . ' AND ' . $this->column('role_name') . ' = ?',
                    [$userId, $role],
                );

                if ($deleted === 0) {
                    return;
                }

                $this->incrementRevision();
                $changed = true;
            });
        });

        if ($changed) {
            $this->audit->record(
                AuditAction::RBAC_USER_ROLE_REVOKED,
                resource: 'user:' . $userId,
                metadata: ['user_id' => $userId, 'role' => $role],
            );
        }
    }

    /**
     * @return list<string>
     */
    public function rolesForUser(string $userId): array
    {
        if (!self::isValidName($userId)) {
            return [];
        }

        return $this->run(function () use ($userId): array {
            $rows = $this->executor->select(
                'SELECT ' . $this->column('role_name')
                . ' FROM ' . $this->table(RbacSchema::USER_ROLES)
                . ' WHERE ' . $this->column('user_id') . ' = ?'
                . ' ORDER BY ' . $this->column('role_name') . ' ASC',
                [$userId],
            );
            $roles = [];

            foreach ($rows as $row) {
                $roles[] = self::decodeString($row['role_name'] ?? null, 'role_name');
            }

            return $roles;
        });
    }

    /**
     * @return list<string>
     */
    public function usersForRole(string $role): array
    {
        if (!self::isValidName($role)) {
            return [];
        }

        return $this->run(function () use ($role): array {
            $rows = $this->executor->select(
                'SELECT ' . $this->column('user_id')
                . ' FROM ' . $this->table(RbacSchema::USER_ROLES)
                . ' WHERE ' . $this->column('role_name') . ' = ?'
                . ' ORDER BY ' . $this->column('user_id') . ' ASC',
                [$role],
            );
            $users = [];

            foreach ($rows as $row) {
                $users[] = self::decodeString($row['user_id'] ?? null, 'user_id');
            }

            return $users;
        });
    }

    public function userHasRole(string $userId, string $role): bool
    {
        if (!self::isValidName($userId) || !self::isValidName($role)) {
            return false;
        }

        return $this->run(function () use ($userId, $role): bool {
            $rows = $this->executor->select(
                'SELECT 1 AS present FROM ' . $this->table(RbacSchema::USER_ROLES)
                . ' WHERE ' . $this->column('user_id') . ' = ?'
                . ' AND ' . $this->column('role_name') . ' = ?',
                [$userId, $role],
            );

            return $rows !== [];
        });
    }

    public function invalidateCache(): void
    {
        $this->run(function (): void {
            $this->executor->transaction(function (): void {
                $this->incrementRevision();
            });
        });
    }

    /**
     * @return list<string>
     */
    private function fetchRoleParents(string $role): array
    {
        $rows = $this->executor->select(
            'SELECT ' . $this->column('parent_role_name')
            . ' FROM ' . $this->table(RbacSchema::ROLE_PARENTS)
            . ' WHERE ' . $this->column('role_name') . ' = ?'
            . ' ORDER BY ' . $this->column('parent_role_name') . ' ASC',
            [$role],
        );
        $parents = [];

        foreach ($rows as $row) {
            $parents[] = self::decodeString($row['parent_role_name'] ?? null, 'parent_role_name');
        }

        return $parents;
    }

    /**
     * @return list<string>
     */
    private function fetchRolePermissions(string $role): array
    {
        $rows = $this->executor->select(
            'SELECT ' . $this->column('permission_name')
            . ' FROM ' . $this->table(RbacSchema::ROLE_PERMISSIONS)
            . ' WHERE ' . $this->column('role_name') . ' = ?'
            . ' ORDER BY ' . $this->column('permission_name') . ' ASC',
            [$role],
        );
        $permissions = [];

        foreach ($rows as $row) {
            $permissions[] = self::decodeString($row['permission_name'] ?? null, 'permission_name');
        }

        return $permissions;
    }

    /**
     * @return list<string>
     */
    private function fetchPermissionImplications(string $permission): array
    {
        $rows = $this->executor->select(
            'SELECT ' . $this->column('implies_permission_name')
            . ' FROM ' . $this->table(RbacSchema::PERMISSION_IMPLICATIONS)
            . ' WHERE ' . $this->column('permission_name') . ' = ?'
            . ' ORDER BY ' . $this->column('implies_permission_name') . ' ASC',
            [$permission],
        );
        $implies = [];

        foreach ($rows as $row) {
            $implies[] = self::decodeString($row['implies_permission_name'] ?? null, 'implies_permission_name');
        }

        return $implies;
    }

    private function roleExists(string $role): bool
    {
        $rows = $this->executor->select(
            'SELECT 1 AS present FROM ' . $this->table(RbacSchema::ROLES)
            . ' WHERE ' . $this->column('name') . ' = ?',
            [$role],
        );

        return $rows !== [];
    }

    private function permissionExists(string $permission): bool
    {
        $rows = $this->executor->select(
            'SELECT 1 AS present FROM ' . $this->table(RbacSchema::PERMISSIONS)
            . ' WHERE ' . $this->column('name') . ' = ?',
            [$permission],
        );

        return $rows !== [];
    }

    private function assertRoleExists(string $role): void
    {
        if (!$this->roleExists($role)) {
            throw new InvalidArgumentException(sprintf('Unknown role "%s".', $role));
        }
    }

    private function assertPermissionExists(string $permission): void
    {
        if (!$this->permissionExists($permission)) {
            throw new InvalidArgumentException(sprintf('Unknown permission "%s".', $permission));
        }
    }

    /**
     * @param list<string> $parents
     */
    private function assertParentsValid(string $role, array $parents): void
    {
        foreach ($parents as $parent) {
            if ($parent === $role) {
                throw new InvalidArgumentException(sprintf('Role "%s" cannot inherit itself.', $role));
            }

            if (!$this->roleExists($parent)) {
                throw new InvalidArgumentException(sprintf(
                    'Unknown parent role "%s" for role "%s".',
                    $parent,
                    $role,
                ));
            }
        }
    }

    /**
     * @param list<string> $parents
     */
    private function replaceRoleParents(string $role, array $parents): void
    {
        $this->executor->execute(
            'DELETE FROM ' . $this->table(RbacSchema::ROLE_PARENTS)
            . ' WHERE ' . $this->column('role_name') . ' = ?',
            [$role],
        );

        foreach ($parents as $parent) {
            $this->executor->execute(
                'INSERT INTO ' . $this->table(RbacSchema::ROLE_PARENTS)
                . ' (' . $this->column('role_name') . ', ' . $this->column('parent_role_name') . ')'
                . ' VALUES (?, ?)',
                [$role, $parent],
            );
        }
    }

    /**
     * @param list<string> $permissions
     */
    private function replaceRolePermissions(string $role, array $permissions): void
    {
        $this->executor->execute(
            'DELETE FROM ' . $this->table(RbacSchema::ROLE_PERMISSIONS)
            . ' WHERE ' . $this->column('role_name') . ' = ?',
            [$role],
        );

        $now = $this->now();

        foreach ($permissions as $permission) {
            $this->ensurePermissionRow($permission, $now);
            $this->executor->execute(
                'INSERT INTO ' . $this->table(RbacSchema::ROLE_PERMISSIONS)
                . ' (' . $this->column('role_name') . ', ' . $this->column('permission_name') . ')'
                . ' VALUES (?, ?)',
                [$role, $permission],
            );
        }
    }

    private function ensurePermissionRow(string $permission, ?int $now = null): void
    {
        $timestamp = $now ?? $this->now();
        $name = $this->column('name');
        $createdAt = $this->column('created_at');
        $updatedAt = $this->column('updated_at');
        $sql = 'INSERT INTO ' . $this->table(RbacSchema::PERMISSIONS)
            . ' (' . $name . ', ' . $createdAt . ', ' . $updatedAt . ') VALUES (?, ?, ?)';

        if ($this->driver === 'mysql') {
            $sql = 'INSERT IGNORE INTO ' . $this->table(RbacSchema::PERMISSIONS)
                . ' (' . $name . ', ' . $createdAt . ', ' . $updatedAt . ') VALUES (?, ?, ?)';
        } else {
            $sql .= ' ON CONFLICT (' . $name . ') DO NOTHING';
        }

        $this->executor->execute($sql, [$permission, $timestamp, $timestamp]);
    }

    private function touchRole(string $role): void
    {
        $this->executor->execute(
            'UPDATE ' . $this->table(RbacSchema::ROLES)
            . ' SET ' . $this->column('updated_at') . ' = ?'
            . ' WHERE ' . $this->column('name') . ' = ?',
            [$this->now(), $role],
        );
    }

    private function touchPermission(string $permission): void
    {
        $this->executor->execute(
            'UPDATE ' . $this->table(RbacSchema::PERMISSIONS)
            . ' SET ' . $this->column('updated_at') . ' = ?'
            . ' WHERE ' . $this->column('name') . ' = ?',
            [$this->now(), $permission],
        );
    }

    private function ensureRevisionRow(): void
    {
        $table = $this->table(RbacSchema::META);
        $key = $this->column('meta_key');
        $value = $this->column('meta_value');

        if ($this->driver === 'mysql') {
            $sql = 'INSERT IGNORE INTO ' . $table . ' (' . $key . ', ' . $value . ') VALUES (?, ?)';
        } else {
            $sql = 'INSERT INTO ' . $table . ' (' . $key . ', ' . $value . ') VALUES (?, ?)'
                . ' ON CONFLICT (' . $key . ') DO NOTHING';
        }

        $this->executor->execute($sql, [self::REVISION_KEY, 0]);
    }

    private function incrementRevision(): void
    {
        $this->ensureRevisionRow();
        $value = $this->column('meta_value');

        $this->executor->execute(
            'UPDATE ' . $this->table(RbacSchema::META)
            . ' SET ' . $value . ' = ' . $value . ' + 1'
            . ' WHERE ' . $this->column('meta_key') . ' = ?',
            [self::REVISION_KEY],
        );
    }

    /**
     * @return array<string, list<string>>
     */
    private function loadRoleParentGraph(): array
    {
        $rows = $this->executor->select(
            'SELECT ' . $this->column('role_name') . ', ' . $this->column('parent_role_name')
            . ' FROM ' . $this->table(RbacSchema::ROLE_PARENTS),
        );
        $graph = [];

        foreach ($rows as $row) {
            $role = self::decodeString($row['role_name'] ?? null, 'role_name');
            $parent = self::decodeString($row['parent_role_name'] ?? null, 'parent_role_name');
            $graph[$role] ??= [];
            $graph[$role][] = $parent;
        }

        return $graph;
    }

    /**
     * @return array<string, list<string>>
     */
    private function loadPermissionGraph(): array
    {
        $rows = $this->executor->select(
            'SELECT ' . $this->column('permission_name') . ', ' . $this->column('implies_permission_name')
            . ' FROM ' . $this->table(RbacSchema::PERMISSION_IMPLICATIONS),
        );
        $graph = [];

        foreach ($rows as $row) {
            $permission = self::decodeString($row['permission_name'] ?? null, 'permission_name');
            $implied = self::decodeString($row['implies_permission_name'] ?? null, 'implies_permission_name');
            $graph[$permission] ??= [];
            $graph[$permission][] = $implied;
        }

        return $graph;
    }

    /**
     * @param list<string> $candidateParents
     */
    private function wouldCreateRoleCycle(string $role, array $candidateParents): bool
    {
        $graph = $this->loadRoleParentGraph();
        $graph[$role] = $candidateParents;
        $stack = $candidateParents;
        $visited = [];

        while ($stack !== []) {
            $current = array_pop($stack);

            if ($current === $role) {
                return true;
            }

            if (isset($visited[$current])) {
                continue;
            }

            $visited[$current] = true;

            foreach ($graph[$current] ?? [] as $parent) {
                $stack[] = $parent;
            }
        }

        return false;
    }

    /**
     * @param list<string> $candidateImplies
     */
    private function wouldCreatePermissionCycle(string $permission, array $candidateImplies): bool
    {
        $graph = $this->loadPermissionGraph();
        $graph[$permission] = $candidateImplies;

        foreach ($candidateImplies as $implied) {
            if ($implied === $permission) {
                return true;
            }

            $stack = [$implied];
            $visited = [];

            while ($stack !== []) {
                $current = array_pop($stack);

                if ($current === $permission) {
                    return true;
                }

                if (isset($visited[$current])) {
                    continue;
                }

                $visited[$current] = true;

                foreach ($graph[$current] ?? [] as $next) {
                    $stack[] = $next;
                }
            }
        }

        return false;
    }

    private function now(): int
    {
        return ($this->clock)();
    }

    private function table(string $logicalName): string
    {
        return self::quoteIdentifier($this->schema->table($logicalName), $this->driver);
    }

    private function column(string $name): string
    {
        return self::quoteIdentifier($name, $this->driver);
    }

    /**
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    private function run(callable $operation): mixed
    {
        try {
            return $operation();
        } catch (InvalidArgumentException|AuthException $error) {
            throw $error;
        } catch (\Throwable $error) {
            throw new AuthException('RBAC database operation failed: ' . $error->getMessage(), 0, $error);
        }
    }

    private static function assertName(string $value, string $label): string
    {
        if (trim($value) === '' || str_contains($value, "\0")) {
            throw new InvalidArgumentException(sprintf('%s must be a non-empty string without null bytes.', $label));
        }

        if (strlen($value) > self::MAX_NAME_LENGTH) {
            throw new InvalidArgumentException(sprintf('%s must not exceed %d bytes.', $label, self::MAX_NAME_LENGTH));
        }

        return $value;
    }

    private static function assertDescription(?string $description): ?string
    {
        if ($description !== null && str_contains($description, "\0")) {
            throw new InvalidArgumentException('Description must not contain null bytes.');
        }

        return $description;
    }

    private static function isValidName(string $value): bool
    {
        return trim($value) !== '' && !str_contains($value, "\0") && strlen($value) <= self::MAX_NAME_LENGTH;
    }

    /**
     * @param array<array-key, mixed> $values
     * @return list<string>
     */
    private static function normalizeList(array $values, string $label): array
    {
        if (!array_is_list($values)) {
            throw new InvalidArgumentException(sprintf('%s must be a list of strings.', $label));
        }

        $normalized = [];

        foreach ($values as $value) {
            if (!is_string($value)) {
                throw new InvalidArgumentException(sprintf('%s must contain only strings.', $label));
            }

            $value = self::assertName($value, $label);

            if (!in_array($value, $normalized, true)) {
                $normalized[] = $value;
            }
        }

        return $normalized;
    }

    private static function decodeString(mixed $value, string $field): string
    {
        if (!is_string($value)) {
            throw new InvalidArgumentException(sprintf('Stored RBAC field "%s" must be a string.', $field));
        }

        return $value;
    }

    private static function decodeNullableString(mixed $value, string $field): ?string
    {
        if ($value === null) {
            return null;
        }

        if (!is_string($value)) {
            throw new InvalidArgumentException(sprintf('Stored RBAC field "%s" must be a string or null.', $field));
        }

        return $value;
    }

    private static function decodeInt(mixed $value, string $field): int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match('/^-?\d+$/D', $value) === 1) {
            return (int) $value;
        }

        throw new InvalidArgumentException(sprintf('Stored RBAC field "%s" must be an integer.', $field));
    }

    private static function quoteIdentifier(string $identifier, string $driver): string
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $identifier) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid SQL identifier "%s".', $identifier));
        }

        if ($driver === 'mysql') {
            return '`' . $identifier . '`';
        }

        return '"' . $identifier . '"';
    }
}
