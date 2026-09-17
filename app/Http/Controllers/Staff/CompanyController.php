<?php

namespace App\Http\Controllers\Staff;

use App\Enums\CompanyRole;
use App\Enums\ImportStatus;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Staff\CompanyRequest;
use App\Models\Company;
use App\Models\Document;
use App\Models\Import;
use App\Models\User;
use App\Services\ActiveDataQuery;
use App\Services\CompanyEraser;
use App\Support\Area;
use App\Support\CompanyReadAudit;
use App\Support\Platform;
use App\Support\Referrer;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The company workspace, mounted under both staff areas.
 *
 * The screens are the same; the area decides what the list contains and which
 * cards the company page is allowed to show. See App\Support\Area.
 */
class CompanyController extends Controller
{
    public function __construct(private readonly ActiveDataQuery $data) {}

    public function index(Request $request): Response
    {
        $area = Area::of($request);
        $user = $request->user();

        $companies = Company::query()
            // In the accountant area the list always means "the companies
            // assigned to me", superadmins included: that is what the area
            // is for. The superadmin area is where every company lives.
            ->when(
                $area->isSuperadmin(),
                fn ($query) => $query->visibleTo($user),
                fn ($query) => $query->assignedTo($user),
            )
            ->withCount([
                'users as people_count',
                'imports as imported_count' => fn ($query) => $query->where('status', ImportStatus::Imported->value),
                'imports as failed_count' => fn ($query) => $query->where('status', ImportStatus::Failed->value),
                'imports as pending_count' => fn ($query) => $query->where('status', ImportStatus::Parsed->value),
            ])
            ->orderBy('name')
            ->get();

        $staleAfter = Platform::staleAfterDays();

        // Both of these are per-company questions asked once for the whole
        // list. Inside the map they were two queries a row, so the screen
        // every staff member lands on grew a query per company they look
        // after — the withCount above is done for exactly this reason.
        $ids = $companies->modelKeys();
        $lastImports = $this->data->lastImportedAtFor($ids);
        $coverage = $this->data->coverageFor($ids);

        return Inertia::render('staff/companies', [
            'area' => $area->value,
            'companies' => $companies->map(function (Company $company) use ($area, $staleAfter, $lastImports, $coverage): array {
                /** @var CarbonImmutable|null $last */
                $last = $lastImports->get($company->getKey());

                return [
                    'id' => $company->id,
                    'name' => $company->name,
                    'eik' => $company->eik,
                    'city' => $company->city,
                    'is_active' => $company->is_active,
                    'people_count' => (int) $company->getAttribute('people_count'),
                    'imported_count' => (int) $company->getAttribute('imported_count'),
                    'failed_count' => (int) $company->getAttribute('failed_count'),
                    'pending_count' => (int) $company->getAttribute('pending_count'),
                    'last_import_at' => $last?->toIso8601String(),
                    'is_stale' => $last === null || $last->diffInDays(now()) > $staleAfter,
                    'coverage' => $coverage->get($company->getKey(), collect()),
                    'url' => $area->route('companies.show', $company),
                    'upload_url' => $area->route('imports.create', $company),
                ];
            })->all(),
            'staleAfterDays' => $staleAfter,
            'links' => ['create' => $area->route('companies.create')],
        ]);
    }

    public function create(Request $request): Response
    {
        $this->authorize('create', Company::class);

        $area = Area::of($request);

        return Inertia::render('staff/company-form', [
            'company' => null,
            'clients' => $this->clientOptions($request->user()),
            'links' => [
                'store' => $area->route('companies.store'),
                'lookup' => $area->route('companies.lookup'),
            ],
        ]);
    }

    /**
     * Customers that a new company can be handed to right away.
     *
     * @return array<int, array<string, mixed>>
     */
    private function clientOptions(User $actor): array
    {
        $query = User::query()
            ->active()
            ->role(UserRole::Client);

        User::constrainAssignableClients($query, $actor);

        return $query
            ->orderBy('name')
            ->get(['id', 'name', 'email'])
            ->map(fn (User $user): array => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
            ])
            ->all();
    }

    public function store(CompanyRequest $request): RedirectResponse
    {
        $this->authorize('create', Company::class);

        $actor = $request->user();
        $clientId = $request->clientId();

        try {
            /** @var Company $company */
            $company = DB::transaction(function () use ($request, $actor, $clientId): Company {
                $lockIds = [$actor->getKey()];

                if ($clientId !== null && $clientId !== $actor->getKey()) {
                    $lockIds[] = $clientId;
                }

                sort($lockIds);

                // Lock actor and optional client in strictly ascending PK order
                // so concurrent role changes, deactivations, soft-deletes, or
                // detachments serialize cleanly without deadlocking.
                $lockedUsers = User::query()
                    ->whereIn('id', $lockIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                /** @var User|null $lockedActor */
                $lockedActor = $lockedUsers->get($actor->getKey());

                abort_if(
                    $lockedActor === null
                    || $lockedActor->trashed()
                    || ! $lockedActor->is_active
                    || ! ($lockedActor->isAccountant() || $lockedActor->isSuperadmin()),
                    403,
                );

                if ($clientId !== null) {
                    /** @var User|null $client */
                    $client = $lockedUsers->get($clientId);

                    $assignable = $client !== null
                        && ! $client->trashed()
                        && $client->is_active
                        && $client->isClient()
                        && (
                            $lockedActor->isSuperadmin()
                            || User::query()
                                ->whereKey($client->getKey())
                                ->tap(static fn ($query) => User::constrainAssignableClients($query, $lockedActor))
                                ->exists()
                        );

                    if (! $assignable) {
                        throw ValidationException::withMessages([
                            'client_id' => __('validation.exists', [
                                'attribute' => $this->translatedAttribute('client_id'),
                            ]),
                        ]);
                    }
                }

                $company = Company::create($request->companyAttributes());

                // An accountant only sees companies assigned to them, so creating one
                // always makes them its accountant. A superadmin already sees every
                // company; attaching them quietly is how one ends up listed as the
                // accountant of every company on the platform.
                if (! $lockedActor->isSuperadmin() || $request->boolean('assign_me')) {
                    $company->users()->attach($lockedActor->getKey(), [
                        'role_in_company' => CompanyRole::Accountant->value,
                    ]);
                }

                // Assigning the customer here saves a second trip through the
                // superadmin screens for the common case of one client, one company.
                if ($clientId !== null) {
                    $company->users()->syncWithoutDetaching([
                        $clientId => ['role_in_company' => CompanyRole::Client->value],
                    ]);
                }

                return $company;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'eik' => __('validation.unique', [
                    'attribute' => $this->translatedAttribute('eik'),
                ]),
            ]);
        }

        activity()
            ->causedBy($actor)
            ->performedOn($company)
            ->event('company.created')
            ->withProperties(array_filter([
                'eik' => $company->eik,
                'client_id' => $clientId,
            ], static fn (mixed $value): bool => $value !== null))
            ->log('Created company');

        return redirect()
            ->to(Area::of($request)->route('companies.show', $company))
            ->with('success', __('companies.company_created'));
    }

    public function show(Request $request, Company $company, CompanyEraser $eraser): Response
    {
        $this->authorize('view', $company);

        CompanyReadAudit::record($request, $company);

        $area = Area::of($request);
        $user = $request->user();
        $manages = $user->can('attachUsers', $company);
        $canUpload = $user->can('upload', $company);

        $imports = Import::query()
            ->where('company_id', $company->getKey())
            ->when(! $canUpload, fn ($query) => $query->where('status', ImportStatus::Imported->value))
            ->with('uploader:id,name')
            ->withChainPosition()
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            // The company is the one on the request already. Without saying
            // so, the delete check on each row fetches it again through the
            // policy — a hundred queries for a company we are looking at.
            ->each(fn (Import $import) => $import->setRelation('company', $company));

        return Inertia::render('staff/company', [
            'area' => $area->value,
            'company' => [
                'id' => $company->id,
                'name' => $company->name,
                'eik' => $company->eik,
                'vat_number' => $company->vat_number,
                'city' => $company->city,
                'address' => $company->address,
                'mol' => $company->mol,
                'notes' => $company->notes,
                'is_active' => $company->is_active,
                'can_upload' => $canUpload,
            ],
            'can' => [
                'upload' => $canUpload,
                'update' => $user->can('update', $company),
                'manage_access' => $manages,
                'delete' => $user->can('delete', $company),
            ],
            'links' => [
                'update' => $area->route('companies.update', $company),
                'upload' => $area->route('imports.create', $company),
                // The customer's dashboards are a deliberate step out of
                // this area; their paperwork is not, so it opens here.
                'client_view' => route('client.overview', $company),
                'documents' => $area->route('documents', $company),
                'lookup' => $area->route('companies.lookup'),
                'attach' => $manages ? route('superadmin.companies.users.attach', $company) : null,
                'destroy' => $user->can('delete', $company)
                    ? route('superadmin.companies.destroy', $company)
                    : null,
            ],
            'coverage' => $this->data->coverage($company),
            // An accountant starts here, so the company page says how much
            // paperwork is waiting rather than making them go and look.
            'documentCount' => Document::query()->where('company_id', $company->getKey())->count(),
            'members' => $company->users()
                ->orderBy('name')
                ->get(['users.id', 'users.name', 'users.email', 'users.role'])
                ->map(fn (User $member): array => [
                    'id' => $member->id,
                    'name' => $member->name,
                    'email' => $member->email,
                    'role' => $member->role->value,
                    'role_in_company' => (string) $member->getRelationValue('pivot')->getAttribute('role_in_company'),
                    'url' => $manages ? route('superadmin.users.show', $member) : null,
                    'detach_url' => $manages
                        ? route('superadmin.companies.users.detach', [$company, $member])
                        : null,
                ])
                ->all(),
            // Split by what the person would be doing here, because "assign a
            // user" asks the reader to know the difference between a client
            // and an accountant before they can choose.
            'candidates' => $manages ? [
                'clients' => $this->candidates($company, [UserRole::Client]),
                'accountants' => $this->candidates($company, [UserRole::Accountant, UserRole::Superadmin]),
            ] : null,
            'erase' => $user->can('delete', $company) ? $eraser->summary($company) : null,
            'imports' => $imports->map(fn (Import $import): array => [
                'id' => $import->id,
                'report_type' => $import->report_type?->value,
                'report_label' => $import->report_type?->label() ?? __('imports.detecting'),
                'status' => $import->status->value,
                'status_label' => $import->status->label(),
                'source_system' => $import->source_system?->value,
                'period_year' => $import->period_year,
                'period_month' => $import->period_month,
                'period_label' => $import->periodLabel(),
                'original_filename' => $import->original_filename,
                'file_size' => $import->file_size,
                'row_count' => $import->row_count,
                'uploader' => $import->uploader?->name,
                'imported_at' => $import->imported_at?->toIso8601String(),
                'created_at' => $import->created_at?->toIso8601String(),
                'error_message' => $canUpload ? $import->error_message : null,
                'url' => $area->route('imports.show', $import),
                'delete_url' => $import->isNewestInChain() && $user->can('delete', $import)
                    ? $area->route('imports.destroy', $import)
                    : null,
            ])->all(),
        ]);
    }

    public function update(CompanyRequest $request, Company $company): RedirectResponse
    {
        $this->authorize('update', $company);

        $tracked = ['name', 'eik', 'vat_number', 'city', 'address', 'mol', 'notes', 'is_active'];
        $before = $company->only($tracked);

        $company->fill($request->companyAttributes());

        $changes = [];

        foreach ($tracked as $field) {
            if ($company->isDirty($field)) {
                $changes[$field] = [
                    'old' => $before[$field],
                    'new' => $company->getAttribute($field),
                ];
            }
        }

        try {
            $company->save();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'eik' => __('validation.unique', [
                    'attribute' => $this->translatedAttribute('eik'),
                ]),
            ]);
        }

        if ($changes !== []) {
            activity()
                ->causedBy($request->user())
                ->performedOn($company)
                ->event('company.updated')
                ->withProperties(['changes' => $changes])
                ->log('Updated company');
        }

        return Referrer::back($request, Area::of($request)->route('companies.show', $company))
            ->with('success', __('companies.company_updated'));
    }

    private function translatedAttribute(string $attribute): string
    {
        $key = "validation.attributes.{$attribute}";
        $translated = __($key);

        return $translated === $key ? $attribute : $translated;
    }

    /**
     * People who could be added to this company in one of the two roles.
     *
     * @param  array<int, UserRole>  $roles
     * @return array<int, array<string, mixed>>
     */
    private function candidates(Company $company, array $roles): array
    {
        return User::query()
            ->active()
            ->whereIn('role', array_map(static fn (UserRole $role): string => $role->value, $roles))
            ->whereNotIn('id', $company->users()->pluck('users.id'))
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'role'])
            ->map(fn (User $user): array => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role->value,
            ])
            ->all();
    }
}
