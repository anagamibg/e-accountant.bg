<?php

namespace App\Enums;

/**
 * What a customer's own document is.
 *
 * These are primary documents — the paper the bookkeeping is made from —
 * not the reports the accounting package produces. The list is the one the
 * firm asked for, and "other" is deliberately last: a document nobody can
 * classify is still worth having in the folder.
 */
enum DocumentType: string
{
    case Invoice = 'invoice';
    case CashReport = 'cash_report';
    case Receipt = 'receipt';
    case Contract = 'contract';
    case EmploymentContract = 'employment_contract';
    case Other = 'other';

    public function label(): string
    {
        return __('documents.types.'.$this->value);
    }

    /**
     * The choices offered on the upload form, in the order they are shown.
     *
     * @return array<int, array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(
            static fn (self $type): array => ['value' => $type->value, 'label' => $type->label()],
            self::cases(),
        );
    }
}
