<?php

namespace App\Http\Requests\Settings;

use App\Models\CommentImportRun;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class RunSocialImportRequest extends FormRequest
{
    public const PRESETS = ['latest', '7d', '30d', '90d', '6m', '1y', 'custom'];

    public function authorize(): bool
    {
        return $this->user()?->isAdmin() ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $maxLimit = max(100, (int) config('services.social_import.backfill.max_comments_limit', 20000));

        return [
            'platform' => ['required', 'string', Rule::in(array_merge(CommentImportRun::PLATFORMS, ['all']))],
            'preset' => ['nullable', 'string', Rule::in(self::PRESETS)],
            'since' => ['required_if:preset,custom', 'nullable', 'date'],
            'until' => ['required_if:preset,custom', 'nullable', 'date'],
            'skip_existing' => ['nullable', 'boolean'],
            'max_comments' => ['nullable', 'integer', 'min:1', "max:{$maxLimit}"],
        ];
    }

    /**
     * @return list<callable>
     */
    public function after(): array
    {
        return [
            function ($validator): void {
                if ((string) $this->input('preset', 'latest') !== 'custom') {
                    return;
                }

                $sinceRaw = $this->input('since');
                $untilRaw = $this->input('until');
                if (! is_string($sinceRaw) || ! is_string($untilRaw) || $sinceRaw === '' || $untilRaw === '') {
                    return;
                }

                $tz = (string) config('app.timezone', 'Asia/Jakarta');
                try {
                    $since = Carbon::parse($sinceRaw, $tz)->startOfDay();
                    $until = Carbon::parse($untilRaw, $tz)->endOfDay();
                } catch (\Throwable) {
                    $validator->errors()->add('since', 'Format tanggal tidak valid.');

                    return;
                }

                $todayEnd = Carbon::now($tz)->endOfDay();
                if ($since->gt($until)) {
                    $validator->errors()->add('since', 'Tanggal mulai tidak boleh melebihi tanggal akhir.');
                }

                if ($until->gt($todayEnd)) {
                    $validator->errors()->add('until', 'Tanggal akhir tidak boleh di masa depan.');
                }

                $maxDays = max(1, (int) config('services.social_import.backfill.max_range_days', 730));
                if ($since->diffInDays($until) > $maxDays) {
                    $validator->errors()->add('since', "Rentang waktu maksimal {$maxDays} hari (2 tahun).");
                }
            },
        ];
    }

    /**
     * Hitung rentang waktu efektif berdasarkan preset atau tanggal kustom.
     *
     * @return array{preset: string, is_backfill: bool, since: Carbon|null, until: Carbon|null}
     */
    public function resolvedRange(): array
    {
        $preset = (string) ($this->validated('preset') ?? 'latest');
        if ($preset === 'latest') {
            return [
                'preset' => 'latest',
                'is_backfill' => false,
                'since' => null,
                'until' => null,
            ];
        }

        $tz = (string) config('app.timezone', 'Asia/Jakarta');
        $now = Carbon::now($tz);

        if ($preset === 'custom') {
            $since = Carbon::parse((string) $this->validated('since'), $tz)->startOfDay();
            $untilInput = Carbon::parse((string) $this->validated('until'), $tz)->endOfDay();
            $until = $untilInput->gt($now) ? $now : $untilInput;

            return [
                'preset' => 'custom',
                'is_backfill' => true,
                'since' => $since,
                'until' => $until,
            ];
        }

        $since = match ($preset) {
            '7d' => $now->copy()->subDays(7)->startOfDay(),
            '30d' => $now->copy()->subDays(30)->startOfDay(),
            '90d' => $now->copy()->subDays(90)->startOfDay(),
            '6m' => $now->copy()->subMonthsNoOverflow(6)->startOfDay(),
            '1y' => $now->copy()->subYear()->startOfDay(),
            default => $now->copy()->subDays(7)->startOfDay(),
        };

        return [
            'preset' => $preset,
            'is_backfill' => true,
            'since' => $since,
            'until' => $now,
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'platform.required' => 'Platform wajib dipilih.',
            'platform.in' => 'Platform tidak valid. Pilih youtube, facebook, instagram, atau all.',
            'preset.in' => 'Preset rentang waktu tidak valid.',
            'since.required_if' => 'Tanggal mulai wajib diisi untuk rentang kustom.',
            'until.required_if' => 'Tanggal akhir wajib diisi untuk rentang kustom.',
            'max_comments.min' => 'Batas komentar minimal 1.',
            'max_comments.max' => 'Batas komentar melebihi batas maksimal sistem.',
        ];
    }
}
