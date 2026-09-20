<?php

namespace App\Http\Requests\Superadmin;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateUserRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        /** @var User|null $user */
        $user = $this->route('user');

        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique(User::class)->ignore($user?->getKey())],
            'role' => ['required', Rule::in(UserRole::values())],
            'locale' => ['nullable', Rule::in(array_keys(config('app.available_locales')))],
            'is_active' => ['boolean'],
        ];
    }
}
