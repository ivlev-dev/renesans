<?php

declare(strict_types=1);

namespace Renesans\Auth\Audit;

final class AuditAction
{
    public const string AUTH_LOGIN_SUCCESS = 'auth.login.success';
    public const string AUTH_LOGIN_FAILED = 'auth.login.failed';
    public const string AUTH_LOGOUT = 'auth.logout';
    public const string SESSION_INVALIDATED = 'session.invalidated';

    public const string PASSWORD_CHANGED = 'password.changed';
    public const string PASSWORD_RESET_REQUESTED = 'password.reset.requested';
    public const string PASSWORD_RESET_COMPLETED = 'password.reset.completed';
    public const string PASSWORD_RESET_FAILED = 'password.reset.failed';

    public const string EMAIL_VERIFICATION_REQUESTED = 'email_verification.requested';
    public const string EMAIL_VERIFICATION_COMPLETED = 'email_verification.completed';
    public const string EMAIL_VERIFICATION_FAILED = 'email_verification.failed';

    public const string API_TOKEN_ISSUED = 'api_token.issued';
    public const string API_TOKEN_REVOKED = 'api_token.revoked';
    public const string API_TOKEN_REVOKED_ALL = 'api_token.revoked_all';
    public const string API_TOKEN_ROTATED = 'api_token.rotated';

    public const string TWO_FACTOR_ENABLED = 'two_factor.enabled';
    public const string TWO_FACTOR_DISABLED = 'two_factor.disabled';
    public const string TWO_FACTOR_VERIFY_FAILED = 'two_factor.verify_failed';

    public const string WEBAUTHN_REGISTERED = 'webauthn.registered';
    public const string WEBAUTHN_REGISTRATION_FAILED = 'webauthn.registration_failed';
    public const string WEBAUTHN_AUTHENTICATED = 'webauthn.authenticated';
    public const string WEBAUTHN_AUTH_FAILED = 'webauthn.auth_failed';
    public const string WEBAUTHN_REMOVED = 'webauthn.removed';
    public const string WEBAUTHN_REMOVE_FAILED = 'webauthn.remove_failed';

    public const string RBAC_ROLE_ADDED = 'rbac.role.added';
    public const string RBAC_ROLE_REMOVED = 'rbac.role.removed';
    public const string RBAC_ROLE_PARENTS_UPDATED = 'rbac.role.parents_updated';
    public const string RBAC_ROLE_PERMISSIONS_UPDATED = 'rbac.role.permissions_updated';
    public const string RBAC_ROLE_PERMISSION_GRANTED = 'rbac.role.permission_granted';
    public const string RBAC_ROLE_PERMISSION_REVOKED = 'rbac.role.permission_revoked';
    public const string RBAC_PERMISSION_IMPLICATIONS_UPDATED = 'rbac.permission.implications_updated';
    public const string RBAC_PERMISSION_CREATED = 'rbac.permission.created';
    public const string RBAC_PERMISSION_DELETED = 'rbac.permission.deleted';
    public const string RBAC_USER_ROLE_ASSIGNED = 'rbac.user_role.assigned';
    public const string RBAC_USER_ROLE_REVOKED = 'rbac.user_role.revoked';

    public const string ACTOR_USER = 'user';
    public const string ACTOR_API_TOKEN = 'api_token';
    public const string ACTOR_SYSTEM = 'system';
    public const string ACTOR_ANONYMOUS = 'anonymous';

    private function __construct()
    {
    }
}
