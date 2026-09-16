<?php

namespace App\Enums;

/**
 * Accounting software an uploaded report was exported from.
 */
enum SourceSystem: string
{
    case PlusMinus = 'plusminus';
    case Microinvest = 'microinvest';

    /**
     * A report recognised by its layout rather than by its vendor.
     *
     * Printed reports carry no product name, only a report writer's imprint,
     * and several Bulgarian packages print the same trial balance through the
     * same writer. Claiming one of them on the evidence of a layout would put
     * a guess in front of the accountant, so the portal says what it knows.
     */
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            // Product names are not translated; "other" is a word, not a brand.
            self::PlusMinus => 'Плюс Минус',
            self::Microinvest => 'Микроинвест',
            self::Other => __('imports.source.other'),
        };
    }
}
