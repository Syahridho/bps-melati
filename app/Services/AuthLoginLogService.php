<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Models\AuthLog;
use App\Models\DutySchedule;
use App\Models\DutyScheduleOverride;
use App\Models\User;
use App\Models\UserOffDay;
use App\Support\AuthLogger;
use App\Support\UserAgentParser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Layanan kueri, pemformatan, dan ekspor Log Login per bulan dari tabel `auth_logs`.
 * Read-only, khusus admin, seluruh tampilan waktu dalam WIB (Asia/Jakarta).
 *
 * Status piket & keterlambatan dihitung dinamis dari jadwal efektif tanggal login
 * (`DutyScheduleOverride` > `DutySchedule`, dikurangi `UserOffDay`) tanpa mengubah
 * data log lama di database.
 */
class AuthLoginLogService
{
    public const TZ = 'Asia/Jakarta';

    /** @var list<string> */
    public const LOGIN_EVENTS = [
        AuthLogger::LOGIN_SUCCESS,
        AuthLogger::LOGIN_FAILED,
        AuthLogger::LOCKED_OUT,
        AuthLogger::BLOCKED_ACTIVE_SESSION,
    ];

    /** @var list<string> */
    public const FAILED_EVENTS = [
        AuthLogger::LOGIN_FAILED,
        AuthLogger::LOCKED_OUT,
        AuthLogger::BLOCKED_ACTIVE_SESSION,
    ];

    public function __construct(
        private readonly DutyScheduleService $dutySchedules,
    ) {}

    public function currentMonth(): string
    {
        return now()->timezone(self::TZ)->format('Y-m');
    }

    public function normalizeMonth(mixed $value): string
    {
        $current = $this->currentMonth();

        if (! is_string($value) || ! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', trim($value))) {
            return $current;
        }

        $candidate = trim($value);

        // Bulan mendatang dinonaktifkan -> fallback ke bulan berjalan WIB.
        return $candidate > $current ? $current : $candidate;
    }

    public function monthLabel(string $month): string
    {
        return Carbon::createFromFormat('Y-m', $month, self::TZ)
            ->locale('id')
            ->translatedFormat('F Y');
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{
     *     data: list<array<string, mixed>>,
     *     meta: array{current_page: int, last_page: int, per_page: int, total: int, from: int|null, to: int|null},
     *     filters: array{log_month: string, month_label: string, user_id: string|null, status: string}
     * }
     */
    public function paginate(array $filters, int $perPage = 15): array
    {
        $perPage = max(5, min(100, $perPage));
        $normalized = $this->normalizeFilters($filters);

        $paginator = $this->buildQuery($normalized)
            ->orderByRaw('COALESCE(logged_in_at, created_at) DESC')
            ->orderByDesc('id')
            ->paginate($perPage);

        $dutyContext = $this->loadMonthDutyContext($normalized['log_month']);
        $rows = $paginator->getCollection()
            ->map(fn (AuthLog $log): array => $this->formatRow($log, $dutyContext))
            ->values()
            ->all();

        return [
            'data' => $rows,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
            'filters' => [
                'log_month' => $normalized['log_month'],
                'month_label' => $this->monthLabel($normalized['log_month']),
                'user_id' => $normalized['user_id'],
                'status' => $normalized['status'],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{
     *     rows: list<array<string, mixed>>,
     *     filters: array{log_month: string, month_label: string, user_id: string|null, status: string},
     *     filter_summary: string
     * }
     */
    public function allForExport(array $filters, int $limit = 5000): array
    {
        $normalized = $this->normalizeFilters($filters);
        $dutyContext = $this->loadMonthDutyContext($normalized['log_month']);

        $rows = $this->buildQuery($normalized)
            ->orderByRaw('COALESCE(logged_in_at, created_at) DESC')
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn (AuthLog $log): array => $this->formatRow($log, $dutyContext))
            ->values()
            ->all();

        return [
            'rows' => $rows,
            'filters' => [
                'log_month' => $normalized['log_month'],
                'month_label' => $this->monthLabel($normalized['log_month']),
                'user_id' => $normalized['user_id'],
                'status' => $normalized['status'],
            ],
            'filter_summary' => $this->describeFilters($normalized),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function buildExcelBinary(array $filters): string
    {
        $export = $this->allForExport($filters);
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Log Login');

        $sheet->setCellValue('A1', 'LOG LOGIN PENGGUNA — APLIKASI MELATI BPS PROVINSI RIAU');
        $sheet->mergeCells('A1:K1');
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(12);

        $sheet->setCellValue('A2', 'Filter: '.$export['filter_summary'].' | Dicetak: '.$this->formatWib(now()));
        $sheet->mergeCells('A2:K2');
        $sheet->getStyle('A2')->getFont()->setSize(9)->setItalic(true);

        $headers = [
            'A4' => 'No',
            'B4' => 'Nama',
            'C4' => 'Role',
            'D4' => 'Tanggal',
            'E4' => 'Jam Login (WIB)',
            'F4' => 'Waktu Logout (WIB)',
            'G4' => 'Status Piket',
            'H4' => 'Keterlambatan',
            'I4' => 'IP Address',
            'J4' => 'Perangkat / Browser',
            'K4' => 'Status',
        ];

        foreach ($headers as $cell => $label) {
            $sheet->setCellValue($cell, $label);
        }

        $sheet->getStyle('A4:K4')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1E3A5F']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'D1D5DB']]],
        ]);
        $sheet->getRowDimension(4)->setRowHeight(22);

        $rowIndex = 5;
        foreach ($export['rows'] as $i => $row) {
            $sheet->setCellValue("A{$rowIndex}", $i + 1);
            $sheet->setCellValue("B{$rowIndex}", $row['name']);
            $sheet->setCellValue("C{$rowIndex}", $row['role_label']);
            $sheet->setCellValue("D{$rowIndex}", $row['date_wib']);
            $sheet->setCellValue("E{$rowIndex}", $row['login_time_wib']);
            $sheet->setCellValue("F{$rowIndex}", $row['logout_display']);
            $sheet->setCellValue("G{$rowIndex}", $row['duty_status_label']);
            $sheet->setCellValue("H{$rowIndex}", $row['lateness_label']);
            $sheet->setCellValue("I{$rowIndex}", $row['ip_address']);
            $sheet->setCellValue("J{$rowIndex}", $row['device']);
            $sheet->setCellValue("K{$rowIndex}", $row['status_label']);
            $rowIndex++;
        }

        if ($rowIndex > 5) {
            $lastRow = $rowIndex - 1;
            $sheet->getStyle("A5:K{$lastRow}")->applyFromArray([
                'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'E5E7EB']]],
                'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
            ]);
            $sheet->getStyle("A5:A{$lastRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("K5:K{$lastRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        }

        foreach (['A' => 6, 'B' => 24, 'C' => 15, 'D' => 16, 'E' => 16, 'F' => 24, 'G' => 15, 'H' => 20, 'I' => 16, 'J' => 22, 'K' => 12] as $col => $width) {
            $sheet->getColumnDimension($col)->setWidth($width);
        }

        $sheet->freezePane('A5');

        $writer = new Xlsx($spreadsheet);
        ob_start();
        $writer->save('php://output');

        return (string) ob_get_clean();
    }

    /**
     * @return list<array{id: int, name: string, role: string, role_label: string}>
     */
    public function usersForFilter(): array
    {
        return User::query()
            ->orderBy('name')
            ->get(['id', 'name', 'role'])
            ->map(fn (User $user): array => [
                'id' => $user->id,
                'name' => $user->name,
                'role' => $user->role instanceof UserRole ? $user->role->value : (string) $user->role,
                'role_label' => $this->roleLabel($user->role instanceof UserRole ? $user->role->value : (string) $user->role),
            ])
            ->values()
            ->all();
    }

    /**
     * @param  array{
     *     overrides: array<string, int>,
     *     schedules: array<string, int>,
     *     off_days: array<string, bool>,
     *     tolerance_minutes: int
     * }  $dutyContext
     * @return array<string, mixed>
     */
    public function formatRow(AuthLog $log, array $dutyContext): array
    {
        $isSuccess = $log->event === AuthLogger::LOGIN_SUCCESS;
        $loginAt = $log->logged_in_at ?? $log->created_at;
        $loginAtWib = $loginAt?->copy()->timezone(self::TZ);

        $name = $log->user?->name
            ?? (filled($log->email_masked) ? 'Akun tak dikenal ('.$log->email_masked.')' : '-');

        // Data lama tanpa kolom role ditampilkan "-", jangan dikarang.
        $role = filled($log->role) ? (string) $log->role : null;
        $roleLabel = $role !== null ? $this->roleLabel($role) : '-';

        [$logoutDisplay, $logoutState] = $this->resolveLogoutDisplay($log, $isSuccess);
        [$isOnDuty, $dutyStatusLabel, $lateMinutes, $isLate, $latenessLabel] = $this->resolveDutyAndLateness(
            $log,
            $isSuccess,
            $loginAtWib,
            $dutyContext,
        );

        return [
            'id' => $log->id,
            'user_id' => $log->user_id,
            'name' => $name,
            'role' => $role,
            'role_label' => $roleLabel,
            'date_wib' => $loginAtWib !== null ? $loginAtWib->copy()->locale('id')->translatedFormat('d M Y') : '-',
            'login_time_wib' => $loginAtWib !== null ? $loginAtWib->format('H.i').' WIB' : '-',
            'logged_in_at' => $loginAtWib?->toIso8601String(),
            'logged_in_at_wib' => $loginAt !== null ? $this->formatWib($loginAt) : '-',
            'logged_out_at' => $log->logged_out_at?->copy()->timezone(self::TZ)->toIso8601String(),
            'logout_display' => $logoutDisplay,
            'logout_state' => $logoutState,
            'is_on_duty' => $isOnDuty,
            'duty_status_label' => $dutyStatusLabel,
            'late_minutes' => $lateMinutes,
            'is_late' => $isLate,
            'lateness_label' => $latenessLabel,
            'ip_address' => filled($log->ip_address) ? (string) $log->ip_address : '-',
            'device' => filled($log->user_agent) ? UserAgentParser::label($log->user_agent) : '-',
            'status' => $isSuccess ? 'success' : 'failed',
            'status_label' => $isSuccess ? 'Berhasil' : 'Gagal',
            'event' => $log->event,
            'reason' => is_array($log->meta) ? ($log->meta['reason'] ?? null) : null,
        ];
    }

    /**
     * Hitung status piket dan keterlambatan secara dinamis dari jadwal efektif
     * pada tanggal login WIB, tanpa memodifikasi data log lama di DB.
     *
     * @param  array{
     *     overrides: array<string, int>,
     *     schedules: array<string, int>,
     *     off_days: array<string, bool>,
     *     tolerance_minutes: int
     * }  $dutyContext
     * @return array{0: bool|null, 1: string, 2: int|null, 3: bool, 4: string}
     */
    private function resolveDutyAndLateness(AuthLog $log, bool $isSuccess, ?Carbon $loginAtWib, array $dutyContext): array
    {
        if (! $isSuccess || $loginAtWib === null || $log->user_id === null) {
            return [null, '-', null, false, '-'];
        }

        // Cek apakah user ini operator (dari snapshot role atau relasi user bila ada).
        $effectiveRole = $log->role ?? ($log->user?->role instanceof UserRole ? $log->user->role->value : $log->user?->role);
        if ($effectiveRole !== UserRole::Operator->value) {
            return [null, '-', null, false, '-'];
        }

        $dateStr = $loginAtWib->toDateString();
        $userId = (int) $log->user_id;

        if (isset($dutyContext['overrides'][$dateStr])) {
            $isOnDuty = $dutyContext['overrides'][$dateStr] === $userId;
        } else {
            $isScheduled = ($dutyContext['schedules'][$dateStr] ?? null) === $userId;
            $isOff = isset($dutyContext['off_days'][$dateStr.'|'.$userId]);
            $isOnDuty = $isScheduled && ! $isOff;
        }

        if (! $isOnDuty) {
            return [false, 'Tidak bertugas', null, false, '-'];
        }

        $hours = $this->dutySchedules->hoursFor($loginAtWib);
        if ($hours === null) {
            return [true, 'Bertugas', null, false, '-'];
        }

        $start = Carbon::parse($dateStr.' '.$hours['start'], self::TZ);
        $lateMinutes = max(0, (int) floor($start->diffInMinutes($loginAtWib, false)));
        $isLate = $lateMinutes > $dutyContext['tolerance_minutes'];
        $latenessLabel = $isLate ? "Terlambat {$lateMinutes} menit" : 'Tepat waktu';

        return [true, 'Bertugas', $lateMinutes, $isLate, $latenessLabel];
    }

    /**
     * Muat jadwal piket, override darurat, dan hari off untuk satu bulan (3 query ringan).
     *
     * @return array{
     *     overrides: array<string, int>,
     *     schedules: array<string, int>,
     *     off_days: array<string, bool>,
     *     tolerance_minutes: int
     * }
     */
    private function loadMonthDutyContext(string $month): array
    {
        $start = Carbon::createFromFormat('Y-m', $month, self::TZ)->startOfMonth()->toDateString();
        $end = Carbon::createFromFormat('Y-m', $month, self::TZ)->endOfMonth()->toDateString();

        $overrides = [];
        foreach (DutyScheduleOverride::query()->whereBetween('date', [$start, $end])->get(['date', 'replacement_user_id']) as $ov) {
            $overrides[$ov->date->toDateString()] = (int) $ov->replacement_user_id;
        }

        $schedules = [];
        foreach (DutySchedule::query()->whereBetween('date', [$start, $end])->get(['date', 'user_id']) as $sch) {
            $schedules[$sch->date->toDateString()] = (int) $sch->user_id;
        }

        $offDays = [];
        foreach (UserOffDay::query()->whereBetween('date', [$start, $end])->get(['date', 'user_id']) as $off) {
            $offDays[$off->date->toDateString().'|'.(int) $off->user_id] = true;
        }

        return [
            'overrides' => $overrides,
            'schedules' => $schedules,
            'off_days' => $offDays,
            'tolerance_minutes' => (int) config('duty_schedule.late_tolerance_minutes', 10),
        ];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function resolveLogoutDisplay(AuthLog $log, bool $isSuccess): array
    {
        if (! $isSuccess) {
            return ['-', 'none'];
        }

        if ($log->logged_out_at !== null) {
            if ($log->logout_reason === 'expired') {
                return ['Berakhir tanpa logout', 'expired'];
            }

            return [$this->formatWib($log->logged_out_at), 'logged_out'];
        }

        // Data lama sebelum kolom session_id_hash ada: tampilkan "-", jangan dikarang.
        if (blank($log->session_id_hash)) {
            return ['-', 'none'];
        }

        $user = $log->user;
        if (
            $user !== null
            && filled($user->current_session_id)
            && hash_equals((string) $log->session_id_hash, (string) AuthLogger::hashSessionId($user->current_session_id))
            && $user->isSessionActive()
        ) {
            return ['Aktif', 'active'];
        }

        return ['Berakhir tanpa logout', 'expired'];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{log_month: string, user_id: string|null, status: string}
     */
    private function normalizeFilters(array $filters): array
    {
        $logMonth = $this->normalizeMonth($filters['log_month'] ?? null);

        $rawUser = $filters['user_id'] ?? null;
        $userId = null;
        if ($rawUser === 'unknown') {
            $userId = 'unknown';
        } elseif (is_numeric($rawUser) && (int) $rawUser > 0) {
            $userId = (string) (int) $rawUser;
        }

        $rawStatus = $filters['status'] ?? 'all';
        $status = in_array($rawStatus, ['all', 'success', 'failed'], true)
            ? (string) $rawStatus
            : 'all';

        return [
            'log_month' => $logMonth,
            'user_id' => $userId,
            'status' => $status,
        ];
    }

    /**
     * @param  array{log_month: string, user_id: string|null, status: string}  $filters
     * @return Builder<AuthLog>
     */
    private function buildQuery(array $filters): Builder
    {
        $monthStartWib = Carbon::createFromFormat('Y-m', $filters['log_month'], self::TZ)->startOfMonth()->startOfDay();
        $monthEndWib = Carbon::createFromFormat('Y-m', $filters['log_month'], self::TZ)->endOfMonth()->endOfDay();

        $appTz = (string) config('app.timezone', 'UTC');
        $start = $monthStartWib->copy()->timezone($appTz);
        $end = $monthEndWib->copy()->timezone($appTz);

        $query = AuthLog::query()
            ->with(['user:id,name,role,current_session_id,last_activity_at,deleted_at'])
            ->whereIn('event', self::LOGIN_EVENTS)
            ->whereRaw('COALESCE(logged_in_at, created_at) BETWEEN ? AND ?', [
                $start->toDateTimeString(),
                $end->toDateTimeString(),
            ]);

        if ($filters['status'] === 'success') {
            $query->where('event', AuthLogger::LOGIN_SUCCESS);
        } elseif ($filters['status'] === 'failed') {
            $query->whereIn('event', self::FAILED_EVENTS);
        }

        if ($filters['user_id'] === 'unknown') {
            $query->whereNull('user_id');
        } elseif ($filters['user_id'] !== null) {
            $query->where('user_id', (int) $filters['user_id']);
        }

        return $query;
    }

    /**
     * @param  array{log_month: string, user_id: string|null, status: string}  $filters
     */
    private function describeFilters(array $filters): string
    {
        $parts = ['Bulan: '.$this->monthLabel($filters['log_month'])];

        if ($filters['user_id'] === 'unknown') {
            $parts[] = 'Pengguna: Akun tak dikenal';
        } elseif ($filters['user_id'] !== null) {
            $name = User::withTrashed()->whereKey((int) $filters['user_id'])->value('name');
            $parts[] = 'Pengguna: '.($name ?: '#'.$filters['user_id']);
        } else {
            $parts[] = 'Semua Pengguna';
        }

        $parts[] = 'Status: '.match ($filters['status']) {
            'success' => 'Berhasil',
            'failed' => 'Gagal',
            default => 'Semua',
        };

        return implode(' | ', $parts);
    }

    private function formatWib(Carbon $time): string
    {
        return $time->copy()->timezone(self::TZ)->locale('id')->translatedFormat('d M Y, H.i').' WIB';
    }

    private function roleLabel(string $role): string
    {
        return match ($role) {
            UserRole::Admin->value => 'Administrator',
            UserRole::Operator->value => 'Operator',
            UserRole::OperatorTim->value => 'Operator Tim',
            default => ucfirst(str_replace('_', ' ', $role)),
        };
    }
}
