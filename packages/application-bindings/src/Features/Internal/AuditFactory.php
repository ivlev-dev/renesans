<?php

declare(strict_types=1);

namespace Renesans\Bindings\Features\Internal;

use Renesans\Application\Application;
use Renesans\Features\Audit\CallableFeatureAuditLog;
use Renesans\Features\Audit\FeatureAuditLogInterface;
use Renesans\Features\FeatureException;

/**
 * @internal
 */
final class AuditFactory
{
    /**
     * @param array<string, mixed> $config
     */
    public static function resolveAudit(Application $app, array $config): ?FeatureAuditLogInterface
    {
        if (!array_key_exists('audit', $config) || $config['audit'] === null) {
            return null;
        }

        $audit = $config['audit'];

        if ($audit instanceof FeatureAuditLogInterface) {
            return $audit;
        }

        if (is_string($audit)) {
            if (trim($audit) === '') {
                throw new FeatureException(
                    "Configuration 'features.audit' must be a FeatureAuditLogInterface, callable or service id",
                );
            }

            return ContainerHelper::resolve($app, trim($audit), FeatureAuditLogInterface::class);
        }

        if (is_callable($audit)) {
            return new CallableFeatureAuditLog($audit);
        }

        throw new FeatureException(
            "Configuration 'features.audit' must be a FeatureAuditLogInterface, callable or service id",
        );
    }
}
