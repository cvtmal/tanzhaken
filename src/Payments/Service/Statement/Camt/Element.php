<?php

declare(strict_types=1);

namespace App\Payments\Service\Statement\Camt;

/**
 * One XML element with its children, by local name: the namespace prefix and version do not matter.
 */
final readonly class Element
{
    /**
     * @param list<self> $children
     */
    public function __construct(
        public string $name,
        public string $text,
        public ?string $currency,
        public array $children,
    ) {
    }

    /**
     * Reads the element the reader stands on and leaves the reader on its end tag.
     */
    public static function read(\XMLReader $reader): self
    {
        $name = $reader->localName;
        $currency = $reader->getAttribute('Ccy');
        $text = '';
        $children = [];
        if (!$reader->isEmptyElement) {
            $depth = $reader->depth;
            while ($reader->read() && $reader->depth > $depth) {
                if (\XMLReader::ELEMENT === $reader->nodeType) {
                    $children[] = self::read($reader);
                } elseif (\in_array($reader->nodeType, [\XMLReader::TEXT, \XMLReader::CDATA, \XMLReader::SIGNIFICANT_WHITESPACE], true)) {
                    $text .= $reader->value;
                }
            }
        }

        return new self($name, trim((string) preg_replace('/\s+/u', ' ', $text)), $currency, $children);
    }

    /**
     * Every element at a path such as "RmtInf/Ustrd", in document order.
     *
     * @return list<self>
     */
    public function all(string $path): array
    {
        $found = [$this];
        foreach (explode('/', $path) as $name) {
            $next = [];
            foreach ($found as $element) {
                foreach ($element->children as $child) {
                    if ($child->name === $name) {
                        $next[] = $child;
                    }
                }
            }
            $found = $next;
        }

        return $found;
    }

    public function first(string $path): ?self
    {
        return $this->all($path)[0] ?? null;
    }

    /**
     * The text of the first of these paths that has one.
     */
    public function text(string ...$paths): ?string
    {
        foreach ($paths as $path) {
            foreach ($this->all($path) as $element) {
                if ('' !== $element->text) {
                    return $element->text;
                }
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    public function texts(string $path): array
    {
        return array_values(array_filter(array_map(static fn (self $e): string => $e->text, $this->all($path)), static fn (string $t): bool => '' !== $t));
    }
}
