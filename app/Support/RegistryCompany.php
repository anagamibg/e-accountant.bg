<?php

namespace App\Support;

/**
 * What the commercial register knows about a company, in the shape the
 * company form expects.
 *
 * Every field except the identifier is optional: the register records an
 * address for all traders but names a representative only for some legal
 * forms, and nothing at all is published about VAT registration.
 */
final readonly class RegistryCompany
{
    public function __construct(
        public string $eik,
        public string $name,
        public ?string $city = null,
        public ?string $address = null,
        public ?string $mol = null,
        public ?string $legalForm = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            eik: (string) ($data['eik'] ?? ''),
            name: (string) ($data['name'] ?? ''),
            city: isset($data['city']) ? (string) $data['city'] : null,
            address: isset($data['address']) ? (string) $data['address'] : null,
            mol: isset($data['mol']) ? (string) $data['mol'] : null,
            legalForm: isset($data['legal_form']) ? (string) $data['legal_form'] : null,
        );
    }

    /**
     * @return array<string, string|null>
     */
    public function toArray(): array
    {
        return [
            'eik' => $this->eik,
            'name' => $this->name,
            'city' => $this->city,
            'address' => $this->address,
            'mol' => $this->mol,
            'legal_form' => $this->legalForm,
        ];
    }
}
