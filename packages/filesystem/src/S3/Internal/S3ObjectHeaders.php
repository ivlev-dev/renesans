<?php

declare(strict_types=1);

namespace Renesans\Filesystem\S3\Internal;

use Renesans\Filesystem\Exception\InvalidConfigurationException;
use Renesans\Filesystem\S3\S3Options;
use Renesans\Filesystem\Visibility;

/**
 * Builds S3 object headers (content type, ACL, metadata) from put/copy options.
 *
 * @internal
 */
final class S3ObjectHeaders
{
    public function __construct(private readonly S3Options $options)
    {
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, string>
     */
    public function build(array $options): array
    {
        $headers = [];

        $contentType = null;
        if (isset($options['contentType']) && is_string($options['contentType'])) {
            $contentType = $options['contentType'];
        } elseif (isset($options['mimeType']) && is_string($options['mimeType'])) {
            $contentType = $options['mimeType'];
        }

        if ($contentType !== null && $contentType !== '') {
            $headers['content-type'] = $contentType;
        }

        $acl = $this->resolveAcl($options);
        if ($acl !== null) {
            $headers['x-amz-acl'] = $acl;
        }

        if (isset($options['metadata'])) {
            if (!is_array($options['metadata'])) {
                throw new InvalidConfigurationException('Metadata option must be an array');
            }

            foreach ($options['metadata'] as $name => $value) {
                if (!is_string($name) || preg_match('/^[A-Za-z0-9_.-]+$/', $name) !== 1) {
                    throw new InvalidConfigurationException('Invalid S3 metadata key');
                }
                if (!is_scalar($value)) {
                    throw new InvalidConfigurationException('S3 metadata values must be scalar');
                }
                $headers['x-amz-meta-' . strtolower($name)] = (string) $value;
            }
        }

        return $headers;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function resolveAcl(array $options): ?string
    {
        if (isset($options['acl'])) {
            if (!is_string($options['acl']) || $options['acl'] === '') {
                throw new InvalidConfigurationException('ACL option must be a non-empty string');
            }

            return $options['acl'];
        }

        if (isset($options['visibility'])) {
            $visibility = $options['visibility'];
            if ($visibility instanceof Visibility) {
                return $visibility === Visibility::Public ? 'public-read' : 'private';
            }
            if (is_string($visibility)) {
                if ($visibility === Visibility::Public->value) {
                    return 'public-read';
                }
                if ($visibility === Visibility::Private->value) {
                    return 'private';
                }
            }
            throw new InvalidConfigurationException('Invalid visibility option');
        }

        return $this->options->defaultAcl !== '' ? $this->options->defaultAcl : null;
    }
}
