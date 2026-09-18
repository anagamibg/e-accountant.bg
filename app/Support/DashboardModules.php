<?php

namespace App\Support;

/**
 * Every block the client overview can show, and what each one needs.
 *
 * The screen used to be a fixed list of cards in a fixed order. Making it
 * arrangeable means each block needs a name of its own, so that a saved
 * layout can refer to it and the server can work out which figures to
 * compute — a hidden block costs nothing.
 *
 * The keys are stored in the database and must not be renamed. A block that
 * is dropped from here disappears from saved layouts on the next read; a
 * block added here appears in everybody's layout, visible, beside the block
 * it follows in the default arrangement.
 */
final class DashboardModules
{
    /** How wide a block may be, as a share of the row. */
    public const WIDTHS = ['quarter', 'third', 'half', 'full'];

    /**
     * The layout everybody starts with: key => width, in order.
     *
     * @var array<string, string>
     */
    public const DEFAULTS = [
        'revenue' => 'quarter',
        'expenses' => 'quarter',
        'profit' => 'quarter',
        'payroll' => 'quarter',
        'cash' => 'quarter',
        'receivables' => 'quarter',
        'payables' => 'quarter',
        'vat' => 'quarter',
        'taxes' => 'quarter',
        'revenue_vs_expenses' => 'half',
        'expense_elements' => 'half',
        'revenue_elements' => 'half',
        'cumulative_profit' => 'half',
        'month_comparison' => 'full',
        'expense_structure' => 'third',
        'revenue_by_customer' => 'third',
        'top_suppliers' => 'third',
        'cash_flow' => 'half',
        'coverage' => 'half',
    ];

    /**
     * Which prop each block reads, so that nothing is computed for a block
     * that is switched off.
     *
     * @var array<string, array<int, string>>
     */
    private const SOURCES = [
        'summary' => [
            'revenue', 'expenses', 'profit', 'payroll',
            'cash', 'receivables', 'payables', 'vat', 'taxes',
        ],
        'monthly' => ['revenue_vs_expenses', 'cumulative_profit'],
        'monthComparison' => ['month_comparison'],
        'cashFlow' => ['cash_flow'],
        'expenseElements' => ['expense_elements'],
        'revenueElements' => ['revenue_elements'],
        'expenseBreakdown' => ['expense_structure'],
        'revenueByCustomer' => ['revenue_by_customer'],
        'topSuppliers' => ['top_suppliers'],
    ];

    /** @return array<int, string> */
    public static function keys(): array
    {
        return array_keys(self::DEFAULTS);
    }

    /** @return array<int, array{key: string, width: string, visible: bool}> */
    public static function defaults(): array
    {
        return array_map(
            static fn (string $key): array => [
                'key' => $key,
                'width' => self::DEFAULTS[$key],
                'visible' => true,
            ],
            self::keys(),
        );
    }

    /**
     * A stored layout, made safe to render.
     *
     * Unknown keys are dropped (a block removed from the code), duplicates
     * are ignored, widths are clamped, and any block the stored layout has
     * never seen is put in beside its neighbour so that a new one actually
     * shows up, and shows up where it belongs.
     *
     * @return array<int, array{key: string, width: string, visible: bool}>
     */
    public static function normalise(mixed $stored): array
    {
        if (! is_array($stored)) {
            return self::defaults();
        }

        $layout = [];
        $seen = [];

        foreach ($stored as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $key = is_string($entry['key'] ?? null) ? $entry['key'] : '';

            if (! isset(self::DEFAULTS[$key]) || isset($seen[$key])) {
                continue;
            }

            $width = is_string($entry['width'] ?? null) ? $entry['width'] : '';
            $seen[$key] = true;

            $layout[] = [
                'key' => $key,
                'width' => in_array($width, self::WIDTHS, true) ? $width : self::DEFAULTS[$key],
                'visible' => (bool) ($entry['visible'] ?? true),
            ];
        }

        foreach (self::keys() as $key) {
            if (! isset($seen[$key])) {
                $layout = self::insertNearItsNeighbour($layout, $key);
            }
        }

        return $layout;
    }

    /**
     * Puts a block the stored layout has never seen where it was meant to go:
     * after the block it follows in the default arrangement.
     *
     * A new block is added visible, so the arrangement changes either way.
     * Dropping it at the bottom of the page reads as an afterthought, and the
     * readers least likely to scroll down and find it are exactly the ones
     * who have arranged their overview and know what is on it.
     *
     * @param  array<int, array{key: string, width: string, visible: bool}>  $layout
     * @return array<int, array{key: string, width: string, visible: bool}>
     */
    private static function insertNearItsNeighbour(array $layout, string $key): array
    {
        $order = array_flip(self::keys());
        $after = null;
        $nearest = -1;

        foreach ($layout as $index => $entry) {
            $position = $order[$entry['key']] ?? -1;

            if ($position < $order[$key] && $position > $nearest) {
                $nearest = $position;
                $after = $index;
            }
        }

        // Nothing it belongs after is on the page: the end is the one place
        // that disturbs an arrangement least.
        array_splice($layout, $after === null ? count($layout) : $after + 1, 0, [[
            'key' => $key,
            'width' => self::DEFAULTS[$key],
            'visible' => true,
        ]]);

        return $layout;
    }

    /**
     * The props the visible blocks of a layout need.
     *
     * While somebody is arranging their overview every block is computed,
     * hidden ones included: a block dragged in from the library has to show
     * its real figures straight away, not after the next save.
     *
     * @param  array<int, array{key: string, width: string, visible: bool}>  $layout
     * @return array<int, string>
     */
    public static function sourcesFor(array $layout, bool $includeHidden = false): array
    {
        $visible = array_column(
            $includeHidden
                ? $layout
                : array_filter($layout, static fn (array $entry): bool => $entry['visible']),
            'key',
        );

        $sources = [];

        foreach (self::SOURCES as $source => $keys) {
            if (array_intersect($keys, $visible) !== []) {
                $sources[] = $source;
            }
        }

        return $sources;
    }
}
