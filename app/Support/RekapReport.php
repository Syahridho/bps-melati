<?php

namespace App\Support;

use App\Models\Channel;
use App\Models\Setting;
use App\Models\Ticket;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * Helper bersama untuk rekap bulanan & semesteran: pemetaan klasifikasi ke
 * kolom tabel, agregasi tiket per kanal, dan penyusunan baris kanal
 * (induk + anak) beserta totalnya.
 */
class RekapReport
{
    /**
     * Kolom klasifikasi pada tabel rekap (di luar kolom "jumlah").
     *
     * @var list<string>
     */
    public const COLUMNS = ['pengaduan_pst', 'pengaduan_lainnya', 'aspirasi', 'permintaan_informasi'];

    /**
     * Mode tampilan tabel rekap: `detail` (PST/Lain/Asp/Inf per bulan) dan
     * `ringkas` (satu kolom jumlah per bulan).
     */
    public const VIEW_MODE_DETAIL = 'detail';

    public const VIEW_MODE_RINGKAS = 'ringkas';

    /**
     * @var list<string>
     */
    public const VIEW_MODES = [self::VIEW_MODE_DETAIL, self::VIEW_MODE_RINGKAS];

    /**
     * Validasi query param `tampilan`; nilai kosong/tidak dikenal fallback ke detail.
     */
    public static function normalizeViewMode(?string $mode): string
    {
        return in_array($mode, self::VIEW_MODES, true) ? $mode : self::VIEW_MODE_DETAIL;
    }

    /**
     * Jumlah PST + Lain + Asp + Inf dari angka satu bulan (sumber tunggal
     * penjumlahan mode ringkas di backend: dipakai view print & Excel).
     *
     * @param  array<string, int>  $counts
     */
    public static function sumColumns(array $counts): int
    {
        $sum = 0;

        foreach (self::COLUMNS as $column) {
            $sum += (int) ($counts[$column] ?? 0);
        }

        return $sum;
    }

    /**
     * Bentuk ringkas matriks baris: `perPeriod[period]` jadi satu integer
     * (jumlah keempat klasifikasi). `jumlah` & `children` tidak berubah.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    public static function summaryRows(array $rows): array
    {
        return array_map(function (array $row): array {
            $row['perPeriod'] = self::summaryPerPeriod($row['perPeriod'] ?? []);
            $row['children'] = self::summaryRows($row['children'] ?? []);

            return $row;
        }, $rows);
    }

    /**
     * Bentuk ringkas total: tiap periode jadi satu integer, `jumlah` tetap.
     *
     * @param  array<string, mixed>  $totals
     * @return array<string, mixed>
     */
    public static function summaryTotals(array $totals): array
    {
        $summary = [];

        foreach ($totals as $key => $value) {
            $summary[$key] = in_array($key, ['jumlah', 'kedaluwarsa'], true)
                ? (int) $value
                : self::sumColumns(is_array($value) ? $value : []);
        }

        return $summary;
    }

    /**
     * Terapkan filter status pada query tiket rekap.
     *
     * @param  Builder  $query
     */
    public static function applyStatusFilter($query, string $status): void
    {
        if ($status === 'selesai') {
            $query->where('status', 'selesai');
        } elseif ($status === 'proses') {
            $query->where('status', '!=', 'selesai');
        }
        // 'all' (default) tidak menambah filter.
    }

    /**
     * Pemetaan klasifikasi + service_type ke kolom tabel.
     */
    public static function columnFor(string $classification, ?string $serviceType): ?string
    {
        return match ($classification) {
            'pengaduan' => $serviceType === 'pst' ? 'pengaduan_pst' : 'pengaduan_lainnya',
            'aspirasi' => 'aspirasi',
            'permintaan_informasi' => 'permintaan_informasi',
            default => null,
        };
    }

    /**
     * Agregasi tiket per kanal, per kolom klasifikasi, untuk satu periode.
     *
     * @param  string  $status  all|proses|selesai
     * @return array<int, array<string, int>>
     */
    public static function countsByChannel(string $period, string $status = 'all'): array
    {
        $query = Ticket::query()
            ->selectRaw('channel_id, classification, service_type, COUNT(*) as total')
            ->where('period', $period);

        self::applyStatusFilter($query, $status);

        $aggregates = $query
            ->groupBy('channel_id', 'classification', 'service_type')
            ->get();

        $counts = [];

        foreach ($aggregates as $aggregate) {
            $column = self::columnFor($aggregate->classification, $aggregate->service_type);

            if ($column === null) {
                continue;
            }

            $channelId = (int) $aggregate->channel_id;
            $counts[$channelId][$column] = ($counts[$channelId][$column] ?? 0) + (int) $aggregate->total;
        }

        return $counts;
    }

    /**
     * Hitung jumlah tiket yang PERNAH kedaluwarsa (dari `ticket_sla_breaches`)
     * per kanal pada satu periode. Satu tiket dihitung satu kali, walaupun sudah
     * dibalas kemudian atau mengalami beberapa pelanggaran.
     *
     * @return array<int, int>
     */
    public static function expiredCountsByChannel(string $period, string $status = 'all'): array
    {
        if (! Schema::hasTable('ticket_sla_breaches')) {
            return [];
        }

        $query = Ticket::query()
            ->selectRaw('channel_id, COUNT(*) as total')
            ->where('period', $period)
            ->whereExists(function ($sub): void {
                $sub->selectRaw('1')
                    ->from('ticket_sla_breaches')
                    ->whereColumn('ticket_sla_breaches.ticket_id', 'tickets.id');
            });

        self::applyStatusFilter($query, $status);

        return $query
            ->groupBy('channel_id')
            ->pluck('total', 'channel_id')
            ->map(fn ($v): int => (int) $v)
            ->all();
    }

    /**
     * Hitung jumlah tiket yang PERNAH kedaluwarsa (dari `ticket_sla_breaches`)
     * per kanal pada beberapa periode sekaligus. Satu tiket dihitung satu kali.
     *
     * @param  list<string>  $periods
     * @return array<int, int>
     */
    public static function expiredCountsByChannelForPeriods(array $periods, string $status = 'all'): array
    {
        if ($periods === [] || ! Schema::hasTable('ticket_sla_breaches')) {
            return [];
        }

        $query = Ticket::query()
            ->selectRaw('channel_id, COUNT(*) as total')
            ->whereIn('period', $periods)
            ->whereExists(function ($sub): void {
                $sub->selectRaw('1')
                    ->from('ticket_sla_breaches')
                    ->whereColumn('ticket_sla_breaches.ticket_id', 'tickets.id');
            });

        self::applyStatusFilter($query, $status);

        return $query
            ->groupBy('channel_id')
            ->pluck('total', 'channel_id')
            ->map(fn ($v): int => (int) $v)
            ->all();
    }

    /**
     * Total tiket yang PERNAH kedaluwarsa pada daftar periode (satu tiket dihitung sekali).
     *
     * @param  list<string>  $periods
     */
    public static function expiredTotalForPeriods(array $periods, string $status = 'all'): int
    {
        if ($periods === [] || ! Schema::hasTable('ticket_sla_breaches')) {
            return 0;
        }

        $query = Ticket::query()
            ->whereIn('period', $periods)
            ->whereExists(function ($sub): void {
                $sub->selectRaw('1')
                    ->from('ticket_sla_breaches')
                    ->whereColumn('ticket_sla_breaches.ticket_id', 'tickets.id');
            });

        self::applyStatusFilter($query, $status);

        return (int) $query->count();
    }

    /**
     * Agregasi tiket per kanal, per periode, per kolom klasifikasi.
     *
     * Dipakai rekap lintas bulan (semesteran) yang butuh sebaran tiap bulan.
     *
     * @param  list<string>  $periods
     * @param  string  $status  all|proses|selesai
     * @return array<int, array<string, array<string, int>>>
     */
    public static function countsByChannelPerPeriod(array $periods, string $status = 'all'): array
    {
        $query = Ticket::query()
            ->selectRaw('channel_id, period, classification, service_type, COUNT(*) as total')
            ->whereIn('period', $periods);

        self::applyStatusFilter($query, $status);

        $aggregates = $query
            ->groupBy('channel_id', 'period', 'classification', 'service_type')
            ->get();

        $counts = [];

        foreach ($aggregates as $aggregate) {
            $column = self::columnFor($aggregate->classification, $aggregate->service_type);

            if ($column === null) {
                continue;
            }

            $channelId = (int) $aggregate->channel_id;
            $period = (string) $aggregate->period;

            $counts[$channelId][$period][$column] = ($counts[$channelId][$period][$column] ?? 0) + (int) $aggregate->total;
        }

        return $counts;
    }

    /**
     * Susun baris kanal (induk + anak) dari hasil agregasi.
     *
     * @param  array<string, mixed>  $counts
     * @return array{rows: list<array<string, mixed>>, totals: array<string, int>}
     */
    public static function rowsFor(array $counts): array
    {
        $rows = Channel::with('children')
            ->whereNull('parent_id')
            ->orderBy('sort_order')
            ->get()
            ->map(function (Channel $channel) use ($counts): array {
                $row = self::rowFor($channel, true, $counts);

                $row['children'] = $channel->children
                    ->map(fn (Channel $child): array => self::rowFor($child, false, $counts))
                    ->all();

                return $row;
            })
            ->all();

        $totals = array_fill_keys(self::COLUMNS, 0);
        $totals['jumlah'] = 0;

        foreach ($rows as $row) {
            self::accumulate($totals, $row);

            foreach ($row['children'] as $child) {
                self::accumulate($totals, $child);
            }
        }

        return ['rows' => $rows, 'totals' => $totals];
    }

    /**
     * Daftar periode (Y-m) yang memiliki tiket, terbaru lebih dahulu.
     *
     * @return list<string>
     */
    public static function ticketPeriods(): array
    {
        return Ticket::query()
            ->distinct()
            ->orderByDesc('period')
            ->pluck('period')
            ->all();
    }

    /**
     * Format periode (Y-m) ke locale Indonesia.
     */
    public static function formatPeriod(string $period, string $format): string
    {
        return Carbon::createFromFormat('Y-m', $period)
            ->locale('id')
            ->translatedFormat($format);
    }

    /**
     * Blok penanda tangan dari tabel settings (tanggal memakai tanggal cetak).
     *
     * @return array<string, string|null>
     */
    public static function signatory(): array
    {
        return [
            'kota' => Setting::get('kota_penanda_tangan', 'Pekanbaru'),
            'jabatan' => Setting::get('jabatan_penanda_tangan', 'KETUA TIM PENGADUAN'),
            'nama' => Setting::get('nama_penanda_tangan'),
            'tanggal' => now()->locale('id')->translatedFormat('j F Y'),
        ];
    }

    /**
     * @param  array<int, array<string, int>>  $counts
     * @return array<string, mixed>
     */
    private static function rowFor(Channel $channel, bool $isParent, array $counts): array
    {
        $channelCounts = $counts[$channel->id] ?? [];

        $row = [
            'channel_id' => $channel->id,
            'channel' => $channel->name,
            'isParent' => $isParent,
            'children' => [],
        ];

        $jumlah = 0;

        foreach (self::COLUMNS as $column) {
            $value = $channelCounts[$column] ?? 0;
            $row[$column] = $value;
            $jumlah += $value;
        }

        $row['jumlah'] = $jumlah;

        return $row;
    }

    /**
     * @param  array<string, array<string, int>>  $perPeriod
     * @return array<string, int>
     */
    private static function summaryPerPeriod(array $perPeriod): array
    {
        $summary = [];

        foreach ($perPeriod as $period => $counts) {
            $summary[$period] = self::sumColumns(is_array($counts) ? $counts : []);
        }

        return $summary;
    }

    /**
     * @param  array<string, int>  $totals
     * @param  array<string, mixed>  $row
     */
    private static function accumulate(array &$totals, array $row): void
    {
        foreach (self::COLUMNS as $column) {
            $totals[$column] += $row[$column];
        }

        $totals['jumlah'] += $row['jumlah'];
    }
}
