<?php

namespace App\Support;

/**
 * Helpers for the Bulgarian national chart of accounts.
 *
 * Accounts are matched by code prefix: 703 belongs to group 70 (revenue),
 * 4531 belongs to 453 (VAT). Matching always uses the longest prefix given.
 */
final class AccountGroups
{
    /**
     * @return array<int, string>
     */
    public static function prefixes(string $group): array
    {
        /** @var array<int, string> $prefixes */
        $prefixes = config("accounting.groups.{$group}.prefixes", []);

        return $prefixes;
    }

    public static function naturalSide(string $group): string
    {
        return (string) config("accounting.groups.{$group}.natural_side", 'D');
    }

    /**
     * True when the account code falls under any of the given prefixes.
     *
     * @param  array<int, string>  $prefixes
     */
    public static function matches(string $code, array $prefixes): bool
    {
        $code = self::normalise($code);

        foreach ($prefixes as $prefix) {
            if (str_starts_with($code, self::normalise((string) $prefix))) {
                return true;
            }
        }

        return false;
    }

    /**
     * An account code reduced to the digits the national chart uses.
     *
     * Packages disagree about where a sub-account ends and an analytic level
     * begins: the same VAT account is printed 4531 by one and 453/1 by
     * another. Dropping the separator makes both the code the chart knows, so
     * a company's VAT position does not depend on its software.
     */
    public static function normalise(string $code): string
    {
        return str_replace(['/', '-', '.', ' '], '', trim($code));
    }

    /**
     * The synthetic account a code sits under — its economic element.
     *
     * The national chart states what an expense *is* in the third digit:
     * 601 materials, 602 external services, 603 depreciation, 604 wages. A
     * company's own sub-accounts hang off that, so 602/4 and 6024 are both
     * external services and belong on the same bar.
     */
    public static function element(string $code): string
    {
        return substr(self::normalise($code), 0, 3);
    }

    /** Short name of an element, for a chart label that has no room. */
    public static function elementName(string $code): string
    {
        $element = self::element($code);
        $short = config("accounting.elements.{$element}");

        if (is_string($short) && $short !== '') {
            return $short;
        }

        // An element the short list has never heard of is still named by the
        // chart; only a code nothing knows is shown as a bare code.
        return self::fallbackName($element) ?? $element;
    }

    public static function inGroup(string $code, string $group): bool
    {
        return self::matches($code, self::prefixes($group));
    }

    /**
     * SQL LIKE patterns for a group, ready for a whereIn-style OR chain.
     *
     * @return array<int, string>
     */
    public static function likePatterns(string $group): array
    {
        return array_map(
            static fn (string $prefix): string => $prefix.'%',
            self::prefixes($group),
        );
    }

    /** Name for an account code: company data first, national chart as fallback. */
    public static function fallbackName(string $code): ?string
    {
        /** @var array<string, string> $chart */
        $chart = config('chart_of_accounts_bg', []);

        // The chart is keyed by plain codes, so 453/1 is looked up as 4531.
        $code = self::normalise($code);

        if (isset($chart[$code])) {
            return $chart[$code];
        }

        // Walk up to the parent account: 4531 -> 453 -> 45 -> 4.
        for ($length = strlen($code) - 1; $length >= 2; $length--) {
            $parent = substr($code, 0, $length);

            if (isset($chart[$parent])) {
                return $chart[$parent];
            }
        }

        return null;
    }

    /** Label of an account class, e.g. 7 -> "Revenue accounts". */
    public static function classLabel(int $class): string
    {
        return (string) __('accounting.class.'.$class);
    }

    /**
     * Rounds a monetary amount and flattens floating point noise.
     *
     * Exports routinely contain values such as -2.8e-14 where the correct
     * figure is zero.
     */
    public static function money(float|int|string|null $value): float
    {
        $value = (float) ($value ?? 0);

        if (abs($value) < 0.005) {
            return 0.0;
        }

        return round($value, 2);
    }

    public static function quantity(float|int|string|null $value): float
    {
        $value = (float) ($value ?? 0);

        if (abs($value) < 0.0005) {
            return 0.0;
        }

        return round($value, 3);
    }
}
