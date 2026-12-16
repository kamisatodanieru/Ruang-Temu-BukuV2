<?php

namespace App\Http\Requests\Admin;

use App\Enums\RoleName;
use App\Models\User;
use App\Support\EmailNormalizer;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', User::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],
            'email' => ['required', 'string', 'lowercase', 'email', 'confirmed', 'max:150', EmailNormalizer::validationRule(), Rule::unique(User::class, 'email')],
            'role' => ['required', 'string', Rule::in([RoleName::Admin->value, RoleName::Petugas->value, RoleName::Anggota->value])],
            'current_password' => ['required_if:role,'.RoleName::Admin->value, 'nullable', 'string', 'current_password:web'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Nama lengkap wajib diisi.',
            'email.required' => 'Alamat email wajib diisi.',
            'email.confirmed' => 'Konfirmasi alamat email tidak cocok.',
            'email.unique' => 'Alamat email sudah terdaftar.',
            'role.required' => 'Peran wajib dipilih.',
            'role.in' => 'Peran yang dipilih tidak valid.',
            'current_password.required_if' => 'Kata sandi Anda saat ini wajib diisi untuk mengundang akun Admin baru.',
            'current_password.current_password' => 'Kata sandi Admin saat ini tidak sesuai.',
        ];
    }
}
