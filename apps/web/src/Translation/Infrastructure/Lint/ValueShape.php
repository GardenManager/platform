<?php

declare(strict_types=1);

namespace GardenManager\Web\Translation\Infrastructure\Lint;

/**
 * What a template knows of a value it builds: a string, a list or hash of values, or anything else, which includes a
 * translatable object and every value the template gets from outside.
 */
final readonly class ValueShape
{
    /**
     * @param array<array-key, self>|null $elements
     */
    private function __construct(
        public bool $string,
        private ?array $elements,
    ) {}

    public static function string(): self
    {
        return new self(true, null);
    }

    public static function other(): self
    {
        return new self(false, null);
    }

    /**
     * @param array<array-key, self> $elements
     */
    public static function collection(array $elements): self
    {
        return new self(false, $elements);
    }

    /**
     * A string if one of $shapes is, a collection of the elements of the collections among them, or anything else.
     *
     * @param list<self> $shapes
     */
    public static function union(array $shapes): self
    {
        $elements = null;
        foreach ($shapes as $shape) {
            if ($shape->string) {
                return self::string();
            }
            foreach ($shape->elements ?? [] as $key => $element) {
                $elements[$key] = isset($elements[$key]) ? self::union([$elements[$key], $element]) : $element;
            }
            if (null !== $shape->elements) {
                $elements ??= [];
            }
        }

        return null === $elements ? self::other() : self::collection($elements);
    }

    /**
     * The element of a collection at $key, or any of its elements when the key is not known.
     */
    public function element(int|string|null $key): self
    {
        if (null === $this->elements) {
            return self::other();
        }
        if (null !== $key && isset($this->elements[$key])) {
            return $this->elements[$key];
        }

        return self::union(array_values($this->elements));
    }

    /**
     * Whether the keys of a collection are known, which a for loop then binds.
     */
    public function isCollection(): bool
    {
        return null !== $this->elements;
    }
}
