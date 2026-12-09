<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class AssignDutyScheduleRequest extends FormRequest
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
            'schedule_id' => ['nullable', 'integer'],
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'note' => ['nullable', 'string', 'max:255'],
            'confirm_pending' => ['nullable', 'boolean'],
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
            'user_id.required' => 'Operator wajib dipilih.',
            'user_id.exists' => 'Operator tidak ditemukan.',
            'note.max' => 'Catatan maksimal 255 karakter.',
        ];
    }

    public function confirmPending(): bool
    {
        return $this->boolean('confirm_pending');
    }
}
