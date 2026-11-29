<?php

namespace App\Http\Requests\Settings;

use App\Enums\UserRole;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RedistributeUnassignedReportsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isAdmin() ?? false;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'operator_ids' => ['required', 'array', 'min:1'],
            'operator_ids.*' => [
                'integer',
                'distinct',
                Rule::exists('users', 'id')
                    ->where('role', UserRole::Operator->value)
                    ->where('is_active', true)
                    ->where('is_available', true)
                    ->whereNull('deleted_at'),
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'operator_ids.required' => 'Pilih minimal satu operator penerima laporan.',
            'operator_ids.array' => 'Daftar operator tidak valid.',
            'operator_ids.min' => 'Pilih minimal satu operator penerima laporan.',
            'operator_ids.*.integer' => 'Operator yang dipilih tidak valid.',
            'operator_ids.*.distinct' => 'Operator yang sama tidak boleh dipilih dua kali.',
            'operator_ids.*.exists' => 'Operator tim, nonaktif, tidak tersedia, atau terhapus tidak dapat menerima laporan.',
        ];
    }
}
