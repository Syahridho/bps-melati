<?php

namespace App\Http\Controllers\Dashboard\Recap;

use App\Http\Controllers\Controller;
use App\Support\ExportFilename;
use App\Support\RekapCache;
use App\Support\RekapReport;
use App\Support\RekapYears;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Response;

class MonthlyRecapController extends Controller
{
    private const MONTH_NAMES = [
        1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
        5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
        9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
    ];

    public function __invoke(Request $request): Response
    {
        [$year, $month] = $this->resolveParams($request->query('year'), $request->query('month'));
        $period = sprintf('%04d-%02d', $year, $month);
        $status = $this->resolveStatusParam($request->query('status'));
        $kedaluwarsa = $this->resolveKedaluwarsaParam($request->query('kedaluwarsa'));

        return Inertia::render('dashboard/admin/recap/monthly-recap/index', array_merge(
            $this->render($period, $status),
            $this->filterPayload($year, $month, $status, $kedaluwarsa)
        ));
    }

    public function print(Request $request): View
    {
        [$year, $month] = $this->resolveParams($request->query('year'), $request->query('month'));
        $period = sprintf('%04d-%02d', $year, $month);
        $status = $this->resolveStatusParam($request->query('status'));
        $kedaluwarsa = $this->resolveKedaluwarsaParam($request->query('kedaluwarsa'));

        return view('recap.monthly-print', array_merge(
            $this->render($period, $status),
            $this->filterPayload($year, $month, $status, $kedaluwarsa)
        ));
    }

    public function excel(Request $request): \Illuminate\Http\Response
    {
        [$year, $month] = $this->resolveParams($request->query('year'), $request->query('month'));
        $period = sprintf('%04d-%02d', $year, $month);
        $status = $this->resolveStatusParam($request->query('status'));
        $kedaluwarsa = $this->resolveKedaluwarsaParam($request->query('kedaluwarsa'));
        $periodeStr = str_replace(' ', '-', RekapReport::formatPeriod($period, 'F Y'));
        $filename = ExportFilename::make('Rekap-Bulanan', $periodeStr, 'xls');

        return response()
            ->view('recap.monthly-excel', array_merge(
                $this->render($period, $status),
                $this->filterPayload($year, $month, $status, $kedaluwarsa)
            ))
            ->header('Content-Type', 'application/vnd.ms-excel; charset=utf-8')
            ->header('Content-Disposition', 'attachment; filename="'.$filename.'"');
    }

    private function render(string $period, string $status = 'all'): array
    {
        return array_merge($this->payload($period, $status), ['penandaTangan' => RekapReport::signatory()]);
    }

    private function payload(string $period, string $status = 'all'): array
    {
        $currentYear = (string) now()->year;
        $periodYear = substr($period, 0, 4);

        // Periode lampau di-cache lebih lama (1 jam), periode berjalan/future pendek (60 detik)
        $ttl = ($periodYear < $currentYear) ? RekapCache::TTL : 60;

        return Cache::remember(
            RekapCache::key('bulanan', $period.':'.$status),
            $ttl,
            fn (): array => $this->buildReport($period, $status),
        );
    }

    private function resolveStatusParam(mixed $statusInput): string
    {
        $allowed = ['all', 'proses', 'selesai'];

        return is_string($statusInput) && in_array($statusInput, $allowed, true) ? $statusInput : 'all';
    }

    private function resolveKedaluwarsaParam(mixed $input): string
    {
        return ($input === '0' || $input === 0 || $input === false || $input === 'false') ? '0' : '1';
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function resolveParams(mixed $yearInput, mixed $monthInput): array
    {
        $currentYear = (int) now()->year;
        $currentMonth = (int) now()->month;

        $years = RekapYears::get();
        $minYear = (int) min($years);
        $maxYear = $currentYear;

        $year = filter_var($yearInput, FILTER_VALIDATE_INT);
        if ($year === false || $year < $minYear || $year > $maxYear) {
            $year = $currentYear;
        }

        $month = filter_var($monthInput, FILTER_VALIDATE_INT);
        if ($month === false || $month < 1 || $month > 12) {
            $month = ($year === $currentYear) ? $currentMonth : 12;
        }

        // Jika tahun berjalan dan bulan di masa depan, fallback ke bulan sekarang
        if ($year === $currentYear && $month > $currentMonth) {
            $month = $currentMonth;
        }

        return [$year, $month];
    }

    private function filterPayload(int $selectedYear, int $selectedMonth, string $status = 'all', string $kedaluwarsa = '1'): array
    {
        $years = RekapYears::get();
        $yearOptions = array_map(fn (string $y): array => [
            'value' => $y,
            'label' => 'Tahun '.$y,
        ], $years);

        $currentYear = (int) now()->year;
        $currentMonth = (int) now()->month;

        $months = [];
        for ($m = 1; $m <= 12; $m++) {
            $disabled = ($selectedYear === $currentYear && $m > $currentMonth);
            $months[] = [
                'value' => (string) $m,
                'label' => self::MONTH_NAMES[$m],
                'disabled' => $disabled,
            ];
        }

        return [
            'year' => (string) $selectedYear,
            'month' => (string) $selectedMonth,
            'status' => $status,
            'kedaluwarsa' => $kedaluwarsa,
            'showExpired' => $kedaluwarsa === '1',
            'years' => $yearOptions,
            'months' => $months,
        ];
    }

    private function buildReport(string $period, string $status = 'all'): array
    {
        $counts = RekapReport::countsByChannel($period, $status);
        $expiredByChannel = RekapReport::expiredCountsByChannel($period, $status);
        $rows = RekapReport::rowsFor($counts);

        $rowsWithExpired = array_map(function (array $row) use ($expiredByChannel): array {
            $children = array_map(function (array $child) use ($expiredByChannel): array {
                $child['kedaluwarsa'] = (int) ($expiredByChannel[$child['channel_id'] ?? 0] ?? 0);

                return $child;
            }, $row['children'] ?? []);

            $row['children'] = $children;
            $row['kedaluwarsa'] = $children !== []
                ? array_sum(array_column($children, 'kedaluwarsa'))
                : (int) ($expiredByChannel[$row['channel_id'] ?? 0] ?? 0);

            return $row;
        }, $rows['rows']);

        $totals = $rows['totals'];
        $totals['kedaluwarsa'] = RekapReport::expiredTotalForPeriods([$period], $status);

        return [
            'rows' => $rowsWithExpired,
            'totals' => $totals,
            'period' => $period,
            'periodLabel' => RekapReport::formatPeriod($period, 'F Y'),
            'periods' => array_map(fn (string $value): array => [
                'value' => $value,
                'label' => RekapReport::formatPeriod($value, 'F Y'),
            ], RekapReport::ticketPeriods()),
        ];
    }
}
