<?php

namespace App\Http\Requests\Settings;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;

class UpdateAvatarRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Auth::check();
    }

    public function rules(): array
    {
        return [
            'avatar' => [
                'required',
                'file',
                'image',
                'mimes:jpg,jpeg,png,webp',
                'max:2048',
                'dimensions:min_width=128,min_height=128',
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'avatar.required' => 'File foto wajib dipilih.',
            'avatar.image' => 'File harus berupa gambar.',
            'avatar.mimes' => 'Format gambar harus JPG, PNG, atau WEBP.',
            'avatar.max' => 'Ukuran gambar maksimal 2 MB.',
            'avatar.dimensions' => 'Dimensi gambar minimal 128x128 piksel.',
        ];
    }
}
