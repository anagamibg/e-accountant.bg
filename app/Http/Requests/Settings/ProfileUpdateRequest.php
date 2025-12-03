<?php

namespace App\Http\Requests\Settings;

use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class ProfileUpdateRequest extends FormRequest
{
    use PasswordValidationRules, ProfileValidationRules;

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $rules = $this->profileRules($this->user()->id);

        // Swapping the login address without re-authentication lets a stolen
        // session reset the password and defeat 2FA confirmation, so changing
        // email asks for the current password just like changing the password.
        if ($this->emailChanged()) {
            $rules['current_password'] = $this->currentPasswordRules();
        }

        return $rules;
    }

    private function emailChanged(): bool
    {
        $incoming = $this->input('email');

        return is_string($incoming) && $incoming !== $this->user()->email;
    }
}
