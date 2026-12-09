<?php

namespace App\Console\Commands;

use App\Enums\DutyStatus;
use App\Models\DutySchedule;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\DutyScheduleService;
use App\Support\DutyCache;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class CorrectPastDutySchedule extends Command
{
    protected $signature = 'duty-schedule:correct {date : Tanggal jadwal (Y-m-d)} {user_id : ID operator} {--reason= : Alasan koreksi (minimal 10 karakter)}';

    protected $description = 'Koreksi khusus data jadwal piket lampau melalui CLI (wajib alasan dan tercatat di Audit Log).';

    public function handle(DutyScheduleService $dutySchedules): int
    {
        $dateInput = (string) $this->argument('date');
        $userId = (int) $this->argument('user_id');
        $reason = trim((string) $this->option('reason'));

        if (mb_strlen($reason) < 10) {
            $this->error('Opsi --reason wajib diisi minimal 10 karakter.');

            return self::FAILURE;
        }

        $operator = User::query()->find($userId);
        if (! $operator instanceof User || ! $operator->isOperator()) {
            $this->error('Operator tidak ditemukan.');

            return self::FAILURE;
        }

        $date = Carbon::createFromFormat('Y-m-d', $dateInput, $dutySchedules->timezone());
        if ($date === false) {
            $this->error('Format tanggal harus Y-m-d.');

            return self::FAILURE;
        }

        $existing = DutySchedule::query()->with('operator:id,name')->whereDate('date', $date->toDateString())->first();
        $before = $existing === null ? null : [
            'operator_id' => $existing->user_id,
            'operator_name' => $existing->operator?->name,
        ];

        DutySchedule::withoutLockGuard(function () use ($date, $operator, $reason): void {
            DutySchedule::query()->updateOrCreate(
                ['date' => $date->toDateString()],
                [
                    'user_id' => $operator->id,
                    'note' => 'Koreksi CLI: '.$reason,
                    'status' => DutyStatus::Active,
                ]
            );
        });

        DutyCache::forgetWeek($date);
        DutyCache::forgetToday($date->toDateString());

        AuditLogger::log(
            eventType: 'duty.schedule.manual_correction',
            category: 'jadwal',
            actor: null,
            meta: [
                'date' => $date->toDateString(),
                'before' => $before,
                'after' => [
                    'operator_id' => $operator->id,
                    'operator_name' => $operator->name,
                ],
                'reason' => $reason,
            ],
        );

        $this->info("Jadwal {$date->toDateString()} dikoreksi ke {$operator->name} dan dicatat di Audit Log.");

        return self::SUCCESS;
    }
}
