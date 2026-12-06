<?php

namespace App\Http\Requests;

use App\Enums\HolidayType;
use Illuminate\Foundation\Http\FormRequest;

class StoreHolidayRequest extends FormRequest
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
            'date' => ['required', 'date_format:Y-m-d', 'unique:holidays,date'],
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', 'in:'.implode(',', HolidayType::values())],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'date.required' => 'Tanggal libur wajib diisi.',
            'date.date_format' => 'Format tanggal tidak valid.',
            'date.unique' => 'Tanggal tersebut sudah terdaftar sebagai hari libur.',
            'name.required' => 'Nama hari libur wajib diisi.',
            'name.max' => 'Nama hari libur maksimal 255 karakter.',
            'type.required' => 'Jenis hari libur wajib dipilih.',
            'type.in' => 'Jenis hari libur tidak valid.',
        ];
    }
}
