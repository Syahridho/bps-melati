<?php

namespace App\Http\Requests;

use App\Models\Ticket;
use App\Rules\NotRepeatedText;
use App\Rules\NotSystemUiText;
use App\Services\ReplyDeliveryPolicy;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class DeliverInternalResponseRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        $ticket = $this->route('ticket');

        if ($user === null) {
            return false;
        }

        if ($ticket instanceof Ticket) {
            // Satu sumber keputusan: operator bertugas hari ini lolos walau
            // bukan PIC, sementara operator lain tetap ditolak.
            return app(ReplyDeliveryPolicy::class)->decide($user, $ticket) !== ReplyDeliveryPolicy::FORBIDDEN;
        }

        return $user->isAdmin() || $user->isOperator();
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('body') && is_string($this->input('body'))) {
            $cleaned = strip_tags($this->input('body'));
            $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $cleaned) ?? '';

            $this->merge([
                'body' => trim($cleaned),
            ]);
        }
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'body' => ['required', 'string', 'min:10', 'max:5000', new NotRepeatedText, new NotSystemUiText],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'body.required' => 'Isi tanggapan wajib diisi.',
            'body.min' => 'Isi tanggapan minimal 10 karakter.',
            'body.max' => 'Isi tanggapan maksimal 5000 karakter.',
        ];
    }
}
