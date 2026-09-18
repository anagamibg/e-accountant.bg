<?php

namespace App\Http\Controllers\Client;

use App\Http\Controllers\Client\Concerns\ResolvesCompany;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Company;
use App\Models\LedgerEntry;
use App\Services\ActiveDataQuery;
use App\Services\DashboardMetrics;
use App\Support\AccountGroups;
use App\Support\CompanyCache;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Searchable list of individual postings, with drill-down from the charts.
 */
class LedgerController extends Controller
{
    use ResolvesCompany;

    private const PER_PAGE = 50;

    public function __construct(
        private readonly ActiveDataQuery $data,
        private readonly DashboardMetrics $metrics,
    ) {}

    public function index(Request $request, Company $company): Response
    {
        $this->authorizeCompany($company);

        $period = $this->period($request, $company);

        // One builder for the page: ledger() resolves which imports are live
        // before it can filter anything, and the dropdown below was asking
        // that all over again.
        $ledger = $this->data->ledger($company);

        $query = (clone $ledger)
            ->whereBetween('entry_date', [$period->from->toDateString(), $period->to->toDateString()]);

        $this->applyFilters($query, $request);

        // "rows" is a reserved word in MySQL 8, so the count is aliased.
        $totals = (clone $query)
            ->selectRaw('SUM(debit) as total_debit, SUM(credit) as total_credit, COUNT(*) as row_total')
            ->first();

        $entries = $query
            ->orderBy('entry_date')
            ->orderBy('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        // The same rows label the entries and fill the account filter.
        $accounts = Account::query()
            ->where('company_id', $company->getKey())
            ->orderBy('code')
            ->get(['code', 'name']);

        $names = $accounts->pluck('name', 'code');

        $entries->through(fn (LedgerEntry $entry): array => [
            'id' => $entry->id,
            'account_code' => $entry->account_code,
            'account_name' => $names[$entry->account_code] ?? AccountGroups::fallbackName($entry->account_code),
            'entry_date' => $entry->entry_date->toDateString(),
            'doc_type' => $entry->doc_type,
            'doc_number' => $entry->doc_number,
            'contra_account_code' => $entry->contra_account_code,
            'contra_analytic' => $entry->contra_analytic,
            'leading_analytic' => $entry->leading_analytic,
            'comment' => $entry->comment,
            'debit' => (float) $entry->debit,
            'credit' => (float) $entry->credit,
        ]);

        return Inertia::render('client/ledger', [
            ...$this->baseProps($company, $period),
            'context' => $this->metrics->context($company, $period),
            'entries' => $entries,
            'totals' => [
                'debit' => round((float) ($totals->total_debit ?? 0), 2),
                'credit' => round((float) ($totals->total_credit ?? 0), 2),
                'rows' => (int) ($totals->row_total ?? 0),
            ],
            'filters' => [
                'account' => is_string($request->query('account')) ? $request->query('account') : null,
                'doc_type' => is_string($request->query('doc_type')) ? $request->query('doc_type') : null,
                'search' => is_string($request->query('search')) ? $request->query('search') : null,
            ],
            'accounts' => $accounts
                ->map(fn (Account $account): array => [
                    'code' => $account->code,
                    'name' => $account->name ?: AccountGroups::fallbackName($account->code),
                ])
                ->all(),
            'docTypes' => $this->docTypes($company, $ledger),
        ]);
    }

    /**
     * The document types this company has ever booked, for the filter.
     *
     * Cached under the company's data version, which is what a publish
     * bumps: the list changes when an import lands and at no other time,
     * and working it out means a distinct over the company's whole ledger.
     *
     * @param  Builder<LedgerEntry>  $ledger
     * @return array<int, string>
     */
    private function docTypes(Company $company, Builder $ledger): array
    {
        return CompanyCache::remember(
            $company,
            'doc_types',
            now()->addHours(6),
            fn (): array => $ledger
                ->whereNotNull('doc_type')
                ->distinct()
                ->orderBy('doc_type')
                ->pluck('doc_type')
                ->all(),
        );
    }

    /**
     * @param  Builder<LedgerEntry>  $query
     */
    private function applyFilters(Builder $query, Request $request): void
    {
        $account = $request->query('account');

        if (is_string($account) && $account !== '') {
            $query->where('account_code', 'like', $this->escapeLike($account).'%');
        }

        $docType = $request->query('doc_type');

        if (is_string($docType) && $docType !== '') {
            $query->where('doc_type', $docType);
        }

        $search = $request->query('search');

        if (is_string($search) && trim($search) !== '') {
            $term = '%'.$this->escapeLike(trim($search)).'%';

            $query->where(function (Builder $inner) use ($term): void {
                $inner->where('comment', 'like', $term)
                    ->orWhere('contra_analytic', 'like', $term)
                    ->orWhere('leading_analytic', 'like', $term)
                    ->orWhere('doc_number', 'like', $term);
            });
        }
    }

    private function escapeLike(string $value): string
    {
        return addcslashes($value, '\\%_');
    }
}
