<?php

declare(strict_types=1);

namespace Renesans\WebDav;

final readonly class DavProperty
{
    public function __construct(
        public PropertyName $name,
        public string $xmlValue = '',
        public bool $trustedXml = false,
    ) {
    }

    public static function text(string $namespace, string $name, string $text): self
    {
        return new self(
            new PropertyName($namespace, $name),
            \htmlspecialchars($text, \ENT_XML1 | \ENT_QUOTES, 'UTF-8'),
            true,
        );
    }

    public function namespace(): string
    {
        return $this->name->namespace;
    }

    public function localName(): string
    {
        return $this->name->name;
    }
}
