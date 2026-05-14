<?php

namespace App\Support;

/**
 * One slice of a breakdown chart: a human label and the amount behind it.
 */
final readonly class LabelledAmount
{
    public function __construct(
        public string $label,
        public ?string $accountCode,
        public float $amount,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'label' => $this->label,
            'account_code' => $this->accountCode,
            'amount' => $this->amount,
        ];
    }
}
