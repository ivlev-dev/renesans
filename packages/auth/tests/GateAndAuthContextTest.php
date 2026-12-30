<?php

declare(strict_types=1);

namespace Renesans\Auth\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Auth\AuthContext;
use Renesans\Auth\AuthorizationException;
use Renesans\Auth\Gate;
use Renesans\Auth\GenericUser;
use Renesans\Auth\UserInterface;

interface AuthTestModelInterface
{
}

class AuthTestModel implements AuthTestModelInterface
{
    public function __construct(public readonly string $ownerId)
    {
    }
}

class AuthTestChildModel extends AuthTestModel
{
}

final class AuthTestModelPolicy
{
    public function update(UserInterface $user, AuthTestModel $model): bool
    {
        return $user->getAuthIdentifier() === $model->ownerId;
    }

    public function delete(UserInterface $user, AuthTestModel $model): bool
    {
        return $user->getRoles() !== [];
    }
}

final class GateAndAuthContextTest extends TestCase
{
    #[Test]
    public function guestIsDeniedEverything(): void
    {
        $gate = new Gate();

        self::assertFalse($gate->allows(null, 'posts.read'));
        self::assertTrue($gate->denies(null, 'posts.read'));

        try {
            $gate->authorize(null, 'posts.read');
            self::fail('Expected AuthorizationException');
        } catch (AuthorizationException $exception) {
            self::assertSame('posts.read', $exception->getAbility());
            self::assertNull($exception->getUser());
            self::assertSame(403, $exception->getCode());
        }
    }

    #[Test]
    public function permissionsAllowExactAndWildcard(): void
    {
        $gate = new Gate();
        $user = new GenericUser('u-1', null, ['editor'], ['posts.update']);

        self::assertTrue($gate->allows($user, 'posts.update'));
        self::assertFalse($gate->allows($user, 'posts.delete'));
        self::assertTrue($gate->allows(new GenericUser('u-2', null, [], ['*']), 'anything'));
        self::assertFalse($gate->allows($user, ''));
    }

    #[Test]
    public function abilityCallbackAndPolicyAreAuthoritativeOverPermissions(): void
    {
        $gate = new Gate();
        $called = false;
        $gate->define('posts.update', static function () use (&$called): bool {
            $called = true;

            return false;
        });
        $user = new GenericUser('u-1', null, [], ['posts.update']);

        self::assertFalse($gate->allows($user, 'posts.update'));
        self::assertTrue($called);
        self::assertTrue($gate->allows(new GenericUser('u-2', null, [], ['*']), 'posts.delete'));
        self::assertTrue((new AuthContext(new GenericUser('u-3', null, ['admin'], [], []), 'session', $gate))->hasRole('admin'));
        self::assertFalse((new AuthContext(new GenericUser('u-4', null, [], [], []), 'session', $gate))->hasRole('admin'));

        $policyGate = new Gate();
        $policyGate->policy(AuthTestModel::class, new AuthTestModelPolicy());
        $owner = new GenericUser('u-owner', null, ['editor'], ['update']);
        $other = new GenericUser('u-other', null, ['editor'], ['update']);
        $model = new AuthTestModel('u-owner');

        self::assertTrue($policyGate->allows($owner, 'update', $model));
        self::assertFalse($policyGate->allows($other, 'update', $model));
    }

    #[Test]
    public function defineRegistersAbilityCallback(): void
    {
        $gate = new Gate();
        $received = [];
        $gate->define('posts.update', static function (UserInterface $user, AuthTestModel $model, string $field = '') use (&$received): bool {
            $received = [$user->getAuthIdentifier(), $model->ownerId, $field];

            return $user->getAuthIdentifier() === $model->ownerId;
        });
        $user = new GenericUser('u-1');
        $model = new AuthTestModel('u-1');

        self::assertTrue($gate->allows($user, 'posts.update', $model, 'title'));
        self::assertSame(['u-1', 'u-1', 'title'], $received);
        self::assertFalse($gate->denies($user, 'posts.update', $model, 'title'));
        self::assertFalse($gate->allows(new GenericUser('u-2'), 'posts.update', $model));
        self::assertTrue($gate->denies(new GenericUser('u-2'), 'posts.update', $model));

        $gate->authorize($user, 'posts.update', $model);
        self::addToAssertionCount(1);
    }

    #[Test]
    public function policyObjectResolvesExactClassParentsAndInterfaces(): void
    {
        $gate = new Gate();
        $policy = new AuthTestModelPolicy();
        $gate->policy(AuthTestModel::class, $policy);
        $owner = new GenericUser('u-1', null, ['user']);
        $other = new GenericUser('u-2', null, ['user']);
        $model = new AuthTestModel('u-1');
        $child = new AuthTestChildModel('u-1');

        self::assertTrue($gate->allows($owner, 'update', $model));
        self::assertFalse($gate->allows($other, 'update', $model));
        self::assertTrue($gate->allows($owner, 'update', $child));
        self::assertTrue($gate->allows($owner, 'delete', $model));
        self::assertFalse($gate->allows($owner, 'unknown', $model));

        $interfaceGate = new Gate();
        $interfaceGate->policy(AuthTestModelInterface::class, $policy);
        self::assertTrue($interfaceGate->allows($owner, 'update', $child));
        self::assertFalse($interfaceGate->allows($other, 'update', $child));

        $parentGate = new Gate();
        $parentGate->policy(AuthTestModel::class, $policy);
        self::assertTrue($parentGate->allows($owner, 'update', $child));
    }

    #[Test]
    public function policyCallableReceivesUserAbilityAndArguments(): void
    {
        $gate = new Gate();
        $gate->policy(AuthTestModel::class, static function (UserInterface $user, string $ability, AuthTestModel $model, string $extra = ''): bool {
            return $ability === 'publish' && $user->getAuthIdentifier() === $model->ownerId && $extra === 'now';
        });
        $model = new AuthTestModel('u-1');

        self::assertTrue($gate->allows(new GenericUser('u-1'), 'publish', $model, 'now'));
        self::assertFalse($gate->allows(new GenericUser('u-1'), 'publish', $model, 'later'));
        self::assertFalse($gate->allows(new GenericUser('u-2'), 'publish', $model, 'now'));
        self::assertFalse($gate->allows(new GenericUser('u-1'), 'other', $model, 'now'));
    }

    #[Test]
    public function policyWithoutMatchingMethodOrArgumentFails(): void
    {
        $gate = new Gate();
        $gate->policy(AuthTestModel::class, new AuthTestModelPolicy());
        $user = new GenericUser('u-1');

        self::assertFalse($gate->allows($user, 'update', 'not-an-object'));
        self::assertFalse($gate->allows($user, 'update'));
        self::assertFalse($gate->allows($user, 'update', new \stdClass()));
    }

    #[Test]
    public function rejectsInvalidGateConfiguration(): void
    {
        $gate = new Gate();

        foreach ([
            static fn () => $gate->define('', static fn (): bool => true),
            static fn () => $gate->policy('', new AuthTestModelPolicy()),
        ] as $case) {
            try {
                $case();
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function contextExposesUserRolesPermissionsAndGate(): void
    {
        $gate = new Gate();
        $user = new GenericUser('u-1', null, ['admin'], ['posts.*', 'posts.read'], ['name' => 'Alice']);
        $context = new AuthContext($user, 'session', $gate, true);

        self::assertTrue($context->isAuthenticated());
        self::assertSame($user, $context->user());
        self::assertSame($user, $context->user);
        self::assertSame('u-1', $context->id());
        self::assertSame('session', $context->guard());
        self::assertSame('session', $context->guard);
        self::assertTrue($context->viaRemember());
        self::assertTrue($context->viaRemember);
        self::assertTrue($context->hasRole('admin'));
        self::assertFalse($context->hasRole('editor'));
        self::assertTrue($context->hasPermission('posts.read'));
        self::assertFalse($context->hasPermission('posts.delete'));
        self::assertFalse($context->hasPermission(''));
        self::assertTrue($context->hasPermission('posts.*'));
    }

    #[Test]
    public function contextCanAndAuthorizeUseGate(): void
    {
        $gate = new Gate();
        $gate->define('posts.delete', static fn (UserInterface $user, string $id = ''): bool => $id === '1' && $user->getRoles() === ['admin']);
        $user = new GenericUser('u-1', null, ['admin']);
        $context = new AuthContext($user, 'session', $gate);

        self::assertTrue($context->can('posts.delete', '1'));
        self::assertFalse($context->can('posts.delete', '2'));
        self::assertTrue($context->cannot('posts.delete', '2'));
        $context->authorize('posts.delete', '1');

        try {
            $context->authorize('posts.delete', '2');
            self::fail('Expected AuthorizationException');
        } catch (AuthorizationException $exception) {
            self::assertSame('posts.delete', $exception->getAbility());
            self::assertSame($user, $exception->getUser());
        }

        $wildcard = new AuthContext(new GenericUser('u-2', null, [], ['*']), 'jwt', $gate);
        self::assertTrue($wildcard->can('anything'));
        self::assertTrue($wildcard->hasPermission('anything'));
    }

    #[Test]
    public function guestContextIsNotAuthenticated(): void
    {
        $context = new AuthContext(null, 'session', new Gate());

        self::assertFalse($context->isAuthenticated());
        self::assertNull($context->user());
        self::assertNull($context->id());
        self::assertFalse($context->viaRemember());
        self::assertFalse($context->hasRole('admin'));
        self::assertFalse($context->hasPermission('posts.read'));
        self::assertFalse($context->can('posts.read'));
        self::assertTrue($context->cannot('posts.read'));

        $this->expectException(AuthorizationException::class);
        $context->authorize('posts.read');
    }

    #[Test]
    public function apiTokenEmptyPermissionsDenyEverythingWhileNullRemainsUnrestricted(): void
    {
        $gate = new Gate();
        $gate->define('posts.publish', static fn (): bool => true);
        $user = new GenericUser('u-1', null, ['user'], ['*']);

        self::assertTrue($gate->allowsWithPermissions($user, null, 'posts.delete'));
        self::assertTrue($gate->allowsWithPermissions($user, ['*'], 'posts.delete'));
        self::assertTrue($gate->allowsWithPermissions($user, ['posts.update'], 'posts.update'));
        self::assertFalse($gate->allowsWithPermissions($user, ['posts.update'], 'posts.delete'));
        self::assertFalse($gate->allowsWithPermissions($user, [], 'posts.delete'));
        self::assertFalse($gate->allowsWithPermissions($user, [], 'posts.publish'));

        $limited = new GenericUser('u-2', null, ['user'], ['posts.update']);
        self::assertTrue($gate->allowsWithPermissions($limited, ['posts.update'], 'posts.update'));
        self::assertFalse($gate->allowsWithPermissions($limited, [], 'posts.update'));
        self::assertFalse($gate->allowsWithPermissions($limited, null, 'posts.delete'));

        try {
            $gate->authorizeWithPermissions($user, [], 'posts.delete');
            self::fail('Expected AuthorizationException');
        } catch (AuthorizationException) {
            self::addToAssertionCount(1);
        }
    }

    #[Test]
    public function apiTokenRolesAreScopedAndCustomGuardIsRecognized(): void
    {
        $gate = new Gate();
        $user = new GenericUser('u-1', null, ['admin'], ['posts.read', '*', 'role:editor']);

        $empty = new AuthContext($user, 'api', $gate, false, []);
        self::assertTrue($empty->isApiToken());
        self::assertFalse($empty->hasRole('admin'));

        $scoped = new AuthContext($user, 'partner-api', $gate, false, ['posts.read']);
        self::assertTrue($scoped->isApiToken());
        self::assertFalse($scoped->hasRole('admin'));
        self::assertFalse($scoped->hasRole('editor'));

        $roleScoped = new AuthContext($user, 'partner-api', $gate, false, ['role:admin']);
        self::assertTrue($roleScoped->isApiToken());
        self::assertTrue($roleScoped->hasRole('admin'));
        self::assertFalse($roleScoped->hasRole('editor'));

        $wildcard = new AuthContext($user, 'partner-api', $gate, false, ['*']);
        self::assertTrue($wildcard->isApiToken());
        self::assertTrue($wildcard->hasRole('admin'));

        $session = new AuthContext($user, 'session', $gate);
        self::assertFalse($session->isApiToken());
        self::assertTrue($session->hasRole('admin'));
        self::assertFalse($session->hasRole(''));
    }

    #[Test]
    public function apiTokenContextTreatsEmptyPermissionsAsDenyAll(): void
    {
        $gate = new Gate();
        $gate->define('posts.publish', static fn (): bool => true);
        $user = new GenericUser('u-1', null, ['user'], ['posts.read', 'posts.update', '*']);

        $empty = new AuthContext($user, 'api', $gate, false, []);
        self::assertFalse($empty->hasPermission('posts.read'));
        self::assertFalse($empty->can('posts.read'));
        self::assertFalse($empty->can('posts.publish'));

        $scoped = new AuthContext($user, 'api', $gate, false, ['posts.read']);
        self::assertTrue($scoped->hasPermission('posts.read'));
        self::assertFalse($scoped->hasPermission('posts.update'));
        self::assertTrue($scoped->can('posts.read'));
        self::assertFalse($scoped->can('posts.update'));
        self::assertFalse($scoped->can('posts.publish'));

        $wildcard = new AuthContext($user, 'api', $gate, false, ['*']);
        self::assertTrue($wildcard->hasPermission('posts.update'));
        self::assertTrue($wildcard->can('posts.publish'));

        $unrestricted = new AuthContext($user, 'session', $gate);
        self::assertTrue($unrestricted->hasPermission('posts.update'));
        self::assertTrue($unrestricted->can('posts.publish'));
    }
}
