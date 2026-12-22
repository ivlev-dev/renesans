<?php

declare(strict_types=1);

namespace Renesans\Bindings\Console\Command;

use Renesans\Application\Application;
use Renesans\Console\AbstractCommand;
use Renesans\Console\Input;
use Renesans\Console\InputDefinition;
use Renesans\Console\Output;
use Renesans\Console\Table;
use Throwable;

final class AboutCommand extends AbstractCommand
{
    /**
     * Only explicitly listed, non-sensitive configuration keys are displayed.
     *
     * @var list<string>
     */
    private const SAFE_CONFIG_KEYS = [
        'app.name',
        'app.env',
        'app.debug',
        'app.url',
        'http.address',
        'database.default',
        'logging.channel',
        'logging.level',
        'mail.mailer',
        'session.driver',
        'session.secure',
    ];

    public function __construct(
        private readonly Application $app,
    ) {
    }

    public function name(): string
    {
        return 'about';
    }

    public function description(): string
    {
        return 'Display environment, runtime, packages and key configuration information';
    }

    public function configure(InputDefinition $definition): void
    {
    }

    public function execute(Input $input, Output $output): int
    {
        $output->writeln('<info>Renesans Framework</info>');

        $this->renderSection($output, 'PHP', [
            'Version' => PHP_VERSION,
            'SAPI' => PHP_SAPI,
            'Binary' => PHP_BINARY,
            'OS' => PHP_OS_FAMILY . ' (' . PHP_OS . ')',
            'Memory limit' => self::iniValue('memory_limit'),
        ]);

        $appConfig = $this->app->getConfig();
        $appName = $appConfig->get('app.name');
        $appUrl = $appConfig->get('app.url');
        $debug = $appConfig->get('app.debug');

        $this->renderSection($output, 'Application', [
            'Name' => is_scalar($appName) ? (string) $appName : 'unknown',
            'Environment' => $this->app->environment(),
            'Debug' => self::formatValue($debug ?? false),
            'URL' => is_scalar($appUrl) ? (string) $appUrl : 'unknown',
            'Base path' => $this->app->basePath(),
            'Environment file' => is_file($this->app->basePath('.env')) ? 'present' : 'absent',
            'Renesans version' => $this->frameworkVersion(),
        ]);

        $extensions = get_loaded_extensions();
        sort($extensions, SORT_STRING);
        $extensionCount = count($extensions);

        $packages = $this->installedPackages();
        $runtimeRows = [
            'Extensions' => $extensionCount . ': ' . implode(', ', $extensions),
            'Packages' => count($packages) . ' renesans package(s) installed',
            'OpCache' => extension_loaded('Zend OPcache') ? 'loaded' : 'not loaded',
        ];

        $cachePath = $this->configCachePath();

        if ($cachePath !== null) {
            $runtimeRows['Config cache'] = is_file($cachePath) ? 'cached (' . $cachePath . ')' : 'not cached';
        }

        $this->renderSection($output, 'Runtime', $runtimeRows);

        $providers = [];

        foreach ($this->app->providers() as $provider) {
            $providers[] = $provider::class;
        }

        $output->writeln('');
        $output->writeln('<info>Providers (' . count($providers) . ')</info>');

        if ($providers === []) {
            $output->writeln('  none');
        } else {
            foreach ($providers as $provider) {
                $output->writeln('  - ' . $provider);
            }
        }

        $output->writeln('');
        $output->writeln('<info>Packages</info>');

        if ($packages === []) {
            $output->writeln('  none');
        } else {
            $rows = [];

            foreach ($packages as $package => $version) {
                $rows[] = [$package, $version];
            }

            (new Table(['Package', 'Version'], $rows))->render($output);
        }

        $configRows = [];

        foreach (self::SAFE_CONFIG_KEYS as $key) {
            if (!$appConfig->has($key)) {
                continue;
            }

            $configRows[$key] = self::formatValue($appConfig->get($key));
        }

        if ($configRows !== []) {
            $this->renderSection($output, 'Key configuration', $configRows);
        }

        return 0;
    }

    /**
     * @param array<string, string> $rows
     */
    private function renderSection(Output $output, string $title, array $rows): void
    {
        $output->writeln('');
        $output->writeln('<info>' . $title . '</info>');

        $width = 0;

        foreach (array_keys($rows) as $key) {
            $width = max($width, strlen($key));
        }

        foreach ($rows as $key => $value) {
            $output->writeln('  ' . str_pad($key, $width) . '  ' . $value);
        }
    }

    private function frameworkVersion(): string
    {
        if (!class_exists(\Composer\InstalledVersions::class)) {
            return 'unknown';
        }

        try {
            $version = \Composer\InstalledVersions::getPrettyVersion('renesans/framework');

            if (is_string($version) && $version !== '') {
                return $version;
            }
        } catch (Throwable) {
            // Composer metadata may be unavailable; fall back to the next version source.
        }

        try {
            $root = \Composer\InstalledVersions::getRootPackage();

            if ($root['name'] === 'renesans/framework' && $root['pretty_version'] !== '') {
                return $root['pretty_version'];
            }
        } catch (Throwable) {
            // Composer metadata may be unavailable; fall back to the next version source.
        }

        try {
            $version = \Composer\InstalledVersions::getPrettyVersion('renesans/application');

            if (is_string($version) && $version !== '') {
                return $version;
            }
        } catch (Throwable) {
            // Composer metadata may be unavailable; fall back to the next version source.
        }

        return 'unknown';
    }

    /**
     * @return array<string, string>
     */
    private function installedPackages(): array
    {
        if (!class_exists(\Composer\InstalledVersions::class)) {
            return [];
        }

        try {
            $installed = \Composer\InstalledVersions::getInstalledPackages();
        } catch (Throwable) {
            return [];
        }

        sort($installed, SORT_STRING);
        $packages = [];

        foreach ($installed as $package) {
            if (!str_starts_with($package, 'renesans/')) {
                continue;
            }

            $version = 'unknown';

            try {
                $pretty = \Composer\InstalledVersions::getPrettyVersion($package);

                if (is_string($pretty) && $pretty !== '') {
                    $version = $pretty;
                }
            } catch (Throwable) {
                // Composer metadata may be unavailable; fall back to the next version source.
            }

            $packages[$package] = $version;
        }

        return $packages;
    }

    private function configCachePath(): ?string
    {
        $configured = $this->app->config('console.config_cache.path');

        if (!is_string($configured) || trim($configured) === '') {
            return null;
        }

        $path = trim($configured);

        return str_starts_with($path, '/') ? $path : $this->app->basePath($path);
    }

    private static function iniValue(string $name): string
    {
        $value = ini_get($name);

        return is_string($value) && $value !== '' ? $value : 'unknown';
    }

    private static function formatValue(mixed $value): string
    {
        if ($value === null) {
            return 'null';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_string($value)) {
            return $value === '' ? "''" : $value;
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        if (is_array($value)) {
            $encoded = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            return is_string($encoded) ? $encoded : 'array';
        }

        return get_debug_type($value);
    }
}
