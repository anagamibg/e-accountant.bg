<?php

namespace App\Http\Controllers\Client;

use App\Enums\ImportStatus;
use App\Http\Controllers\Client\Concerns\ResolvesCompany;
use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Import;
use App\Services\DashboardMetrics;
use App\Services\DocumentLibrary;
use App\Support\Area;
use App\Support\Impersonation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The reports the accountant uploaded — the files behind the figures.
 *
 * The customer's own documents are a different screen and a different model;
 * see Client\DocumentController. What these two share is how the file is
 * served: stored outside the web root and streamed through a controller so a
 * policy decides every download. Signed URLs are deliberately not used, as a
 * leaked link would work without a session.
 */
class ReportController extends Controller
{
    use ResolvesCompany;

    public function __construct(private readonly DashboardMetrics $metrics) {}

    public function index(Request $request, Company $company): Response
    {
        $this->authorizeCompany($company);

        $area = Area::of($request);
        $period = $this->period($request, $company);

        $imports = Import::query()
            ->where('company_id', $company->getKey())
            ->when(! $request->user()->can('upload', $company), fn ($query) => $query->where('status', ImportStatus::Imported->value))
            ->whereIn('status', [ImportStatus::Imported->value, ImportStatus::Superseded->value])
            ->with('uploader:id,name')
            ->orderByDesc('period_year')
            ->orderByDesc('period_month')
            ->orderByDesc('id')
            ->get();

        return Inertia::render('client/reports', [
            ...$this->baseProps($company, $period),
            'context' => $this->metrics->context($company, $period),
            'reports' => $imports->map(fn (Import $import): array => [
                'id' => $import->id,
                'report_type' => $import->report_type?->value,
                'report_label' => $import->report_type?->label() ?? '',
                'status' => $import->status->value,
                'status_label' => $import->status->label(),
                'period_year' => $import->period_year,
                'period_month' => $import->period_month,
                'period_label' => $import->periodLabel(),
                'original_filename' => $import->original_filename,
                'file_size' => $import->file_size,
                'row_count' => $import->row_count,
                'uploader' => $import->uploader?->name,
                'imported_at' => $import->imported_at?->toIso8601String(),
                'created_at' => $import->created_at?->toIso8601String(),
                // Built here rather than on the page: the same screen is
                // served in three areas, and a link assembled in the browser
                // would have to guess which one it is in.
                'download_url' => $area->route('reports.download', [$company, $import]),
            ])->all(),
        ]);
    }

    public function download(Request $request, Company $company, Import $import): StreamedResponse
    {
        abort_unless($import->company_id === $company->getKey(), 404);

        $this->authorize('download', $import);

        abort_unless(Storage::disk('private')->exists($import->file_path), 404);

        activity()
            ->causedBy($request->user())
            ->performedOn($import)
            ->event('import.downloaded')
            ->withProperties(Impersonation::auditProperties($request))
            ->log('Downloaded source file');

        return Storage::disk('private')->download(
            $import->file_path,
            DocumentLibrary::safeName($import->original_filename, 'upload'),
        );
    }
}
