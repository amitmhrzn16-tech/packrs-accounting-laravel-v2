<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

class LoginRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string'],
            'totp_code' => ['nullable', 'string', 'digits:6'],
            'recovery_code' => ['nullable', 'string', 'max:32'],
        ];
    }

    public function messages(): array
    {
        return ['totp_code.digits' => 'The code has six digits.'];
    }

    public function prepareForValidation(): void
    {
        if ($this->has('email')) {
            $this->merge(['email' => strtolower(trim((string) $this->input('email')))]);
        }

        // Google Authenticator shows "123 456", and people type what they see.
        if (is_string($this->input('totp_code'))) {
            $this->merge(['totp_code' => preg_replace('/[\s-]/', '', $this->input('totp_code'))]);
        }
    }
}
