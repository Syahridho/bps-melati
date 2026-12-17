export interface RekapRow {
    channel: string;
    isParent: boolean;
    pengaduan_pst: number;
    pengaduan_lainnya: number;
    aspirasi: number;
    permintaan_informasi: number;
    jumlah: number;
    kedaluwarsa?: number;
    children: RekapRow[];
}

export type RekapTotals = Omit<RekapRow, 'channel' | 'isParent' | 'children'>;

export type RekapColumnKey = keyof RekapTotals;

export interface RekapTableColumn {
    key: RekapColumnKey;
    label: string;
}

export interface PeriodOption {
    value: string;
    label: string;
    disabled?: boolean;
}

/** Urutan kolom klasifikasi harus sama dengan RekapReport::COLUMNS di backend. */
export type RekapMatrixColumnKey = 'pengaduan_pst' | 'pengaduan_lainnya' | 'aspirasi' | 'permintaan_informasi';

/** Jumlah per kolom klasifikasi untuk satu periode (bulan/semester/tahun). */
export type RekapPeriodCounts = Record<RekapMatrixColumnKey, number>;

export interface RekapMatrixRow {
    channel: string;
    /** period key -> breakdown 4 kolom klasifikasi */
    perPeriod: Record<string, RekapPeriodCounts>;
    jumlah: number;
    kedaluwarsa?: number;
    children: RekapMatrixRow[];
}

export interface RekapMatrixTotals {
    jumlah: number;
    kedaluwarsa?: number;
    /** period key -> breakdown 4 kolom klasifikasi */
    [period: string]: RekapPeriodCounts | number | undefined;
}

export interface RekapMatrixPeriodColumn {
    key: string;
    label: string;
}

/**
 * Mode tampilan tabel rekap: `detail` (PST/Lain/Asp/Inf per bulan) atau
 * `ringkas` (satu kolom berisi jumlah keempatnya per bulan).
 */
export type RekapViewMode = 'detail' | 'ringkas';

export interface MonthlyRecapProps {
    rows: RekapRow[];
    totals: RekapTotals;
    year: string;
    month: string;
    status?: string;
    kedaluwarsa?: string;
    showExpired?: boolean;
    years: PeriodOption[];
    months: PeriodOption[];
    periodLabel: string;
}

export interface PeriodicRecapProps {
    rows: RekapMatrixRow[];
    totals: RekapMatrixTotals;
    months: RekapMatrixPeriodColumn[];
    year: string;
    selectedMonths: string[];
    years: PeriodOption[];
    monthOptions: PeriodOption[];
    periodeLabel: string;
    tampilan: RekapViewMode;
    status?: string;
    kedaluwarsa?: string;
    showExpired?: boolean;
    chat?: string;
    chat_limit?: string;
    chat_limit_max?: number;
    chat_warning_threshold?: number;
}
