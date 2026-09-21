<?php

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Services\CommercialRegister;
use App\Services\Exceptions\RegistryUnavailable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Fills a new company's details from the commercial register.
 *
 * Answers JSON rather than an Inertia response: the form asks while the
 * accountant is still typing, and a page visit would throw away what they
 * have already entered.
 */
class CompanyLookupController extends Controller
{
    public function __invoke(Request $request, CommercialRegister $register): JsonResponse
    {
        $this->authorize('create', Company::class);

        $rawEik = $request->query('eik');
        $eik = is_scalar($rawEik) ? (string) preg_replace('/\D+/', '', (string) $rawEik) : '';

        try {
            $company = $register->lookup($eik);
        } catch (RegistryUnavailable) {
            return response()->json(['message' => __('companies.registry_unavailable')], 503);
        }

        if ($company === null) {
            return response()->json(['found' => false]);
        }

        return response()->json([
            'found' => true,
            'company' => $company->toArray(),
            // Scoped to visible companies so an unassigned accountant cannot use
            // the register lookup to enumerate the rest of the firm's roster.
            'taken' => Company::query()
                ->visibleTo($request->user())
                ->where('eik', $company->eik)
                ->exists(),
        ]);
    }
}
