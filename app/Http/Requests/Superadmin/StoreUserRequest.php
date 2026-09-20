<?php

namespace App\Http\Requests\Superadmin;

use App\Enums\UserRole;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class StoreUserRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique(User::class)],
            'role' => ['required', Rule::in(UserRole::values())],
            'locale' => ['nullable', Rule::in(array_keys(config('app.available_locales')))],

            // Optional. Given one, the account is usable immediately and no
            // invitation is sent; left empty, a random one is stored and the
            // invitation link is the only way in.
            'password' => ['nullable', 'string', 'confirmed', Password::defaults()],

            // Companies chosen while creating the account, so a client does
            // not have to be created and then found again to be assigned.
            'company_ids' => ['array'],
            'company_ids.*' => ['integer', Rule::exists(Company::class, 'id')->withoutTrashed()],
        ];
    }
}
