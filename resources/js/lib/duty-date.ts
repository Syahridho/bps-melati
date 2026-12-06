/**
 * Utilitas tanggal untuk fitur Jadwal Operator.
 *
 * Semua tanggal dikirim sebagai string `YYYY-MM-DD` (tanggal kalender, tanpa
 * jam). Jangan memformat dengan `toISOString()`: di zona waktu WIB (UTC+7)
 * tengah malam lokal berubah menjadi hari sebelumnya di UTC, sehingga tombol
 * "Berikutnya" pada papan mingguan meminta hari Minggu dan server membulatkan
 * minggu kembali ke minggu berjalan. Fungsi di bawah selalu memakai komponen
 * tanggal lokal.
 */

export function parseIsoDate(value: string): Date {
    const [year, month, day] = value.split('-').map(Number);

    return new Date(year, month - 1, day);
}

export function toIsoDate(date: Date): string {
    const year = date.getFullYear();
    const month = String(date.getMonth() + 1).padStart(2, '0');
    const day = String(date.getDate()).padStart(2, '0');

    return `${year}-${month}-${day}`;
}

export function addDays(value: string, days: number): string {
    const date = parseIsoDate(value);
    date.setDate(date.getDate() + days);

    return toIsoDate(date);
}

export function addMonths(value: string, months: number): string {
    const date = parseIsoDate(value);

    return toIsoDate(new Date(date.getFullYear(), date.getMonth() + months, 1));
}

/** Awal bulan dari tanggal apa pun, contoh: 2026-12-06 → 2026-12-01. */
export function startOfMonth(value: string): string {
    const date = parseIsoDate(value);

    return toIsoDate(new Date(date.getFullYear(), date.getMonth(), 1));
}

export function monthKey(value: string): string {
    return value.slice(0, 7);
}

export function formatDate(value: string, options: Intl.DateTimeFormatOptions = {}): string {
    return parseIsoDate(value).toLocaleDateString('id-ID', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
        ...options,
    });
}

export function formatMonthLabel(value: string): string {
    return parseIsoDate(startOfMonth(value)).toLocaleDateString('id-ID', { month: 'long', year: 'numeric' });
}

/** Senin = 1 ... Minggu = 7, sama dengan ISO weekday di backend. */
export function isoWeekday(value: string): number {
    const day = parseIsoDate(value).getDay();

    return day === 0 ? 7 : day;
}

/**
 * Matriks 6 baris × 7 kolom (Senin–Minggu) untuk satu bulan, termasuk hari
 * dari bulan sebelum/sesudahnya supaya tinggi kalender tidak melompat.
 */
export function buildMonthMatrix(monthValue: string): string[][] {
    const first = parseIsoDate(startOfMonth(monthValue));
    const offset = isoWeekday(toIsoDate(first)) - 1;
    const start = addDays(toIsoDate(first), -offset);

    return Array.from({ length: 6 }, (_, week) =>
        Array.from({ length: 7 }, (_, day) => addDays(start, week * 7 + day)),
    );
}
