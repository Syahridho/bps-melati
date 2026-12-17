/** Tipe generik untuk satu item di daftar tiket (shared across all list pages). */
export interface TicketListEntry {
    id: number;
    ticket_number: string;
    /** Judul atau cuplikan konten. Sudah disiapkan oleh adapter. */
    display_title: string;
    content: string;
    classification: 'pengaduan' | 'aspirasi' | 'permintaan_informasi';
    status: 'baru' | 'dibuka_kembali' | 'respon_awal' | 'respon_substantif' | 'selesai';
    channel: string;
    channel_type?: string | null;
    has_dm_responses?: boolean;
    created_at: string;
    reporter_name: string | null;

    /** Navigasi saat baris diklik. */
    show_href: string;

    /** Bendera / tandai. */
    is_flagged?: boolean;
    flag_note?: string | null;
    flagged_by_name?: string | null;
    /** URL PATCH untuk toggle tandai. Null = fitur tidak aktif di halaman ini. */
    tandai_route: string | null;

    /** Titik biru "belum dibaca". Null = fitur tidak dipakai di halaman ini. */
    is_read?: boolean | null;

    /** Badge "Berkadar Pengawasan". */
    is_pengawasan?: boolean;

    /**
     * Badge realtime "dibalas oleh X".
     * Hanya Laporan Masuk yang mengisinya; halaman lain biarkan null.
     */
    recently_answered_by?: string | null;
    thread_ticket_count?: number;
    has_profanity?: boolean;

    /** PIC dan mode penanganan tiket (Laporan Masuk). */
    assigned_to_name?: string | null;
    assignment_mode?: 'free' | 'claim' | 'round_robin';
    show_assignment_mode_badge?: boolean;
    /** Server menghitung: mode aktif Claim, tanpa PIC, status terbuka. */
    can_claim?: boolean;

    /** Status kedaluwarsa & sisa waktu SLA. */
    closed_reason?: 'reporter' | 'staff' | 'auto_close' | null;
    is_expired?: boolean;
    has_ever_expired?: boolean;
    expired_at?: string | null;
    sla_waiting_for?: 'reporter' | 'operator' | null;
    sla_waiting_label?: string | null;
    sla_deadline_at?: string | null;
    sla_remaining_seconds?: number | null;
    sla_remaining_label?: string | null;
}
