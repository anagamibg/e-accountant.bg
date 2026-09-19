<?php

namespace App\Http\Controllers\Client;

use App\Enums\DocumentType;
use App\Http\Controllers\Client\Concerns\ResolvesCompany;
use App\Http\Controllers\Controller;
use App\Http\Requests\Client\UploadDocumentRequest;
use App\Models\Company;
use App\Models\Document;
use App\Notifications\DocumentsUploaded;
use App\Services\DocumentLibrary;
use App\Support\Area;
use App\Support\Impersonation;
use App\Support\Period;
use App\Support\Referrer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Number;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use OverflowException;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * The customer's own paperwork, filed by month.
 *
 * This is the one company screen that is not read-only: invoices, till
 * reports and contracts go in here for the accountant to work from. The same
 * screen serves both sides — the customer to put documents in, the accountant
 * to take them out, one at a time or a month at a time — and it is mounted in
 * all three areas, so every link it hands out is built through the area the
 * reader is already in.
 *
 * It is read as folders — a year, then a month, then the documents — and the
 * open folder is in the URL rather than in the page's memory, so a month can
 * be linked to, reloaded and gone back to. Only the open folder's rows are
 * sent; the folders themselves are counted in one grouped query, because a
 * customer three years in has thousands of files and none of them belong in
 * a screen showing one month.
 *
 * @phpstan-type MonthTally array{year: int, month: int, files: int, bytes: int, types: array<string, int>}
 */
class DocumentController extends Controller
{
    use ResolvesCompany;

    public function __construct(private readonly DocumentLibrary $library) {}

    public function index(Request $request, Company $company): Response
    {
        $this->authorizeCompany($company);

        $area = Area::of($request);
        $open = $this->openFolder($request);
        $months = $this->months($company);

        return Inertia::render('client/documents', [
            ...$this->baseProps($company, $this->period($request, $company)),
            'open' => $open,
            // A month holds documents, not folders. Its siblings are one
            // step up, which the trail already offers.
            'folders' => $open['month'] === null
                ? $this->folders($area, $company, $months, $open['year'])
                : [],
            'documents' => $open['month'] === null
                ? []
                : $this->documents($company, $open['year'], $open['month'])
                    ->map(fn (Document $document): array => [
                        'id' => $document->id,
                        'type' => $document->type->value,
                        'type_label' => $document->type->label(),
                        'period_year' => $document->period_year,
                        'period_month' => $document->period_month,
                        'original_filename' => $document->original_filename,
                        'file_size' => $document->file_size,
                        'note' => $document->note,
                        'uploader' => $document->uploader?->name,
                        'created_at' => $document->created_at?->toIso8601String(),
                        'download_url' => $area->route('documents.download', [$company, $document]),
                        'delete_url' => $request->user()->can('delete', $document)
                            ? $area->route('documents.destroy', [$company, $document])
                            : null,
                    ])->all(),
            'total' => [
                'files' => (int) $months->sum('files'),
                'bytes' => (int) $months->sum('bytes'),
            ],
            'can' => ['upload' => $request->user()->can('uploadDocuments', $company)],
            'links' => [
                // Carrying the open folder, so the form arrives already set
                // to the month being looked at.
                'upload' => $this->folderLink($area, 'documents.create', $company, $open),
                'archive' => $area->route('documents.archive', $company),
                'root' => $area->route('documents', $company),
                'year' => $open['year'] === null
                    ? null
                    : $area->route('documents', [$company, 'year' => $open['year']]),
            ],
        ]);
    }

    /**
     * The upload form, on a screen of its own.
     *
     * It used to sit above the folders, which meant every reader coming to
     * look at one file was first shown a form they had not asked for. The
     * folder is for reading; this is for writing.
     */
    public function create(Request $request, Company $company): Response
    {
        $this->authorize('uploadDocuments', $company);

        $area = Area::of($request);
        $open = $this->openFolder($request);
        $now = now();

        return Inertia::render('client/document-upload', [
            ...$this->baseProps($company, $this->period($request, $company)),
            'types' => DocumentType::options(),
            'limits' => [
                'max_files' => (int) config('accounting.documents.max_files', 15),
                'max_size_kb' => (int) config('accounting.documents.max_size_kb', 20480),
                'max_total_kb' => (int) config('accounting.documents.max_total_kb', 51200),
                'extensions' => config('accounting.documents.extensions', []),
            ],
            // The folder it was opened from, when there is one: filing
            // something while looking at August is filing it for August.
            // Otherwise this month, because a customer uploading today is
            // almost always filing today's paperwork — unlike the
            // accountant, who reports on the month that has closed.
            'defaults' => [
                'year' => $open['year'] ?? (int) $now->year,
                'month' => $open['month'] ?? (int) $now->month,
            ],
            'years' => Period::selectableYears(),
            'links' => [
                'store' => $area->route('documents.store', $company),
                'back' => $this->folderLink($area, 'documents', $company, $open),
            ],
        ]);
    }

    /**
     * A link carrying the folder that is open, as deep as it goes.
     *
     * @param  array{year: int|null, month: int|null}  $open
     */
    private function folderLink(Area $area, string $route, Company $company, array $open): string
    {
        return $area->route($route, array_filter([
            'company' => $company->getKey(),
            'year' => $open['year'],
            'month' => $open['month'],
        ], static fn (?int $value): bool => $value !== null));
    }

    /**
     * The folder the reader has opened, read off the URL.
     *
     * A month without a year says nothing, so it is ignored rather than
     * guessed at.
     *
     * @return array{year: int|null, month: int|null}
     */
    private function openFolder(Request $request): array
    {
        $year = $request->integer('year');
        $month = $request->integer('month');

        $year = $year >= 2000 && $year <= Period::latestSelectableYear() ? $year : null;

        return [
            'year' => $year,
            'month' => $year !== null && $month >= 1 && $month <= 12 ? $month : null,
        ];
    }

    /**
     * Every month that holds documents, with how many, how much and of what.
     *
     * Counted rather than listed: a folder has to state its size before it
     * is opened, and a customer three years in has thousands of rows that
     * belong in none of the screens that ask this question.
     *
     * @return Collection<int, MonthTally>
     */
    private function months(Company $company): Collection
    {
        return Document::query()
            ->where('company_id', $company->getKey())
            ->selectRaw('period_year, period_month, type, count(*) as files, coalesce(sum(file_size), 0) as bytes')
            ->groupBy('period_year', 'period_month', 'type')
            ->orderByDesc('period_year')
            ->orderByDesc('period_month')
            ->get()
            ->groupBy(fn (Document $row): string => $row->period_year.'-'.$row->period_month)
            ->map(fn (Collection $rows): array => [
                'year' => (int) $rows->first()->period_year,
                'month' => (int) $rows->first()->period_month,
                'files' => (int) $rows->sum(fn (Document $row): int => (int) $row->getAttribute('files')),
                'bytes' => (int) $rows->sum(fn (Document $row): int => (int) $row->getAttribute('bytes')),
                'types' => $rows
                    ->mapWithKeys(fn (Document $row): array => [
                        $row->type->value => (int) $row->getAttribute('files'),
                    ])
                    ->all(),
            ])
            ->values();
    }

    /**
     * What a folder holds, most of it first.
     *
     * @param  Collection<int, MonthTally>  $months
     * @return array<int, array{type: string, label: string, count: int}>
     */
    private function mix(Collection $months): array
    {
        $counts = [];

        foreach ($months as $month) {
            foreach ($month['types'] as $type => $files) {
                $counts[$type] = ($counts[$type] ?? 0) + $files;
            }
        }

        arsort($counts);

        return array_map(static fn (string $type, int $count): array => [
            'type' => $type,
            'label' => DocumentType::from($type)->label(),
            'count' => $count,
        ], array_keys($counts), $counts);
    }

    /**
     * The folders on screen: the years, or the months of the year opened.
     *
     * @param  Collection<int, MonthTally>  $months
     * @return array<int, array<string, mixed>>
     */
    private function folders(Area $area, Company $company, Collection $months, ?int $year): array
    {
        if ($year !== null) {
            return $months
                ->where('year', $year)
                ->map(fn (array $month): array => [
                    'year' => $month['year'],
                    'month' => $month['month'],
                    'files' => $month['files'],
                    'bytes' => $month['bytes'],
                    'mix' => $this->mix(collect([$month])),
                    'url' => $area->route('documents', [
                        $company, 'year' => $month['year'], 'month' => $month['month'],
                    ]),
                    'archive_url' => $area->route('documents.archive', [
                        $company, 'year' => $month['year'], 'month' => $month['month'],
                    ]),
                ])
                ->values()
                ->all();
        }

        return $months
            ->groupBy('year')
            ->map(fn (Collection $group, int|string $of): array => [
                'year' => (int) $of,
                'month' => null,
                'files' => (int) $group->sum('files'),
                'bytes' => (int) $group->sum('bytes'),
                'mix' => $this->mix($group),
                'url' => $area->route('documents', [$company, 'year' => (int) $of]),
                'archive_url' => $area->route('documents.archive', [$company, 'year' => (int) $of]),
            ])
            ->sortByDesc('year')
            ->values()
            ->all();
    }

    public function store(UploadDocumentRequest $request, Company $company): RedirectResponse
    {
        $this->authorize('uploadDocuments', $company);

        $type = DocumentType::from((string) $request->validated('type'));
        $year = (int) $request->validated('year');
        $month = (int) $request->validated('month');
        $note = $request->validated('note');
        $stored = [];
        $errors = [];

        foreach ($request->file('files', []) as $file) {
            try {
                $stored[] = $this->library->store(
                    $company,
                    $request->user(),
                    $file,
                    $type,
                    $year,
                    $month,
                    is_string($note) && trim($note) !== '' ? trim($note) : null,
                );
            } catch (Throwable $exception) {
                report($exception);
                $errors[] = $file->getClientOriginalName();
            }
        }

        if ($stored === []) {
            return Referrer::back($request, Area::of($request)->route('documents.create', $company))
                ->with('error', __('documents.upload_failed'));
        }

        activity()
            ->causedBy($request->user())
            ->performedOn($company)
            ->event('documents.uploaded')
            ->withProperties(['count' => count($stored), 'type' => $type->value])
            ->log('Uploaded documents');

        $this->notifyAccountants($request, $company, $stored);

        $flash = ['success' => __('documents.uploaded', ['count' => count($stored)])];

        if ($errors !== []) {
            $flash['error'] = __('documents.upload_partly_failed', ['files' => implode(', ', $errors)]);
        }

        // Into the folder it went into, which is not always the one that was
        // open: a message saying three files were filed, on a screen showing
        // a month without them, reads as a failure.
        return redirect()
            ->to(Area::of($request)->route('documents', [$company, 'year' => $year, 'month' => $month]))
            ->with($flash);
    }

    public function download(Request $request, Company $company, Document $document): StreamedResponse
    {
        abort_unless($document->company_id === $company->getKey(), 404);

        $this->authorize('download', $document);

        abort_unless(Storage::disk('private')->exists($document->file_path), 404);

        // The month can be pulled out in one click and that is logged, so one
        // file being pulled out has to be too: "who read this invoice?" is
        // the question the trail exists to answer.
        activity()
            ->causedBy($request->user())
            ->performedOn($company)
            ->event('document.downloaded')
            ->withProperties(Impersonation::auditProperties($request, [
                'filename' => $document->original_filename,
            ]))
            ->log('Downloaded document');

        return Storage::disk('private')->download(
            $document->file_path,
            DocumentLibrary::safeName($document->original_filename),
        );
    }

    /**
     * A month, a year or the whole folder, as one zip.
     *
     * Sending a hundred invoices one click at a time is the part of this the
     * accountant actually does every month, so the archive is built from the
     * same query the screen groups by. File count and total size are checked
     * via SQL before loading rows or touching disk, and HEAD requests return
     * headers without compressing anything.
     */
    public function archive(Request $request, Company $company): HttpResponse
    {
        $this->authorizeCompany($company);

        $validator = Validator::make($request->query(), [
            'year' => ['nullable', 'integer', 'min:2000', 'max:'.Period::latestSelectableYear()],
            'month' => ['nullable', 'integer', 'min:1', 'max:12'],
        ]);

        // GET requests are exempted from CSRF, so letting ValidationException
        // fall back to url()->previous() turns a cross-site link click into an
        // open redirect via the Referer header. Pin the failure redirect to
        // the company's own documents screen in the current area.
        if ($validator->fails()) {
            throw (new ValidationException($validator))
                ->redirectTo(Area::of($request)->route('documents', $company));
        }

        $validated = $validator->validated();

        $year = isset($validated['year']) ? (int) $validated['year'] : null;
        $month = $year === null || ! isset($validated['month']) ? null : (int) $validated['month'];

        $scope = Document::query()
            ->where('company_id', $company->getKey())
            ->when($year !== null, fn ($query) => $query->where('period_year', $year))
            ->when($month !== null, fn ($query) => $query->where('period_month', $month));

        $tally = (clone $scope)
            ->selectRaw('count(*) as files, coalesce(sum(file_size), 0) as bytes')
            ->first();

        $fileCount = (int) ($tally?->getAttribute('files') ?? 0);
        $totalBytes = (int) ($tally?->getAttribute('bytes') ?? 0);

        abort_if($fileCount === 0, 404);

        $maxFiles = (int) config('accounting.documents.archive_max_files', 200);
        $maxBytes = (int) config('accounting.documents.archive_max_bytes', 100 * 1024 * 1024);

        if (($maxFiles > 0 && $fileCount > $maxFiles) || ($maxBytes > 0 && $totalBytes > $maxBytes)) {
            return $this->archiveTooLargeResponse($request, $company, $year, $month, $maxFiles, $maxBytes);
        }

        $archiveName = $this->archiveName($company, $year, $month);

        // HEAD checks availability without burning worker time, temp space or
        // an audit entry on a body Symfony would discard.
        if ($request->isMethod('HEAD')) {
            return response('', 200, [
                'Content-Type' => 'application/zip',
                'Content-Disposition' => HeaderUtils::makeDisposition(
                    HeaderUtils::DISPOSITION_ATTACHMENT,
                    $archiveName,
                ),
            ]);
        }

        $documents = $scope
            ->orderByDesc('period_year')
            ->orderByDesc('period_month')
            ->orderByDesc('id')
            ->get(['id', 'company_id', 'period_year', 'period_month', 'original_filename', 'file_path', 'file_size']);

        try {
            $archive = $this->library->archive($company, $documents);
        } catch (OverflowException) {
            return $this->archiveTooLargeResponse($request, $company, $year, $month, $maxFiles, $maxBytes);
        }

        abort_if($archive['entries'] === 0 || $archive['path'] === null, 404);

        try {
            activity()
                ->causedBy($request->user())
                ->performedOn($company)
                ->event('documents.archived')
                ->withProperties(Impersonation::auditProperties($request, [
                    'count' => $archive['entries'],
                    'year' => $year,
                    'month' => $month,
                ]))
                ->log('Downloaded documents archive');

            return response()
                ->download($archive['path'], $archiveName)
                ->deleteFileAfterSend();
        } catch (Throwable $exception) {
            if (is_file($archive['path'])) {
                @unlink($archive['path']);
            }

            throw $exception;
        }
    }

    private function archiveTooLargeResponse(
        Request $request,
        Company $company,
        ?int $year,
        ?int $month,
        int $maxFiles,
        int $maxBytes,
    ): HttpResponse {
        $message = __('documents.archive_too_large', [
            'files' => $maxFiles,
            'size' => Number::fileSize($maxBytes, maxPrecision: 1),
        ]);

        if ($request->expectsJson()) {
            return response()->json(['message' => $message], 422);
        }

        return redirect()
            ->to($this->folderLink(Area::of($request), 'documents', $company, [
                'year' => $year,
                'month' => $month,
            ]))
            ->with('error', $message);
    }

    public function destroy(Request $request, Company $company, Document $document): RedirectResponse
    {
        abort_unless($document->company_id === $company->getKey(), 404);

        $this->authorize('delete', $document);

        activity()
            ->causedBy($request->user())
            ->performedOn($company)
            ->event('documents.deleted')
            ->withProperties(['filename' => $document->original_filename])
            ->log('Deleted document');

        $year = $document->period_year;
        $month = $document->period_month;

        $this->library->delete($document);

        return redirect()
            ->to($this->nearestFolder(Area::of($request), $company, $year, $month))
            ->with('success', __('documents.deleted'));
    }

    /**
     * The innermost folder that still holds something, after a deletion.
     *
     * A folder exists because documents are in it, so the last one leaving
     * takes the folder with it. Staying put would leave the reader inside a
     * folder that is no longer on the screen behind them.
     */
    private function nearestFolder(Area $area, Company $company, int $year, int $month): string
    {
        $holds = fn (array $folder): bool => Document::query()
            ->where('company_id', $company->getKey())
            ->forMonth(...$folder)
            ->exists();

        if ($holds([$year, $month])) {
            return $area->route('documents', [$company, 'year' => $year, 'month' => $month]);
        }

        if ($holds([$year])) {
            return $area->route('documents', [$company, 'year' => $year]);
        }

        return $area->route('documents', $company);
    }

    /**
     * The company's documents, newest month first, narrowed to a folder.
     *
     * @return Collection<int, Document>
     */
    private function documents(Company $company, ?int $year = null, ?int $month = null): Collection
    {
        return Document::query()
            ->where('company_id', $company->getKey())
            ->when($year !== null, fn ($query) => $query->where('period_year', $year))
            ->when($month !== null, fn ($query) => $query->where('period_month', $month))
            ->with('uploader:id,name')
            ->orderByDesc('period_year')
            ->orderByDesc('period_month')
            ->orderByDesc('id')
            ->get()
            // The company is the one already on the request. Saying so keeps
            // the delete check on each row from fetching it again, once per
            // document, through the policy.
            ->each(fn (Document $document) => $document->setRelation('company', $company));
    }

    /**
     * Tells the accountants looking after the company that paperwork arrived.
     *
     * One mail for the batch, not one per file: a customer filing a month of
     * invoices would otherwise send thirty. An accountant uploading on the
     * customer's behalf does not need telling about their own upload.
     *
     * @param  array<int, Document>  $stored
     */
    private function notifyAccountants(Request $request, Company $company, array $stored): void
    {
        $accountants = $company->accountants()
            ->where('is_active', true)
            ->whereKeyNot($request->user()->getKey())
            ->get();

        if ($accountants->isEmpty()) {
            return;
        }

        Notification::send($accountants, new DocumentsUploaded(
            $company,
            $request->user(),
            count($stored),
            $stored[0]->monthKey(),
            $stored[0]->type->label(),
        ));
    }

    /** ASCII only: the name travels in a header and through unzip. */
    private function archiveName(Company $company, ?int $year, ?int $month): string
    {
        $scope = match (true) {
            $month !== null => sprintf('%04d-%02d', $year, $month),
            $year !== null => (string) $year,
            default => 'all',
        };

        $eik = preg_replace('/[^A-Za-z0-9_-]/', '', $company->eik) ?: (string) $company->getKey();

        return "documents-{$eik}-{$scope}.zip";
    }
}
