<?php

namespace Database\Factories;

use App\Enums\ImportStatus;
use App\Enums\ReportType;
use App\Enums\SourceSystem;
use App\Models\Company;
use App\Models\Import;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Import>
 */
class ImportFactory extends Factory
{
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'uploaded_by' => User::factory()->accountant(),
            'source_system' => SourceSystem::PlusMinus,
            'report_type' => ReportType::TrialBalance,
            'status' => ImportStatus::Imported,
            'period_year' => 2026,
            'period_month' => 6,
            'period_from' => '2026-01-01',
            'period_to' => '2026-06-30',
            'currency' => 'EUR',
            'original_filename' => 'report.xls',
            'file_path' => 'companies/1/imports/report.xls',
            'file_size' => 1024,
            'file_hash' => hash('sha256', (string) fake()->unique()->randomNumber()),
            'row_count' => 0,
            'imported_at' => now(),
        ];
    }

    public function ofType(ReportType $type): static
    {
        return $this->state(fn (): array => ['report_type' => $type]);
    }

    public function status(ImportStatus $status): static
    {
        return $this->state(fn (): array => ['status' => $status]);
    }

    public function period(string $from, string $to): static
    {
        return $this->state(fn (): array => [
            'period_from' => $from,
            'period_to' => $to,
            'period_year' => (int) substr($to, 0, 4),
            'period_month' => (int) substr($to, 5, 2),
        ]);
    }
}
