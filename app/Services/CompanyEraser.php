<?php

namespace App\Services;

use App\Models\Company;
use App\Models\Document;
use App\Models\Import;
use App\Models\LedgerEntry;
use App\Support\CompanyCache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Removes a company and everything filed under it.
 *
 * Deleting a company has to be final rather than a soft delete: what is left
 * behind is a customer's books, the original spreadsheets and the documents
 * they sent in, and keeping those for a client the firm no longer works with
 * is not something to do by accident. The database cascades the rows; the
 * uploaded files are ours to clean up.
 */
class CompanyEraser
{
    /**
     * What will be destroyed, for the confirmation to state plainly.
     *
     * @return array{imports: int, documents: int, postings: int, files: int, people: int}
     */
    public function summary(Company $company): array
    {
        $imports = Import::query()->where('company_id', $company->getKey())->count();
        $documents = Document::query()->where('company_id', $company->getKey())->count();

        return [
            'imports' => $imports,
            'documents' => $documents,
            'postings' => LedgerEntry::query()->where('company_id', $company->getKey())->count(),
            'files' => $imports + $documents,
            'people' => $company->users()->count(),
        ];
    }

    public function erase(Company $company): void
    {
        $directory = "companies/{$company->getKey()}";

        DB::transaction(function () use ($company): void {
            // Imports point at each other through superseded_by_id, and the
            // constraint nulls rather than cascades; clearing the chain first
            // keeps the delete from tripping over its own rows.
            Import::query()
                ->where('company_id', $company->getKey())
                ->update(['superseded_by_id' => null]);

            $company->users()->detach();
            $company->forceDelete();
        });

        Storage::disk('private')->deleteDirectory($directory);
        CompanyCache::purge($company);
    }
}
