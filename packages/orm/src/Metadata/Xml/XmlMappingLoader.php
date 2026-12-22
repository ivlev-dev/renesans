<?php

declare(strict_types=1);

namespace Renesans\Orm\Metadata\Xml;

use Renesans\Orm\Exception\MappingException;

final class XmlMappingLoader
{
    private readonly XmlMappingParser $parser;

    /** @var array<string, array<string, mixed>>|null */
    private ?array $entities = null;

    /** @var array<string, string> */
    private array $entityIndex = [];

    /**
     * @param array<int, mixed> $paths
     */
    public function __construct(array $paths = [])
    {
        $normalized = [];

        foreach ($paths as $path) {
            if (!is_string($path) || trim($path) === '') {
                throw new MappingException('XML mapping path must be a non-empty string');
            }

            if (!file_exists($path)) {
                throw new MappingException("XML mapping path '{$path}' does not exist");
            }

            $normalized[] = $path;
        }

        $this->parser = new XmlMappingParser($normalized);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function load(): array
    {
        if ($this->entities !== null) {
            return $this->entities;
        }

        $entities = [];
        $index = [];

        foreach ($this->parser->resolveFiles() as $file) {
            foreach ($this->parser->parseFile($file) as $entity) {
                $name = $entity['name'];
                $key = strtolower($name);

                if (isset($index[$key])) {
                    throw new MappingException("Duplicate XML mapping for entity '{$name}'");
                }

                $index[$key] = $name;
                $entities[$name] = $entity;
            }
        }

        $this->entities = $entities;
        $this->entityIndex = $index;

        return $this->entities;
    }

    public function has(string $class): bool
    {
        $this->load();
        $normalized = ltrim($class, '\\');

        return isset($this->entityIndex[strtolower($normalized)]);
    }

    /**
     * @return list<string>
     */
    public function classes(): array
    {
        $this->load();

        return array_keys($this->entities);
    }

    /**
     * @return array<string, mixed>
     */
    public function getRaw(string $class): array
    {
        $this->load();
        $normalized = ltrim($class, '\\');
        $key = strtolower($normalized);

        if (!isset($this->entityIndex[$key])) {
            throw new MappingException("No XML mapping found for entity '{$normalized}'");
        }

        return $this->entities[$this->entityIndex[$key]];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getEntityMapping(string $class): ?array
    {
        if (!$this->has($class)) {
            return null;
        }

        return $this->getRaw($class);
    }

}
