<?php

namespace App\Http\Controllers\Staff;

use App\Enums\ImportStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Staff\UploadImportRequest;
use App\Imports\Exceptions\ImportException;
use App\Jobs\ParseImportJob;
use App\Models\Company;
use App\Models\Import;
use App\Notifications\NewDataAvailable;
use App\Services\ImportService;
use App\Support\Area;
use App\Support\CompanyReadAudit;
use App\Support\Period;
use App\Support\Referrer;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * The upload workflow: choose files and a reporting month, review what the
 * portal read, then publish.
 */
class ImportController extends Controller
{
    public function __construct(private readonly ImportService $imports) {}

    public function create(Request $request, Company $company): Response
    {
        $this->authorize('upload', $company);

        $area = Area::of($request);
        $reported = now()->subMonth();

        return Inertia::render('staff/upload', [
            'company' => [
                'id' => $company->id,
                'name' => $company->name,
                'eik' => $company->eik,
                'can_upload' => true,
            ],
            'limits' => [
                'max_files' => (int) config('accounting.upload.max_files', 3),
                'max_size_kb' => (int) config('accounting.upload.max_size_kb', 20480),
                'extensions' => config('accounting.upload.extensions', ['xls', 'xlsx', 'csv']),
            ],
            'defaults' => [
                'year' => (int) $reported->year,
                'month' => (int) $reported->month,
            ],
            // The list comes from the server so that it agrees with the
            // default: a browser whose clock is a year out would otherwise
            // offer years that do not include the month we preselected.
            'years' => Period::selectableYears(),
            'links' => [
                'store' => $area->route('imports.store', $company),
                'company' => $area->route('companies.show', $company),
            ],
        ]);
    }

    public function store(UploadImportRequest $request, Company $company): RedirectResponse
    {
        $this->authorize('upload', $company);

        $year = (int) $request->validated('year');
        $month = (int) $request->validated('month');
        $created = [];
        $errors = [];

        foreach ($request->file('files', []) as $file) {
            try {
                $import = $this->imports->store($company, $request->user(), $file, $year, $month);

                // store() populates report_type if and only if the file fit the
                // synchronous budget (disk size + uncompressed container cap).
                if ($import->report_type !== null) {
                    $this->imports->parse($import);
                } else {
                    try {
                        ParseImportJob::dispatch($import->getKey());
                    } catch (Throwable $dispatchError) {
                        $this->imports->delete($import);

                        throw $dispatchError;
                    }
                }

                $created[] = $import->getKey();
            } catch (Throwable $exception) {
                report($exception);
                $errors[] = $file->getClientOriginalName().': '.ImportException::safeMessage($exception, 'imports.errors.upload_failed');
            }
        }

        if ($created === []) {
            return Referrer::back($request, Area::of($request)->route('imports.create', $company))
                ->with('error', implode("\n", $errors) ?: __('imports.errors.unrecognised'));
        }

        $request->session()->put('import.notify', $request->boolean('notify', true));

        $redirect = redirect()
            ->to(Area::of($request)->route('imports.show', $created[0]))
            ->with('import.batch', $created);

        // Some files may have failed while others were read; say so rather
        // than silently dropping them.
        return $errors === []
            ? $redirect
            : $redirect->with('error', implode("\n", $errors));
    }

    public function show(Request $request, Import $import): Response
    {
        $this->authorize('view', $import);

        CompanyReadAudit::record($request, $import->company);

        $canUpload = $request->user()->can('upload', $import->company);
        $batch = $request->session()->get('import.batch', [$import->getKey()]);

        $siblings = Import::query()
            ->whereIn('id', $batch)
            ->where('company_id', $import->company_id)
            ->when(! $canUpload, fn ($query) => $query->where('status', ImportStatus::Imported->value))
            ->orderBy('id')
            ->get()
            ->each(fn (Import $item) => $item->setRelation('company', $import->company));

        $area = Area::of($request);

        return Inertia::render('staff/import-preview', [
            'company' => [
                'id' => $import->company->id,
                'name' => $import->company->name,
                'eik' => $import->company->eik,
                'can_upload' => $canUpload,
            ],
            'imports' => $siblings->map(fn (Import $item): array => $this->payload($item, $area))->all(),
            'notify' => (bool) $request->session()->get('import.notify', true),
            'links' => ['company' => $area->route('companies.show', $import->company)],
        ]);
    }

    /** Polled by the preview screen while a large file is parsed on the queue. */
    public function status(Request $request, Import $import): JsonResponse
    {
        $this->authorize('view', $import);

        CompanyReadAudit::record($request, $import->company);

        return response()->json($this->payload($import, Area::of($request)));
    }

    public function confirm(Request $request, Import $import): RedirectResponse
    {
        $this->authorize('confirm', $import);

        try {
            $import = $this->imports->confirm($import);
        } catch (DomainException $exception) {
            return Referrer::back($request, Area::of($request)->route('imports.show', $import))
                ->with('error', $exception->getMessage());
        }

        activity()
            ->causedBy($request->user())
            ->performedOn($import)
            ->event('import.published')
            ->log('Published import');

        $notified = 0;

        if ($request->boolean('notify', true)) {
            $notified = $this->notifyClients($import);
        }

        return redirect()
            ->to(Area::of($request)->route('companies.show', $import->company))
            ->with('success', __('imports.confirmed', ['count' => $notified]));
    }

    public function destroy(Request $request, Import $import): RedirectResponse
    {
        $this->authorize('delete', $import);

        $area = Area::of($request);
        $company = $import->company;
        $preview = $area->route('imports.show', $import);

        try {
            $this->imports->delete($import);
        } catch (DomainException) {
            abort(403);
        }

        activity()
            ->causedBy($request->user())
            ->performedOn($import)
            ->event('import.deleted')
            ->withProperties(['filename' => $import->original_filename])
            ->log('Deleted import');

        // Back to wherever it was deleted from — a company page or a list of
        // uploads outlives the upload it showed. The preview screen does not:
        // it *is* the upload, so going back to it would land on a 404, and
        // neither does an address on somebody else's site.
        $companyPage = $area->route('companies.show', $company);
        $back = Referrer::within($request, $companyPage);
        $isPreview = parse_url($back, PHP_URL_PATH) === parse_url($preview, PHP_URL_PATH);

        return redirect()
            ->to($isPreview ? $companyPage : $back)
            ->with('success', __('imports.deleted'));
    }

    /** Mails every client attached to the company that new figures are live. */
    private function notifyClients(Import $import): int
    {
        // Clients lose access while a company is inactive; emailing links that
        // return 403 leaks report availability they are no longer permitted to open.
        if (! $import->company->is_active) {
            return 0;
        }

        $clients = $import->company->clients()->where('is_active', true)->get();

        if ($clients->isEmpty()) {
            return 0;
        }

        Notification::send($clients, new NewDataAvailable(
            $import->company,
            $import->periodLabel(),
            $import->report_type !== null ? [$import->report_type->label()] : [],
        ));

        return $clients->count();
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(Import $import, Area $area): array
    {
        return [
            'id' => $import->id,
            'report_type' => $import->report_type?->value,
            'report_label' => $import->report_type?->label() ?? __('imports.detecting'),
            'source_system' => $import->source_system?->value,
            // Named, because a report recognised by its layout rather than by
            // its vendor should say so on the screen that asks the accountant
            // to confirm what the portal read.
            'source_label' => $import->source_system?->label() ?? '—',
            'status' => $import->status->value,
            'status_label' => $import->status->label(),
            'period_year' => $import->period_year,
            'period_month' => $import->period_month,
            'period_label' => $import->periodLabel(),
            'period_from' => $import->period_from?->toDateString(),
            'period_to' => $import->period_to?->toDateString(),
            'detected_company_name' => $import->detected_company_name,
            'detected_eik' => $import->detected_eik,
            'currency' => $import->currency,
            'original_filename' => $import->original_filename,
            'file_size' => $import->file_size,
            'row_count' => $import->row_count,
            'error_message' => $import->error_message,
            'checks' => $import->summary['checks'] ?? [],
            'blocking' => (bool) ($import->summary['blocking'] ?? ($import->status === ImportStatus::Parsed)),
            'totals' => $import->summary['totals'] ?? null,
            'report_totals' => $import->summary['report_totals'] ?? null,
            'is_confirmable' => $import->status === ImportStatus::Parsed,
            'created_at' => $import->created_at?->toIso8601String(),
            'status_url' => $area->route('imports.status', $import),
            'confirm_url' => $area->route('imports.confirm', $import),
            'delete_url' => $area->route('imports.destroy', $import),
        ];
    }
}
