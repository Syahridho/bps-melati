<?php

namespace App\Services;

use App\Enums\AssignmentMode;
use App\Enums\DutyStatus;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Support\Facades\Gate;

/**
 * Satu pintu keputusan apakah sebuah balasan boleh dikirim ke pelapor.
 *
 * Aturan:
 *  - Admin selalu boleh mengirim ke pelapor.
 *  - Operator yang bertugas hari ini (jadwal aktif) boleh mengirim ke pelapor
 *    pada laporan siapa pun PIC-nya dan pada mode penugasan apa pun. Hak ini
 *    mengalahkan aturan mode Claim ("operator lain tidak bisa membalas").
 *  - Operator PIC yang tidak bertugas hari ini hanya boleh menyimpan
 *    tanggapan internal.
 *  - Operator lain (bukan PIC, tidak bertugas) ditolak.
 *
 * Untuk operator yang tidak bertugas, hak membalas tetap mengikuti
 * TicketPolicy (`reply`); service ini hanya menentukan tujuan pengirimannya.
 * Keputusan selalu dihitung di server dan tidak pernah memakai flag dari klien.
 */
class ReplyDeliveryPolicy
{
    public const DELIVER = 'deliver_to_reporter';

    public const INTERNAL = 'internal_only';

    public const FORBIDDEN = 'forbidden';

    public function __construct(private DutyScheduleService $dutySchedule) {}

    public function decide(User $user, Ticket $ticket): string
    {
        if ($user->isAdmin()) {
            return self::DELIVER;
        }

        // Operator bertugas hari ini memegang hak kirim ke pelapor tanpa
        // melihat PIC maupun mode penugasan. Pemeriksaan ini sengaja dilakukan
        // sebelum Gate `reply` agar operator bertugas tidak jatuh ke forbidden
        // hanya karena laporan dipegang PIC lain (termasuk tiket mode Claim
        // yang sudah diambil operator lain).
        if ($this->isOnDutyToday($user)) {
            return self::DELIVER;
        }

        // Cabang eksplisit laporan tanpa PIC pada mode Claim aktif: operator
        // belum boleh mengirim ke pelapor dan harus mengambil tiket lebih dulu.
        // Tidak ada pelonggaran hak kirim; ini hanya membuat alasannya spesifik
        // dan UI dapat menampilkan tombol "Ambil Tiket".
        if ($ticket->assigned_to === null && $this->isClaimEligible($ticket)) {
            return self::FORBIDDEN;
        }

        // Aturan akses laporan yang sudah ada tetap berlaku untuk operator yang
        // tidak bertugas: tiket tanpa PIC (mode free / round robin kosong) atau
        // tiket yang menjadi PIC-nya sendiri.
        if (! Gate::forUser($user)->allows('reply', $ticket)) {
            return self::FORBIDDEN;
        }

        if ($ticket->assigned_to !== null && (int) $ticket->assigned_to === (int) $user->id) {
            return self::INTERNAL;
        }

        return self::FORBIDDEN;
    }

    public function isClaimModeActive(): bool
    {
        return app(AssignmentModeService::class)->current() === AssignmentMode::Claim;
    }

    /**
     * Tiket dapat diklaim bila tercatat Claim atau mode aktif saat ini Claim.
     */
    public function isClaimEligible(Ticket $ticket): bool
    {
        return $ticket->assignment_mode === AssignmentMode::Claim->value
            || $this->isClaimModeActive();
    }

    /**
     * Jadwal berstatus `conflict` (perlu pengganti) tidak dihitung bertugas.
     */
    public function isOnDutyToday(User $user): bool
    {
        $today = $this->dutySchedule->todayDuty();

        return $today !== null
            && ($today['status'] ?? null) === DutyStatus::Active->value
            && (int) ($today['operator']['id'] ?? 0) === (int) $user->id;
    }

    /**
     * @return array{id: int|null, name: string|null, avatar_url: string|null}|null
     */
    public function onDutyOperator(): ?array
    {
        $today = $this->dutySchedule->todayDuty();

        if ($today === null || ($today['status'] ?? null) !== DutyStatus::Active->value) {
            return null;
        }

        return $today['operator'] ?? null;
    }

    /**
     * Mode komposer untuk frontend: deliver | internal | disabled.
     */
    public function composerMode(User $user, Ticket $ticket): string
    {
        return match ($this->decide($user, $ticket)) {
            self::DELIVER => 'deliver',
            self::INTERNAL => 'internal',
            default => 'disabled',
        };
    }

    /**
     * @return array{mode: string, on_duty_name: string|null, reason: string|null}
     */
    public function propsFor(User $user, Ticket $ticket): array
    {
        $decision = $this->decide($user, $ticket);
        $reason = null;

        if ($decision === self::FORBIDDEN) {
            if ($ticket->assigned_to === null && $this->isClaimEligible($ticket)) {
                $reason = 'Ambil tiket terlebih dahulu untuk membalas laporan ini.';
            } elseif ($ticket->assigned_to !== null
                && (int) $ticket->assigned_to !== (int) $user->id
                && $this->isClaimEligible($ticket)) {
                $reason = 'Tiket sudah diambil oleh '.($ticket->assignedTo?->name ?? 'operator lain').'.';
            } else {
                $reason = 'Anda tidak memiliki hak untuk mengirim balasan pada laporan ini.';
            }
        }

        return [
            'mode' => $this->composerMode($user, $ticket),
            'on_duty_name' => $this->onDutyOperator()['name'] ?? null,
            'reason' => $reason,
        ];
    }
}
