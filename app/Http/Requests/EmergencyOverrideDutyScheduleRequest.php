<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class EmergencyOverrideDutyScheduleRequest extends FormRequest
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
            'date' => ['required', 'date_format:Y-m-d'],
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'reason' => ['required', 'string', 'min:10', 'max:500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'date.required' => 'Tanggal wajib dipilih.',
            'date.date_format' => 'Format tanggal tidak valid.',
            'user_id.required' => 'Operator pengganti wajib dipilih.',
            'user_id.exists' => 'Operator pengganti tidak ditemukan.',
            'reason.required' => 'Alasan penggantian darurat wajib diisi.',
            'reason.min' => 'Alasan penggantian darurat minimal 10 karakter.',
            'reason.max' => 'Alasan penggantian darurat maksimal 500 karakter.',
        ];
    }
}
