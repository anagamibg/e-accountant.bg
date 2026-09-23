<?php

namespace App\Console\Commands;

use App\Enums\CompanyRole;
use App\Enums\UserRole;
use App\Models\Company;
use App\Models\User;
use App\Services\ImportService;
use Illuminate\Console\Command;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

/**
 * Loads a directory of accounting exports into a company, for local
 * verification against real files.
 *
 * Development only: it is refused in production so it can never touch a live
 * database.
 */
class ImportDemoCommand extends Command
{
    protected $signature = 'demo:import
        {directory : Folder holding the .xls/.xlsx exports}
        {--company= : Company name, defaults to the name found in the files}
        {--eik= : Company identifier, defaults to the one found in the files}
        {--year= : Reporting year}
        {--month= : Reporting month}';

    protected $description = 'Import a folder of reports into a demo company (local only)';

    public function handle(ImportService $imports): int
    {
        if (app()->isProduction()) {
            $this->error('demo:import is disabled in production.');

            return self::FAILURE;
        }

        $directory = rtrim($this->argument('directory'), '/');

        if (! is_dir($directory)) {
            $this->error("Directory not found: {$directory}");

            return self::FAILURE;
        }

        $files = collect(scandir($directory) ?: [])
            ->filter(fn (string $file): bool => in_array(
                strtolower(pathinfo($file, PATHINFO_EXTENSION)),
                ['xls', 'xlsx', 'csv'],
                true,
            ))
            ->values();

        if ($files->isEmpty()) {
            $this->error('No spreadsheets found.');

            return self::FAILURE;
        }

        $accountant = $this->accountant();
        $company = $this->company();
        $client = $this->client($company);

        $year = (int) ($this->option('year') ?? now()->year);
        $month = (int) ($this->option('month') ?? now()->month);

        foreach ($files as $file) {
            $path = $directory.'/'.$file;
            $temporary = tempnam(sys_get_temp_dir(), 'demo').'.'.pathinfo($file, PATHINFO_EXTENSION);
            copy($path, $temporary);

            $upload = new UploadedFile($temporary, $file, null, null, true);

            $import = $imports->store($company, $accountant, $upload, $year, $month);
            $imports->parse($import);
            $import->refresh();

            $this->line(sprintf(
                '%-40s %-22s rows=%-5d %s',
                Str::limit($file, 38),
                $import->report_type !== null ? $import->report_type->value : 'unknown',
                $import->row_count,
                $import->status->value,
            ));

            foreach ($import->summary['checks'] ?? [] as $check) {
                $this->line(sprintf('    [%-8s] %s', $check['level'], $check['message']));
            }

            if ($import->status->value === 'parsed' && ! ($import->summary['blocking'] ?? false)) {
                $imports->confirm($import);
                $this->info('    published');
            }
        }

        $this->newLine();
        $this->table(['Field', 'Value'], [
            ['Company', $company->name.' ('.$company->eik.')'],
            ['Accountant', $accountant->email],
            ['Client', $client->email],
            ['Dashboard', route('client.overview', $company)],
        ]);

        return self::SUCCESS;
    }

    private function accountant(): User
    {
        $user = User::firstOrNew(['email' => 'accountant@example.test']);
        $user->name = 'Demo Accountant';
        $user->password = 'password';
        $user->forceFill([
            'role' => UserRole::Accountant,
            'is_active' => true,
            'email_verified_at' => now(),
        ])->save();

        return $user;
    }

    private function client(Company $company): User
    {
        $user = User::firstOrNew(['email' => 'client@example.test']);
        $user->name = 'Demo Client';
        $user->password = 'password';
        $user->locale = 'bg';
        $user->forceFill([
            'role' => UserRole::Client,
            'is_active' => true,
            'email_verified_at' => now(),
        ])->save();

        $company->users()->syncWithoutDetaching([
            $user->getKey() => ['role_in_company' => CompanyRole::Client->value],
        ]);

        return $user;
    }

    private function company(): Company
    {
        $eik = $this->option('eik') ?? '999999999';

        $company = Company::firstOrNew(['eik' => $eik]);
        $companyOption = $this->option('company');
        $company->name = is_string($companyOption) ? $companyOption : ($company->name ?? 'Demo Company');
        $company->is_active = true;
        $company->save();

        $company->users()->syncWithoutDetaching([
            $this->accountant()->getKey() => ['role_in_company' => CompanyRole::Accountant->value],
        ]);

        return $company;
    }
}
