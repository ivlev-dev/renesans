<?php

declare(strict_types=1);

namespace Renesans\Serializer\Streaming\Internal;

use Renesans\Serializer\Exception\MalformedPayloadException;
use XMLParser;

final class XmlCaptureState
{
    /** @var list<array{attributes: array<string, string>, children: array<string, list<mixed>>, text: string, hasChildren: bool}> */
    private array $frames = [];

    /** @var list<mixed> */
    private array $completed = [];

    private int $captureBytes = 0;

    private bool $rootCaptured = false;

    public function __construct(
        private readonly ?string $target,
        private readonly int $maxElementBytes,
    ) {
    }

    /**
     * @param array<string, string> $attributes
     */
    public function startElement(XMLParser $parser, string $name, array $attributes): void
    {
        if ($this->frames === []) {
            if ($this->target !== null) {
                if ($name !== $this->target) {
                    return;
                }
            } else {
                if ($this->rootCaptured) {
                    return;
                }

                $this->rootCaptured = true;
            }
        }

        $prefixed = [];
        $bytes = strlen($name);

        foreach ($attributes as $key => $value) {
            $prefixed['@' . $key] = $value;
            $bytes += strlen($key) + strlen($value) + 1;
        }

        $this->addBytes($parser, $bytes);

        $this->frames[] = [
            'attributes' => $prefixed,
            'children' => [],
            'text' => '',
            'hasChildren' => false,
        ];
    }

    public function endElement(XMLParser $parser, string $name): void
    {
        if ($this->frames === []) {
            return;
        }

        /** @var array{attributes: array<string, string>, children: array<string, list<mixed>>, text: string, hasChildren: bool} $frame */
        $frame = array_pop($this->frames);
        $text = trim($frame['text']);

        if (!$frame['hasChildren']) {
            if ($frame['attributes'] !== []) {
                $value = $frame['attributes'];

                if ($text !== '') {
                    $value['#text'] = $text;
                }
            } else {
                $value = $text;
            }
        } else {
            $value = $frame['attributes'];

            foreach ($frame['children'] as $childName => $values) {
                $value[$childName] = count($values) === 1 ? $values[0] : $values;
            }

            if ($text !== '') {
                $value['#text'] = $text;
            }
        }

        if ($this->frames !== []) {
            $index = count($this->frames) - 1;
            $this->frames[$index]['hasChildren'] = true;
            $this->frames[$index]['children'][$name][] = $value;

            return;
        }

        $this->captureBytes = 0;
        $this->completed[] = $value;
    }

    public function characterData(XMLParser $parser, string $data): void
    {
        if ($this->frames === []) {
            return;
        }

        $this->addBytes($parser, strlen($data));
        $index = count($this->frames) - 1;
        $this->frames[$index]['text'] .= $data;
    }

    /**
     * @return list<mixed>
     */
    public function drain(): array
    {
        $completed = $this->completed;
        $this->completed = [];

        return $completed;
    }

    private function addBytes(XMLParser $parser, int $bytes): void
    {
        $this->captureBytes += $bytes;

        if ($this->captureBytes > $this->maxElementBytes) {
            throw new MalformedPayloadException(sprintf(
                'XML element exceeds maximum size of %d bytes at line %d, column %d',
                $this->maxElementBytes,
                xml_get_current_line_number($parser),
                xml_get_current_column_number($parser),
            ));
        }
    }
}
