<?php

declare(strict_types=1);

namespace Renesans\Orm\Tests\Fixtures;

trait XmlTempFiles
{
    /** @var list<string> */
    private array $xmlTempFiles = [];

    /** @var list<string> */
    private array $xmlTempDirectories = [];

    protected function xmlFile(string $content, string $filename = 'mapping.xml'): string
    {
        $directory = sys_get_temp_dir() . '/renesans-orm-xml-' . bin2hex(random_bytes(8));
        mkdir($directory, 0777, true);
        $this->xmlTempDirectories[] = $directory;
        $path = $directory . '/' . $filename;
        file_put_contents($path, $content);
        $this->xmlTempFiles[] = $path;

        return $path;
    }

    protected function xmlDirectory(): string
    {
        $directory = sys_get_temp_dir() . '/renesans-orm-xml-' . bin2hex(random_bytes(8));
        mkdir($directory, 0777, true);
        $this->xmlTempDirectories[] = $directory;

        return $directory;
    }

    protected function cleanupXmlTempFiles(): void
    {
        foreach ($this->xmlTempFiles as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }

        foreach ($this->xmlTempDirectories as $directory) {
            $this->removeDirectory($directory);
        }

        $this->xmlTempFiles = [];
        $this->xmlTempDirectories = [];
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $items = glob($directory . '/*');

        if ($items !== false) {
            foreach ($items as $item) {
                if (is_file($item) || is_link($item)) {
                    @unlink($item);
                } elseif (is_dir($item)) {
                    $this->removeDirectory($item);
                }
            }
        }

        @rmdir($directory);
    }
}
