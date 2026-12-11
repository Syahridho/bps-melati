<?php

namespace App\Http\Requests;

use App\Models\Ticket;
use App\Models\TicketResponse;
use App\Rules\MeaningfulPublicReplyText;
use App\Rules\NotRepeatedText;
use App\Rules\NotSystemUiText;
use App\Rules\SafeSocialReplyText;
use App\Services\ReplyDeliveryPolicy;
use App\Services\Social\ComposeReplyText;
use App\Services\Social\InstagramReplyTargetResolver;
use App\Services\Social\PrivateReplyEligibility;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreTicketResponseRequest extends FormRequest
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
        if ($this->has('response_message') && is_string($this->input('response_message'))) {
            $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $this->input('response_message')) ?? '';

            $this->merge([
                'response_message' => trim($cleaned),
            ]);
        }

        // Terima ID tiket (UI) maupun ID komentar Instagram (API/tes), lalu
        // normalisasi ke ID tiket bubble. Server tetap memvalidasi thread.
        $rawReplyTo = $this->input('reply_to_comment_id');
        if ($rawReplyTo !== null && $rawReplyTo !== '') {
            $routeTicket = $this->route('ticket');
            $candidate = is_numeric($rawReplyTo) ? Ticket::find((int) $rawReplyTo) : null;

            if ($routeTicket instanceof Ticket) {
                $sameThread = $candidate !== null
                    && $candidate->socialPlatform() === 'instagram'
                    && (string) $candidate->instagramRootId() === (string) $routeTicket->instagramRootId();

                if (! $sameThread) {
                    $candidate = Ticket::query()
                        ->where('source_app', 'social_instagram')
                        ->where('ig_comment_id', (string) $rawReplyTo)
                        ->where('external_parent_id', $routeTicket->external_parent_id)
                        ->first();
                }
            }

            if ($candidate instanceof Ticket) {
                $this->merge(['reply_to_comment_id' => $candidate->id]);
            }
        }
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $ticket = $this->route('ticket');
        $platform = $ticket instanceof Ticket ? $ticket->socialPlatform() : null;
        $isPublic = $this->isPublicSocialReply($ticket);
        [$primaryTag, $extraTags] = $this->replyTags($ticket);

        $maxPublicRule = $platform === 'facebook'
            ? 'max:'.max(100, (int) config('social_reply.facebook.max_length', 8000))
            : 'max:2200';

        return [
            'response_type' => ['required', 'in:respon_awal,respon_substantif'],
            'response_message' => array_values(array_filter([
                'required',
                'string',
                'min:10',
                $isPublic ? $maxPublicRule : 'max:5000',
                new NotRepeatedText,
                new NotSystemUiText,
                ($isPublic && $platform !== null) ? new MeaningfulPublicReplyText : null,
                new SafeSocialReplyText($platform, $isPublic, $primaryTag, $extraTags),
            ])),
            'reply_to_comment_id' => ['nullable', 'integer'],
            'reply_to_id' => ['nullable', 'integer'],
            'force_internal' => ['nullable', 'boolean'],
            'confirm_duplicate' => ['nullable', 'boolean'],
            'extra_tags' => ['nullable', 'array', 'max:'.max(0, (int) config('social_reply.instagram.max_extra_tags', 3))],
            'extra_tags.*' => ['string', 'max:100'],
            'response_attachments' => ['nullable', 'array', 'max:3'],
            'response_attachments.*' => [
                'file',
                'mimes:jpg,jpeg,png,pdf',
                'mimetypes:image/jpeg,image/png,application/pdf',
                'max:2048',
            ],
            // Anti double submit / retry jaringan: UUID v4 dibuat frontend saat form dibuka.
            'idempotency_key' => ['nullable', 'uuid'],
            // Versi tiket yang dilihat pengguna; dipakai untuk deteksi layar usang.
            'expected_version' => ['nullable', 'integer', 'min:0'],
            // Opsional: kirim balasan ke media sosial asal tiket (default true untuk tiket sosmed).
            'send_to_social' => ['nullable', 'boolean'],
            'reply_channel' => ['nullable', 'in:comment,dm,both'],
            'tag_reporter' => ['nullable', 'boolean'],
        ];
    }

    public function resolvedTagReporter(?Ticket $ticket = null): bool
    {
        $target = $ticket ?? $this->route('ticket');
        if (! $target instanceof Ticket || $target->socialPlatform() !== 'facebook') {
            return false;
        }

        if ($this->boolean('force_internal') || ! $this->isPublicSocialReply($target)) {
            return false;
        }

        if ($this->resolvedReplyChannel() === 'dm') {
            return false;
        }

        if ($this->has('tag_reporter')) {
            return $this->boolean('tag_reporter');
        }

        $composer = app(ComposeReplyText::class);

        return $composer->sanitizeFacebookUserId($target->external_author_handle) !== null
            || $composer->sanitizeFacebookName($target->reporter_name) !== null;
    }

    public function resolvedReplyChannel(): string
    {
        $channel = (string) $this->input('reply_channel', 'comment');

        return in_array($channel, ['comment', 'dm', 'both'], true) ? $channel : 'comment';
    }

    /**
     * Validasi silang: bubble yang dibalas harus berada di thread/media yang sama.
     * Username/ID tujuan tidak pernah diterima dari klien.
     *
     * @return list<callable>
     */
    public function after(): array
    {
        return [
            function ($validator): void {
                $ticket = $this->route('ticket');
                if (! $ticket instanceof Ticket) {
                    return;
                }

                $targetResponse = null;
                $replyToResponseId = $this->input('reply_to_id');
                if ($replyToResponseId !== null && $replyToResponseId !== '') {
                    $targetResponse = is_numeric($replyToResponseId) ? TicketResponse::find((int) $replyToResponseId) : null;
                    if ($targetResponse === null || (int) $targetResponse->ticket_id !== (int) $ticket->id) {
                        $validator->errors()->add('reply_to_id', 'Tanggapan yang dibalas tidak ditemukan pada laporan ini.');

                        return;
                    }
                }

                $replyChannel = $this->resolvedReplyChannel();
                $sendToSocial = $this->has('send_to_social') ? $this->boolean('send_to_social') : true;
                if (! $this->boolean('force_internal') && $sendToSocial && in_array($replyChannel, ['dm', 'both'], true)) {
                    $bubble = $ticket;
                    $replyToCommentId = $this->input('reply_to_comment_id');
                    if ($ticket->socialPlatform() === 'instagram' && is_numeric($replyToCommentId) && (int) $replyToCommentId !== $ticket->id) {
                        $candidate = Ticket::find((int) $replyToCommentId);
                        if ($candidate !== null) {
                            $bubble = $candidate;
                        }
                    }

                    $eligibility = app(PrivateReplyEligibility::class)->forTicket($ticket, $bubble, $targetResponse);
                    if (! $eligibility['eligible']) {
                        $validator->errors()->add('reply_channel', $eligibility['reason'] ?? 'DM tidak dapat dikirim untuk komentar ini.');

                        return;
                    }
                }

                if ($ticket->socialPlatform() !== 'instagram') {
                    return;
                }

                $replyToId = $this->input('reply_to_comment_id');
                if ($replyToId !== null && $replyToId !== '' && ! is_numeric($replyToId)) {
                    $validator->errors()->add('reply_to_comment_id', 'Bubble yang dibalas tidak valid.');

                    return;
                }

                $replyTo = $replyToId ? Ticket::find((int) $replyToId) : $ticket;
                if ($replyTo === null
                    || $replyTo->socialPlatform() !== 'instagram'
                    || (string) $replyTo->instagramRootId() !== (string) $ticket->instagramRootId()) {
                    $validator->errors()->add('reply_to_comment_id', 'Bubble yang dibalas tidak berada di thread yang sama.');

                    return;
                }

                $extra = $this->input('extra_tags', []);
                if (! is_array($extra) || $extra === []) {
                    return;
                }

                $allowed = app(InstagramReplyTargetResolver::class)->threadUsernames($replyTo);
                foreach ($extra as $tag) {
                    $normalized = ltrim(mb_strtolower(trim((string) $tag)), '@');
                    if ($normalized === '' || ! in_array($normalized, $allowed, true)) {
                        $validator->errors()->add('extra_tags', 'Tag tambahan harus username yang ada di thread ini.');

                        return;
                    }
                }
            },
        ];
    }

    private function isPublicSocialReply(?Ticket $ticket): bool
    {
        if (! $ticket instanceof Ticket || $ticket->socialPlatform() === null) {
            return false;
        }

        // Default pengiriman sosial aktif; keputusan akhir tetap di policy.
        if ($this->boolean('force_internal')) {
            return false;
        }

        if ($this->has('send_to_social') && ! $this->boolean('send_to_social')) {
            return false;
        }

        $user = $this->user();
        if ($user === null) {
            return false;
        }

        return app(ReplyDeliveryPolicy::class)->decide($user, $ticket) === ReplyDeliveryPolicy::DELIVER;
    }

    /**
     * @return array{0: string|null, 1: list<string>}
     */
    private function replyTags(?Ticket $ticket): array
    {
        if (! $ticket instanceof Ticket) {
            return [null, []];
        }

        if ($ticket->socialPlatform() === 'facebook') {
            if (! $this->resolvedTagReporter($ticket)) {
                return [null, []];
            }

            $composer = app(ComposeReplyText::class);
            $userId = $composer->sanitizeFacebookUserId($ticket->external_author_handle);
            $name = $composer->sanitizeFacebookName($ticket->reporter_name);
            $realTag = $userId !== null ? '@['.$userId.']' : '';
            $textTag = $name !== null ? '@'.$name : '';
            $longestTag = mb_strlen($realTag) >= mb_strlen($textTag) ? $realTag : $textTag;

            return [$longestTag !== '' ? $longestTag : null, []];
        }

        if ($ticket->socialPlatform() !== 'instagram') {
            return [null, []];
        }

        $replyToId = $this->input('reply_to_comment_id');
        $bubble = $replyToId ? Ticket::find((int) $replyToId) : $ticket;
        if (! $bubble instanceof Ticket) {
            return [null, []];
        }

        $resolver = app(InstagramReplyTargetResolver::class);
        $replyToIdParam = $this->input('reply_to_id');
        $targetResponse = is_numeric($replyToIdParam) ? TicketResponse::find((int) $replyToIdParam) : null;
        $targetUsername = ($targetResponse instanceof TicketResponse && (int) $targetResponse->ticket_id === (int) $ticket->id && $targetResponse->user_id === null)
            ? ltrim(trim((string) $targetResponse->ig_username), '@')
            : '';

        $username = $targetUsername !== '' ? $targetUsername : $bubble->instagramUsername();
        $primaryTag = $username !== null && ! $resolver->isOwnAccount($username) ? $username : null;
        $extra = is_array($this->input('extra_tags')) ? $this->input('extra_tags') : [];

        return [
            $primaryTag,
            $resolver->normalizeExtraTags($bubble, $extra),
        ];

        // Catatan: validasi tidak memanggil Graph API. Fallback metadata hanya
        // dilakukan saat job benar-benar akan mengirim.
    }

    // Catatan: pengecekan status 'selesai' TIDAK dilakukan di sini. Sumber
    // kebenaran ada di App\Actions\ReplyToTicket (di dalam row lock), supaya
    // balasan tidak bisa lolos hanya karena membaca data basi sebelum lock.

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'response_type.required' => 'Jenis tanggapan wajib dipilih.',
            'response_type.in' => 'Jenis tanggapan tidak valid.',
            'response_message.required' => 'Pesan tanggapan wajib diisi.',
            'response_message.min' => 'Pesan tanggapan minimal 10 karakter.',
            'response_message.max' => 'Pesan tanggapan maksimal 5000 karakter.',
            'response_attachments.max' => 'Lampiran maksimal 3 file.',
            'response_attachments.*.mimes' => 'Lampiran harus berformat JPG, PNG, atau PDF.',
            'response_attachments.*.max' => 'Setiap lampiran maksimal 2MB.',
            'idempotency_key.uuid' => 'Kunci idempotensi tidak valid.',
            'expected_version.integer' => 'Versi tiket tidak valid.',
        ];
    }
}
