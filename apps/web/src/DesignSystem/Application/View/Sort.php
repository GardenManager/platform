<?php

declare(strict_types=1);

namespace GardenManager\Web\DesignSystem\Application\View;

/**
 * The order of a list: a column, ascending or descending. In a URL and in the query of a list API it is the name of
 * the column, with a minus sign before it when descending: name, -name.
 */
final readonly class Sort
{
    /**
     * @param non-empty-string $column
     */
    public function __construct(
        public string $column,
        public bool $descending = false,
    ) {}

    /**
     * The order a URL or a query names, or null for an empty value.
     */
    public static function parse(?string $value): ?self
    {
        $value ??= '';
        $descending = str_starts_with($value, '-');
        $column = $descending ? substr($value, 1) : $value;

        return '' === $column ? null : new self($column, $descending);
    }

    public function value(): string
    {
        return ($this->descending ? '-' : '') . $this->column;
    }

    /**
     * The order after a click on the header of $column: the other direction of the same column, or another column
     * ascending.
     *
     * @param non-empty-string $column
     */
    public function by(string $column): self
    {
        return new self($column, $column === $this->column && !$this->descending);
    }
}
