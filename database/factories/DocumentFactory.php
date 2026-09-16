<?php

namespace Database\Factories;

use App\Enums\DocumentType;
use App\Models\Company;
use App\Models\Document;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Document>
 */
class DocumentFactory extends Factory
{
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'uploaded_by' => User::factory()->client(),
            'type' => DocumentType::Invoice,
            'period_year' => 2026,
            'period_month' => 6,
            'original_filename' => 'invoice.pdf',
            'file_path' => 'companies/1/documents/2026/06/invoice.pdf',
            'file_size' => 2048,
            'file_hash' => hash('sha256', (string) fake()->unique()->randomNumber()),
            'mime_type' => 'application/pdf',
            'note' => null,
        ];
    }

    public function forMonth(int $year, int $month): static
    {
        return $this->state(fn (): array => [
            'period_year' => $year,
            'period_month' => $month,
        ]);
    }

    public function ofType(DocumentType $type): static
    {
        return $this->state(fn (): array => ['type' => $type]);
    }
}
