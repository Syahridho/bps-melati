import { type PaginatedData } from '@/components/molecules/pagination';
import { type SharedData } from '@/types';
import { type ChannelGroup } from '@/types/welcome';

export type Classification = 'pengaduan' | 'aspirasi' | 'permintaan_informasi';
export type Status = 'respon_awal' | 'respon_substantif' | 'selesai';
export type FilterTab = 'semua' | 'pengaduan' | 'aspirasi' | 'permintaan' | 'berkadar_pengawasan' | 'ditandai' | 'kedaluwarsa';
export type ClosedReason = 'reporter' | 'staff' | 'auto_close';

export interface Attachment {
    id: number;
    original_name: string;
    mime_type: string;
    size: number;
    url: string;
}

export interface TicketResponseItem {
    id: number;
    type: 'respon_awal' | 'respon_substantif';
    message: string;
    message_original?: string | null;
    user_name: string;
    sent_at: string | null;
    created_at: string;
    attachments: Attachment[];
    has_profanity?: boolean;
}

export interface TicketItem {
    id: number;
    ticket_number: string;
    classification: Classification;
    title?: string | null;
    reporter_name: string | null;
    reporter_email: string | null;
    reporter_wa: string | null;
    content: string;
    status: Status;
    is_pengawasan?: boolean;
    closed_reason?: ClosedReason | null;
    is_expired?: boolean;
    has_ever_expired?: boolean;
    expired_at?: string | null;
    sla_waiting_for?: 'reporter' | 'operator' | null;
    sla_waiting_label?: string | null;
    sla_deadline_at?: string | null;
    sla_remaining_seconds?: number | null;
    sla_remaining_label?: string | null;
    is_flagged?: boolean;
    flagged_at?: string | null;
    flagged_by_name?: string | null;
    flag_note?: string | null;
    flag_note_original?: string | null;
    source_app: string;
    channel: string;
    completed_at: string | null;
    created_at: string;
    updated_at: string;
    rating?: number | null;
    rating_comment?: string | null;
    rated_at?: string | null;
    title_original?: string | null;
    content_original?: string | null;
    has_profanity?: boolean;
}

export interface CompletedReportsProps extends SharedData {
    tickets: PaginatedData<TicketItem>;
    filters: {
        search: string;
        filter: FilterTab;
        per_page: number;
        from: string | null;
        to: string | null;
        channels?: number[];
    };
    channels?: ChannelGroup[];
    counts: {
        semua: number;
        pengaduan: number;
        aspirasi: number;
        permintaan: number;
        berkadar_pengawasan: number;
        ditandai: number;
        kedaluwarsa?: number;
    };
}

export interface ShowProps extends SharedData {
    ticket: TicketItem & {
        period: string;
        sequence: number;
        service_type: string | null;
        satuan_tugas: string | null;
        version: number;
        is_read: boolean;
        created_by_name: string | null;
        closed_reason: ClosedReason | null;
        auto_close_at: string | null;
        rating: number | null;
        rating_source?: 'reporter' | 'auto' | null;
        rating_comment: string | null;
        rating_comment_original?: string | null;
        has_any_profanity?: boolean;
        rated_at: string | null;
        attachments: Attachment[];
        responses: TicketResponseItem[];
    };
}
