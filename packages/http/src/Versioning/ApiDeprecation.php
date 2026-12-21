<?php

declare(strict_types=1);

namespace Renesans\Http\Versioning;

use DateTimeImmutable;
use DateTimeZone;
use Exception;
use InvalidArgumentException;

/**
 * Deprecation metadata (RFC 8594 / RFC 9745 style headers) for an API version
 * or an individual endpoint.
 */
final readonly class ApiDeprecation
{
    public const string HEADER_DEPRECATION = 'Deprecation';

    public const string HEADER_SUNSET = 'Sunset';

    public const string HEADER_LINK = 'Link';

    public const string HEADER_WARNING = 'Warning';

    public readonly ?string $sunset;

    public readonly ?string $link;

    public readonly ?string $warning;

    public readonly ?string $since;

    /**
     * @param string|null $sunset RFC 8594 Sunset date (HTTP-date or any date parseable by DateTimeImmutable)
     * @param string|null $link Link to the deprecation notice (sent as rel="deprecation")
     * @param string|null $warning Warning text (sent as RFC 7234 Warning 299)
     * @param string|null $since Version/date when the subject became deprecated
     */
    public function __construct(
        ?string $sunset = null,
        ?string $link = null,
        ?string $warning = null,
        ?string $since = null,
    ) {
        $this->sunset = $sunset !== null ? self::normalizeDate($sunset) : null;

        if ($link !== null) {
            $link = trim($link);

            if ($link === '' || preg_match('/[\x00-\x1F\x7F]/', $link) === 1) {
                throw new InvalidArgumentException('Invalid deprecation link');
            }
        }

        $this->link = $link;

        if ($warning !== null && preg_match('/[\x00-\x1F\x7F]/', $warning) === 1) {
            throw new InvalidArgumentException('Deprecation warning must not contain control characters');
        }

        $this->warning = $warning;

        if ($since !== null && preg_match('/[\x00-\x1F\x7F]/', $since) === 1) {
            throw new InvalidArgumentException('Deprecation "since" must not contain control characters');
        }

        $this->since = $since;
    }

    /**
     * @param array<array-key, mixed> $config
     */
    public static function fromArray(array $config): self
    {
        $allowed = ['sunset', 'link', 'warning', 'since'];

        foreach ($config as $key => $value) {
            if (!is_string($key) || !in_array($key, $allowed, true)) {
                throw new InvalidArgumentException('Unknown deprecation option: ' . (string) $key);
            }

            if ($value !== null && !is_string($value)) {
                throw new InvalidArgumentException('Deprecation option "' . $key . '" must be a string or null');
            }
        }

        return new self(
            sunset: isset($config['sunset']) ? (string) $config['sunset'] : null,
            link: isset($config['link']) ? (string) $config['link'] : null,
            warning: isset($config['warning']) ? (string) $config['warning'] : null,
            since: isset($config['since']) ? (string) $config['since'] : null,
        );
    }

    public static function until(
        ?string $sunset,
        ?string $link = null,
        ?string $warning = null,
    ): self {
        return new self($sunset, $link, $warning);
    }

    /**
     * @return array<string, string>
     */
    public function headers(string $subject = 'This API endpoint'): array
    {
        $headers = [self::HEADER_DEPRECATION => 'true'];

        if ($this->sunset !== null) {
            $headers[self::HEADER_SUNSET] = $this->sunset;
        }

        if ($this->link !== null) {
            $headers[self::HEADER_LINK] = '<' . $this->link . '>; rel="deprecation"';
        }

        $warning = $this->warning ?? ($subject . ' is deprecated');
        $safeWarning = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $warning) ?? $subject . ' is deprecated';
        $safeWarning = str_replace('"', '', $safeWarning);
        $safeWarning = preg_replace('/\s+/', ' ', $safeWarning) ?? $safeWarning;
        $headers[self::HEADER_WARNING] = '299 - "' . trim($safeWarning) . '"';

        return $headers;
    }

    private static function normalizeDate(string $value): string
    {
        $trimmed = trim($value);

        if ($trimmed === '') {
            throw new InvalidArgumentException('Sunset date must not be empty');
        }

        if (
            preg_match(
                '/^[A-Z][a-z]{2}, \d{2} [A-Z][a-z]{2} \d{4} \d{2}:\d{2}:\d{2} GMT$/D',
                $trimmed,
            ) === 1
        ) {
            return $trimmed;
        }

        try {
            $date = new DateTimeImmutable($trimmed, new DateTimeZone('UTC'));
        } catch (Exception $exception) {
            throw new InvalidArgumentException(
                'Invalid Sunset date: "' . $value . '"',
                0,
                $exception,
            );
        }

        return $date
            ->setTimezone(new DateTimeZone('UTC'))
            ->format('D, d M Y H:i:s \G\M\T');
    }
}
