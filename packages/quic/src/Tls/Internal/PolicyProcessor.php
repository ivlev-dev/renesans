<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls\Internal;

use Renesans\Quic\QuicException;

final class PolicyProcessor
{
    public const string ANY_POLICY = '2.5.29.32.0';

    /**
     * @param list<CertificateData> $chain
     * @param list<string> $allowedPolicies
     */
    public static function assertAllowed(array $chain, array $allowedPolicies): void
    {
        $hasAllowedPolicies = $allowedPolicies !== [];
        $expected = self::initialExpectedPolicies($allowedPolicies);
        $inhibitAnyPolicy = null;
        $inhibitPolicyMapping = null;
        $explicitPolicy = null;
        $chainCount = \count($chain);

        for ($index = $chainCount - 1; $index >= 0; $index--) {
            $certificate = $chain[$index];
            $isTrustAnchor = $index === $chainCount - 1 && $chainCount > 1;
            $explicitRequired = $explicitPolicy !== null && $explicitPolicy === 0;

            if (!$isTrustAnchor) {
                $policiesDer = $certificate->extension(CertificateData::EXT_CERTIFICATE_POLICIES);

                if ($policiesDer === null) {
                    if ($certificate->extension(CertificateData::EXT_POLICY_MAPPINGS) === null
                        && ($hasAllowedPolicies || $explicitRequired)) {
                        throw new QuicException('Certificate has no certificatePolicies extension');
                    }
                } else {
                    $policies = self::parseCertificatePolicies($policiesDer);
                    $anyPolicyAllowed = \in_array(self::ANY_POLICY, $policies, true)
                        && !self::isConstraintActive($inhibitAnyPolicy)
                        && !$explicitRequired;

                    if ($anyPolicyAllowed) {
                        $result = $expected;

                        if ($result === [] && $hasAllowedPolicies) {
                            throw new QuicException('Certificate policy is not allowed');
                        }

                        if ($result !== null) {
                            $expected = $result;
                        }
                    } else {
                        $concretePolicies = \array_values(\array_filter(
                            $policies,
                            static fn (string $policy): bool => $policy !== self::ANY_POLICY,
                        ));

                        if ($expected === null) {
                            if ($concretePolicies === []) {
                                if ($explicitRequired) {
                                    throw new QuicException('Certificate policy is not allowed');
                                }
                            } else {
                                $expected = \array_fill_keys($concretePolicies, true);
                            }
                        } else {
                            $result = \array_intersect_key($expected, \array_fill_keys($concretePolicies, true));

                            if ($result === [] && ($hasAllowedPolicies || $explicitRequired)) {
                                throw new QuicException('Certificate policy is not allowed');
                            }

                            if ($result !== []) {
                                $expected = $result;
                            }
                        }
                    }
                }
            }

            $newRequireExplicit = null;
            $newInhibitMapping = null;
            $constraintsDer = $certificate->extension(CertificateData::EXT_POLICY_CONSTRAINTS);

            if ($constraintsDer !== null) {
                [$newRequireExplicit, $newInhibitMapping] = self::parsePolicyConstraints($constraintsDer);
            }

            $mappingsDer = $certificate->extension(CertificateData::EXT_POLICY_MAPPINGS);
            $mappingInhibited = self::isConstraintActive($inhibitPolicyMapping) || $newInhibitMapping === 0;

            if ($mappingsDer !== null && !$mappingInhibited) {
                $mappings = self::parsePolicyMappings($mappingsDer);

                if ($expected !== null) {
                    $mapped = [];

                    foreach (\array_keys($expected) as $policy) {
                        $policy = (string) $policy;

                        if (isset($mappings[$policy])) {
                            foreach ($mappings[$policy] as $subjectPolicy) {
                                $mapped[$subjectPolicy] = true;
                            }
                        } else {
                            $mapped[$policy] = true;
                        }
                    }

                    if ($mapped === []) {
                        throw new QuicException('Certificate policy mapping is not allowed');
                    }

                    $expected = $mapped;
                }
            }

            $inhibitAnyDer = $certificate->extension(CertificateData::EXT_INHIBIT_ANY_POLICY);

            if ($inhibitAnyDer !== null) {
                $inhibitAny = self::parseInhibitAnyPolicy($inhibitAnyDer);
            }

            if ($inhibitAnyPolicy !== null && $inhibitAnyPolicy > 0) {
                $inhibitAnyPolicy--;
            }

            if ($inhibitPolicyMapping !== null && $inhibitPolicyMapping > 0) {
                $inhibitPolicyMapping--;
            }

            if ($explicitPolicy !== null && $explicitPolicy > 0) {
                $explicitPolicy--;
            }

            if ($inhibitAnyDer !== null) {
                $inhibitAnyPolicy = self::tightenCounter($inhibitAnyPolicy, $inhibitAny);
            }

            if ($newInhibitMapping !== null) {
                $inhibitPolicyMapping = self::tightenCounter($inhibitPolicyMapping, $newInhibitMapping);
            }

            if ($newRequireExplicit !== null) {
                $explicitPolicy = self::tightenCounter($explicitPolicy, $newRequireExplicit);
            }
        }
    }

    /**
     * @param list<string> $allowedPolicies
     * @return array<string, true>|null
     */
    private static function initialExpectedPolicies(array $allowedPolicies): ?array
    {
        if ($allowedPolicies === []) {
            return null;
        }

        $expected = [];

        foreach ($allowedPolicies as $policy) {
            if ($policy === self::ANY_POLICY) {
                return null;
            }

            $expected[$policy] = true;
        }

        return $expected;
    }

    private static function isConstraintActive(?int $counter): bool
    {
        return $counter !== null && $counter === 0;
    }

    private static function tightenCounter(?int $current, int $newValue): int
    {
        if ($current === null) {
            return $newValue;
        }

        return \min($current, $newValue);
    }

    /**
     * @return list<string>
     */
    private static function parseCertificatePolicies(string $der): array
    {
        $offset = 0;
        $root = Der::read($der, $offset);

        if ($root['tag'] !== 0x30 || $offset !== \strlen($der)) {
            throw new QuicException('Invalid certificatePolicies extension');
        }

        $policies = [];

        foreach (Der::children($root['value']) as $policyInformation) {
            if ($policyInformation['tag'] !== 0x30) {
                throw new QuicException('Invalid certificate policy information');
            }

            $parts = Der::children($policyInformation['value']);

            if ($parts === [] || $parts[0]['tag'] !== 0x06) {
                throw new QuicException('Invalid certificate policy identifier');
            }

            $policies[] = Der::decodeOid($parts[0]['value']);
        }

        if ($policies === []) {
            throw new QuicException('Empty certificatePolicies extension');
        }

        return $policies;
    }

    /**
     * @return array<string, list<string>>
     */
    private static function parsePolicyMappings(string $der): array
    {
        $offset = 0;
        $root = Der::read($der, $offset);

        if ($root['tag'] !== 0x30 || $offset !== \strlen($der)) {
            throw new QuicException('Invalid policyMappings extension');
        }

        $mappings = [];

        foreach (Der::children($root['value']) as $mapping) {
            if ($mapping['tag'] !== 0x30) {
                throw new QuicException('Invalid policy mapping');
            }

            $parts = Der::children($mapping['value']);

            if (\count($parts) !== 2 || $parts[0]['tag'] !== 0x06 || $parts[1]['tag'] !== 0x06) {
                throw new QuicException('Invalid policy mapping');
            }

            $issuerPolicy = Der::decodeOid($parts[0]['value']);
            $subjectPolicy = Der::decodeOid($parts[1]['value']);
            $mappings[$issuerPolicy][] = $subjectPolicy;
        }

        return $mappings;
    }

    /**
     * @return array{0: ?int, 1: ?int}
     */
    private static function parsePolicyConstraints(string $der): array
    {
        $offset = 0;
        $root = Der::read($der, $offset);

        if ($root['tag'] !== 0x30 || $offset !== \strlen($der)) {
            throw new QuicException('Invalid policyConstraints extension');
        }

        $requireExplicit = null;
        $inhibitMapping = null;

        foreach (Der::children($root['value']) as $part) {
            if ($part['tag'] === 0x80) {
                $requireExplicit = Der::decodeUnsignedInt($part['value']);
            } elseif ($part['tag'] === 0x81) {
                $inhibitMapping = Der::decodeUnsignedInt($part['value']);
            }
        }

        return [$requireExplicit, $inhibitMapping];
    }

    private static function parseInhibitAnyPolicy(string $der): int
    {
        $offset = 0;
        $root = Der::read($der, $offset);

        if ($root['tag'] !== 0x02 || $offset !== \strlen($der)) {
            throw new QuicException('Invalid inhibitAnyPolicy extension');
        }

        return Der::decodeUnsignedInt($root['value']);
    }
}
