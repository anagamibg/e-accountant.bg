<?php

namespace App\Http\Requests\Staff;

use App\Enums\UserRole;
use App\Models\Company;
use App\Models\User;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class CompanyRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        if ($user === null) {
            return false;
        }

        /** @var Company|null $company */
        $company = $this->route('company');

        return $company === null
            ? $user->can('create', Company::class)
            : $user->can('update', $company);
    }

    /**
     * Values that describe the company itself, without the assignment.
     *
     * @return array<string, mixed>
     */
    public function companyAttributes(): array
    {
        return collect($this->validated())->except(['client_id', 'assign_me'])->all();
    }

    /** The client this company is being created for, if one was chosen. */
    public function clientId(): ?int
    {
        $id = $this->validated('client_id');

        return $id === null ? null : (int) $id;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $actor = $this->user();

        $clientRule = Rule::exists(User::class, 'id')
            ->withoutTrashed()
            ->where('is_active', true)
            ->where('role', UserRole::Client->value);

        if ($actor !== null) {
            $clientRule->where(function (QueryBuilder $query) use ($actor): void {
                User::constrainAssignableClients($query, $actor);
            });
        }

        return [
            'name' => ['required', 'string', 'max:255'],
            'eik' => ['required', 'string', 'max:20', 'regex:/^\d{9}(\d{4})?$/'],
            'vat_number' => ['nullable', 'string', 'max:20'],
            'city' => ['nullable', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:255'],
            'mol' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'is_active' => ['boolean'],

            // Optional on creation: a company can exist before anyone from the
            // customer's side has an account.
            'client_id' => [
                'nullable',
                'integer',
                $clientRule,
            ],

            // Only a superadmin is asked; see Staff\CompanyController::store.
            'assign_me' => ['boolean'],
        ];
    }

    /**
     * Check EIK uniqueness only after all other fields pass validation, so an
     * invalid payload (e.g. empty name) cannot be used as a side-effect-free
     * oracle against the firm's client roster.
     *
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                /** @var Company|null $company */
                $company = $this->route('company');
                $eik = (string) $this->input('eik');

                $exists = Company::withTrashed()
                    ->where('eik', $eik)
                    ->when($company !== null, fn ($query) => $query->whereKeyNot($company->getKey()))
                    ->exists();

                if ($exists) {
                    $label = __('validation.attributes.eik');
                    $attribute = $label === 'validation.attributes.eik' ? 'eik' : $label;

                    $validator->errors()->add('eik', __('validation.unique', ['attribute' => $attribute]));
                }
            },
        ];
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('eik')) {
            $raw = $this->input('eik');

            if (is_scalar($raw)) {
                $this->merge(['eik' => preg_replace('/\D+/', '', (string) $raw)]);
            }
        }

        // A browser leaves an unchecked box out of the submission entirely, so
        // an edit has to state the switch either way or a company could never
        // be deactivated. Creation has no such field and keeps the default.
        if ($this->routeIs('*.companies.update')) {
            $this->merge(['is_active' => $this->boolean('is_active')]);
        }
    }
}
