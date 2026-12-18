<?php

declare(strict_types=1);

namespace Renesans\Migrations\Command;

use Renesans\Application\Application;
use Renesans\Migrations\Exception\MigrationException;

final class CommandUtils
{
    public static function normalizeName(string $name): string
    {
        $trimmed = trim($name);

        if ($trimmed === '') {
            throw new MigrationException('Migration name must not be empty');
        }

        if (preg_match('/^[A-Za-z][A-Za-z0-9_ -]*$/', $trimmed) !== 1) {
            throw new MigrationException(sprintf("Invalid migration name '%s'", $name));
        }

        $snake = (string) preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $trimmed);
        $snake = (string) preg_replace('/[\s-]+/', '_', $snake);
        $snake = strtolower($snake);
        $snake = trim((string) preg_replace('/_+/', '_', $snake), '_');

        if (preg_match('/^[a-z][a-z0-9_]*$/', $snake) !== 1) {
            throw new MigrationException(sprintf("Invalid migration name '%s'", $name));
        }

        return $snake;
    }

    public static function migrationDirectory(Application $app, ?string $override = null): string
    {
        if ($override !== null) {
            if (trim($override) === '') {
                throw new MigrationException('Migration path must not be empty');
            }

            $directory = $override;
        } else {
            $directory = null;
            $configured = $app->config('migrations.paths');

            if (is_string($configured) && trim($configured) !== '') {
                $directory = $configured;
            } elseif (is_array($configured)) {
                foreach ($configured as $path) {
                    if (is_string($path) && trim($path) !== '') {
                        $directory = $path;
                        break;
                    }
                }
            }

            $directory ??= $app->basePath('migrations');
        }

        if (!is_dir($directory) && !@mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new MigrationException(sprintf("Unable to create migration directory '%s'", $directory));
        }

        return $directory;
    }

    public static function writeMigration(string $directory, string $snakeName, string $content): string
    {
        $base = gmdate('YmdHis') . '_' . $snakeName;
        $suffix = 1;
        $path = rtrim($directory, '/\\') . '/' . $base . '.php';

        while (file_exists($path)) {
            $suffix++;
            $path = rtrim($directory, '/\\') . '/' . $base . '_' . $suffix . '.php';
        }

        if (@file_put_contents($path, $content) === false) {
            throw new MigrationException(sprintf("Unable to write migration file '%s'", $path));
        }

        return $path;
    }

    public static function humanize(string $snakeName): string
    {
        return ucfirst(str_replace('_', ' ', $snakeName));
    }

    public static function escapeSingleQuoted(string $value): string
    {
        return str_replace(['\\', "'"], ['\\\\', "\\'"], $value);
    }

    /**
     * @param list<string> $statements
     */
    public static function exportList(array $statements): string
    {
        if ($statements === []) {
            return '[]';
        }

        return var_export($statements, true);
    }

    public static function renderCreateMigration(string $snakeName): string
    {
        $description = self::escapeSingleQuoted(self::humanize($snakeName));

        return "<?php\n\n"
            . "declare(strict_types=1);\n\n"
            . "use Renesans\\Database\\ConnectionInterface;\n"
            . "use Renesans\\Migrations\\AbstractMigration;\n\n"
            . "return new class extends AbstractMigration {\n"
            . "    public function getDescription(): string\n"
            . "    {\n"
            . "        return '" . $description . "';\n"
            . "    }\n\n"
            . "    public function upSql(): array\n"
            . "    {\n"
            . "        return [];\n"
            . "    }\n\n"
            . "    public function downSql(): array\n"
            . "    {\n"
            . "        return [];\n"
            . "    }\n"
            . "};\n";
    }

    /**
     * @param list<string> $up
     * @param list<string> $down
     */
    public static function renderDiffMigration(string $snakeName, array $up, array $down): string
    {
        $description = self::escapeSingleQuoted('Schema diff: ' . self::humanize($snakeName));
        $upExport = self::exportList($up);
        $downExport = self::exportList($down);

        return "<?php\n\n"
            . "declare(strict_types=1);\n\n"
            . "use Renesans\\Database\\ConnectionInterface;\n"
            . "use Renesans\\Migrations\\AbstractMigration;\n\n"
            . "return new class extends AbstractMigration {\n"
            . "    public function getDescription(): string\n"
            . "    {\n"
            . "        return '" . $description . "';\n"
            . "    }\n\n"
            . "    public function upSql(): array\n"
            . "    {\n"
            . "        return " . $upExport . ";\n"
            . "    }\n\n"
            . "    public function downSql(): array\n"
            . "    {\n"
            . "        return " . $downExport . ";\n"
            . "    }\n"
            . "};\n";
    }
}
