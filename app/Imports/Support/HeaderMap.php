<?php

namespace App\Imports\Support;

/**
 * Resolves logical column names to the column indexes of a specific file.
 *
 * Column order differs between report variants and software versions, so
 * parsers always look columns up by their header label. The resolved map is
 * stored on the import so a support question can be answered later.
 */
final class HeaderMap
{
    /**
     * @param  array<string, int>  $map
     */
    private function __construct(private readonly array $map) {}

    /**
     * Builds a map from one or more header rows.
     *
     * @param  array<int, int>  $headerRows  sheet rows carrying the labels
     * @param  array<string, array<int, string>>  $definitions  logical name => accepted labels
     */
    public static function resolve(Grid $grid, array $headerRows, array $definitions): self
    {
        $map = [];

        // Measured once: width() walks every row of the sheet, and in the
        // loop condition it was doing so on each of the fifty-thousand-odd
        // steps it takes to resolve one header.
        $width = $grid->width();

        foreach ($definitions as $name => $labels) {
            foreach ($headerRows as $row) {
                for ($column = 0; $column < $width; $column++) {
                    $cell = $grid->text($row, $column);

                    if ($cell === null) {
                        continue;
                    }

                    foreach ($labels as $label) {
                        if (self::labelMatches($cell, $label)) {
                            $map[$name] ??= $column;
                            break 3;
                        }
                    }
                }
            }
        }

        return new self($map);
    }

    /**
     * @param  array<string, int>  $map
     */
    public static function fromArray(array $map): self
    {
        return new self($map);
    }

    public function has(string $name): bool
    {
        return isset($this->map[$name]);
    }

    public function index(string $name, ?int $default = null): ?int
    {
        return $this->map[$name] ?? $default;
    }

    public function value(Grid $grid, int $row, string $name): mixed
    {
        $column = $this->index($name);

        return $column === null ? null : $grid->cell($row, $column);
    }

    /**
     * @param  array<int, string>  $names
     * @return array<int, string>
     */
    public function missing(array $names): array
    {
        return array_values(array_filter(
            $names,
            fn (string $name): bool => ! $this->has($name),
        ));
    }

    /**
     * @return array<string, int>
     */
    public function toArray(): array
    {
        return $this->map;
    }

    private static function labelMatches(string $cell, string $label): bool
    {
        $normalise = static fn (string $value): string => mb_strtolower(
            trim(preg_replace('/[\s\.\:]+/u', ' ', $value) ?? $value),
        );

        return $normalise($cell) === $normalise($label);
    }
}
