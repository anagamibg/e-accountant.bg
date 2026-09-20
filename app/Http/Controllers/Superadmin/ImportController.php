<?php

namespace App\Http\Controllers\Superadmin;

use App\Http\Controllers\Controller;
use App\Models\Import;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Every upload across the platform, for support and troubleshooting.
 */
class ImportController extends Controller
{
    public function index(Request $request): Response
    {
        $imports = Import::query()
            ->with(['company:id,name,eik', 'uploader:id,name'])
            ->withChainPosition()
            ->when($request->query('status'), fn ($query, $status) => $query->where('status', $status))
            ->when($request->string('search')->trim()->value(), function ($query, string $search): void {
                $term = '%'.trim($search).'%';
                $query->where(function ($inner) use ($term): void {
                    $inner->where('original_filename', 'like', $term)
                        ->orWhereHas('company', fn ($company) => $company->where('name', 'like', $term)->orWhere('eik', 'like', $term));
                });
            })
            ->orderByDesc('id')
            ->paginate(30)
            ->withQueryString();

        $imports->through(fn (Import $import): array => [
            'id' => $import->id,
            'company' => [
                'id' => $import->company->id,
                'name' => $import->company->name,
                'url' => route('superadmin.companies.show', $import->company),
            ],
            'report_label' => $import->report_type?->label() ?? __('imports.detecting'),
            'status' => $import->status->value,
            'status_label' => $import->status->label(),
            'period_label' => $import->periodLabel(),
            'original_filename' => $import->original_filename,
            'file_size' => $import->file_size,
            'row_count' => $import->row_count,
            'uploader' => $import->uploader?->name,
            'error_message' => $import->error_message,
            'created_at' => $import->created_at?->toIso8601String(),
            'url' => route('superadmin.imports.show', $import),
            // Only the newest upload of a period may go; see Import::isNewestInChain.
            'delete_url' => $import->isNewestInChain() && $request->user()->can('delete', $import)
                ? route('superadmin.imports.destroy', $import)
                : null,
        ]);

        return Inertia::render('superadmin/imports', [
            'imports' => $imports,
            'filters' => [
                'status' => $request->query('status'),
                'search' => $request->query('search'),
            ],
        ]);
    }
}
