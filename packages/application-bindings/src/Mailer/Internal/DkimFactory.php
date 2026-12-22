<?php

declare(strict_types=1);

namespace Renesans\Bindings\Mailer\Internal;

use Renesans\Application\Application;
use Renesans\Mailer\Dkim\DkimCanonicalization;
use Renesans\Mailer\Dkim\DkimOptions;
use Renesans\Mailer\Dkim\DkimSigner;
use Renesans\Mailer\Exception\MailerException;
use Throwable;

/**
 * @internal
 */
final class DkimFactory
{
    public static function buildSigner(Application $app): DkimSigner
    {
        $config = ConfigReader::config($app);
        $dkim = $config['dkim'] ?? null;

        if ($dkim instanceof DkimSigner) {
            return $dkim;
        }

        if (!is_array($dkim)) {
            throw new MailerException(
                "Configuration 'mailer.dkim' must be an array or DkimSigner instance",
            );
        }

        /** @var array<string, mixed> $dkim */
        return new DkimSigner(self::buildDkimOptions($dkim));
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function resolveSigner(
        Application $app,
        array $config,
        bool $preRegisteredSigner,
    ): ?DkimSigner {
        $dkim = $config['dkim'] ?? null;

        if ($dkim === false) {
            return null;
        }

        if ($dkim === null) {
            if (!$preRegisteredSigner) {
                return null;
            }

            return ContainerHelper::resolve($app, DkimSigner::class, DkimSigner::class);
        }

        if ($dkim instanceof DkimSigner) {
            return $dkim;
        }

        if (is_array($dkim) && array_key_exists('enabled', $dkim)) {
            $enabled = $dkim['enabled'];

            if (!is_bool($enabled)) {
                throw new MailerException("Configuration 'mailer.dkim.enabled' must be a boolean");
            }

            if (!$enabled) {
                return null;
            }
        }

        return ContainerHelper::resolve($app, DkimSigner::class, DkimSigner::class);
    }

    /**
     * @param array<string, mixed> $dkim
     */
    private static function buildDkimOptions(array $dkim): DkimOptions
    {
        $domain = ConfigReader::requiredString($dkim, 'domain', 'mailer.dkim.domain');
        $selector = ConfigReader::requiredString($dkim, 'selector', 'mailer.dkim.selector');
        $privateKey = $dkim['private_key'] ?? null;

        if (!is_string($privateKey) || trim($privateKey) === '') {
            if (!$privateKey instanceof \OpenSSLAsymmetricKey) {
                throw new MailerException(
                    "Configuration 'mailer.dkim.private_key' must be a non-empty PEM string, path or RSA key",
                );
            }
        }

        $headers = $dkim['headers'] ?? DkimOptions::DEFAULT_HEADERS;

        if (!is_array($headers)) {
            throw new MailerException("Configuration 'mailer.dkim.headers' must be an array of header names");
        }

        $normalizedHeaders = [];

        foreach ($headers as $header) {
            if (!is_string($header)) {
                throw new MailerException(
                    "Configuration 'mailer.dkim.headers' must contain only header name strings",
                );
            }

            $normalizedHeaders[] = $header;
        }

        if ($normalizedHeaders === []) {
            throw new MailerException("Configuration 'mailer.dkim.headers' must not be empty");
        }

        $headerCanonicalization = self::canonicalizationOption(
            $dkim,
            'header_canonicalization',
            DkimCanonicalization::Relaxed,
            'mailer.dkim.header_canonicalization',
        );
        $bodyCanonicalization = self::canonicalizationOption(
            $dkim,
            'body_canonicalization',
            DkimCanonicalization::Relaxed,
            'mailer.dkim.body_canonicalization',
        );
        $bodyLength = $dkim['body_length'] ?? false;

        if ($bodyLength !== false && !is_int($bodyLength)) {
            throw new MailerException("Configuration 'mailer.dkim.body_length' must be an integer or false");
        }

        $timestamp = ConfigReader::nullableIntOption($dkim, 'timestamp', 'mailer.dkim.timestamp');
        $expiration = ConfigReader::nullableIntOption($dkim, 'expiration', 'mailer.dkim.expiration');

        try {
            return new DkimOptions(
                domain: $domain,
                selector: $selector,
                privateKey: $privateKey,
                headers: $normalizedHeaders,
                headerCanonicalization: $headerCanonicalization,
                bodyCanonicalization: $bodyCanonicalization,
                bodyLength: $bodyLength,
                timestamp: $timestamp,
                expiration: $expiration,
            );
        } catch (Throwable $error) {
            if ($error instanceof MailerException) {
                throw $error;
            }

            throw new MailerException(
                'Invalid DKIM mailer configuration: ' . $error->getMessage(),
                0,
                $error,
            );
        }
    }

    /**
     * @param array<string, mixed> $dkim
     */
    private static function canonicalizationOption(
        array $dkim,
        string $key,
        DkimCanonicalization $default,
        string $path,
    ): DkimCanonicalization {
        if (!array_key_exists($key, $dkim) || $dkim[$key] === null) {
            return $default;
        }

        $value = $dkim[$key];

        if ($value instanceof DkimCanonicalization) {
            return $value;
        }

        if (!is_string($value)) {
            throw new MailerException(sprintf("Configuration '%s' must be 'simple', 'relaxed' or DkimCanonicalization", $path));
        }

        $resolved = DkimCanonicalization::tryFrom(strtolower(trim($value)));

        if ($resolved === null) {
            throw new MailerException(sprintf("Unsupported DKIM canonicalization '%s'", $value));
        }

        return $resolved;
    }
}
