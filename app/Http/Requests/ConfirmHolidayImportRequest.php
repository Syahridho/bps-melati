<?php

namespace App\Http\Requests;

use App\Enums\HolidayType;
use Illuminate\Foundation\Http\FormRequest;

class ConfirmHolidayImportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isAdmin() ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'duplicate_mode' => ['required', 'in:skip,overwrite'],
            'rows' => ['required', 'array', 'min:1', 'max:500'],
            'rows.*.date' => ['required', 'date_format:Y-m-d'],
            'rows.*.name' => ['required', 'string', 'max:255'],
            'rows.*.type' => ['required', 'in:'.implode(',', HolidayType::values())],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'duplicate_mode.required' => 'Mode penanganan duplikat wajib dipilih.',
            'duplicate_mode.in' => 'Mode penanganan duplikat tidak valid.',
            'rows.required' => 'Tidak ada data hari libur yang dikirim.',
            'rows.min' => 'Minimal harus ada 1 baris valid untuk diimpor.',
        ];
    }
}
