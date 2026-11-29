<?php

namespace App\Http\Requests\Settings;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateRatingSettingRequest extends FormRequest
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
            'rating_enabled' => ['required', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'rating_enabled.required' => 'Pengaturan penilaian pelapor wajib diisi.',
            'rating_enabled.boolean' => 'Pengaturan penilaian pelapor harus bernilai ya atau tidak.',
        ];
    }
}
