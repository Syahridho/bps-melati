import { PaginatedData } from '@/components/molecules/pagination';
import { type AssignableOperator, type AssignmentLogItem } from '@/types/incoming-reports';
import { FormEvent } from 'react';
import { SharedData } from '.';

export type ClassificationType = 'pengaduan' | 'aspirasi' | 'permintaan_informasi';
export type StatusType = 'baru' | 'dibuka_kembali' | 'respon_awal' | 'respon_substantif' | 'selesai';
export type FilterTab =
    | 'semua'
    | 'pengaduan'
    | 'aspirasi'
    | 'permintaan'
    | 'respon_awal'
    | 'respon_substantif'
    | 'berkadar_pengawasan'
    | 'ditandai'
    | 'kedaluwarsa'
    | 'selesai';
export type ResponseType = 'respon_awal' | 'respon_substantif';

export interface TicketItem {
    id: number;
    ticket_number: string;
    classification: ClassificationType;
    title?: string | null;
    service_type: string | null;
    satuan_tugas: string | null;
    reporter_name: string | null;
    reporter_email: string | null;
    reporter_wa: string | null;
    content: string;
    status: StatusType;
    is_pengawasan?: boolean;
    closed_reason?: 'reporter' | 'staff' | 'auto_close' | null;
    is_expired?: boolean;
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
    is_read?: boolean;
    source_app: string;
    channel: string;
    created_at: string;
    title_original?: string | null;
    content_original?: string | null;
    has_profanity?: boolean;
}

export interface ChannelChild {
    id: number;
    name: string;
    slug?: string;
    color?: string | null;
}

export interface ChannelGroup {
    id: number;
    name: string;
    slug?: string;
    color?: string | null;
    children: ChannelChild[];
}

/**
 * Bentuk data form "Tambah Data Baru" (App\StoreTicketRequest).
 * Dipakai bersama oleh add-ticket-dialog dan form block-nya agar tidak ada `any`.
 */
export interface AddTicketFormData {
    classification: ClassificationType | '';
    channel_id: string;
    reporter_name: string;
    reporter_email: string;
    reporter_wa: string;
    title: string;
    content: string;
    service_type: string;
    tanggal_kejadian: string;
    satuan_tugas: string;
    response_type: ResponseType;
    response_message: string;
    attachments: File[];
    response_attachments: File[];
}

export type SetTicketFormField = <K extends keyof AddTicketFormData>(field: K, value: AddTicketFormData[K]) => void;

export interface InputDataAttachment {
    id: number;
    original_name: string;
    mime_type: string;
    size: number;
    url: string;
}

export interface InputDataResponseItem {
    id: number;
    type: ResponseType | string;
    message: string;
    message_original?: string | null;
    user_name: string;
    is_reporter?: boolean;
    is_system?: boolean;
    is_internal?: boolean;
    sent_at: string | null;
    created_at?: string;
    email_status?: 'pending' | 'sent' | 'failed' | 'bounced' | 'skipped' | null;
    email_sent_at?: string | null;
    email_failed_at?: string | null;
    email_error?: string | null;
    social_delivery?: {
        id: number;
        platform: 'instagram' | 'facebook' | 'youtube' | string;
        status: 'pending' | 'sent' | 'failed' | 'skipped' | string;
        platform_reply_id?: string | null;
        last_error_code?: string | null;
        last_error_message?: string | null;
        sent_at?: string | null;
        attempts?: number;
    } | null;
    attachments: InputDataAttachment[];
    has_profanity?: boolean;
}

export interface InputDataTicketDetail {
    id: number;
    ticket_number: string;
    period: string;
    sequence: number;
    classification: ClassificationType;
    title?: string | null;
    service_type: string | null;
    satuan_tugas: string | null;
    reporter_name: string | null;
    reporter_email: string | null;
    reporter_wa: string | null;
    content: string;
    status: StatusType;
    version: number;
    is_read: boolean;
    source_app: string;
    channel: string;
    external_permalink?: string | null;
    created_by_name: string | null;
    assigned_to?: number | null;
    assigned_to_name?: string | null;
    assigned_at?: string | null;
    assignment_mode?: 'free' | 'round_robin' | 'claim' | null;
    is_orphaned?: boolean;
    completed_at: string | null;
    closed_reason: 'reporter' | 'staff' | 'auto_close' | null;
    rating?: number | null;
    rating_source?: 'reporter' | 'auto' | null;
    rating_comment?: string | null;
    rating_comment_original?: string | null;
    rated_at?: string | null;
    is_pengawasan?: boolean;
    is_expired?: boolean;
    expired_at?: string | null;
    sla_waiting_for?: 'reporter' | 'operator' | null;
    sla_waiting_label?: string | null;
    sla_deadline_at?: string | null;
    sla_remaining_seconds?: number | null;
    sla_remaining_label?: string | null;
    pengawasan_at?: string | null;
    pengawasan_by_name?: string | null;
    is_flagged?: boolean;
    flagged_at?: string | null;
    flagged_by_name?: string | null;
    flag_note?: string | null;
    flag_note_original?: string | null;
    kadar_pengawasan_days?: number;
    classification_default_days?: number;
    auto_close_at: string | null;
    created_at: string;
    updated_at: string;
    title_original?: string | null;
    content_original?: string | null;
    has_profanity?: boolean;
    has_any_profanity?: boolean;
    attachments: InputDataAttachment[];
    responses: InputDataResponseItem[];
}

export interface InputDataReplyConflict {
    code: 'already_responded' | 'already_completed';
    message: string;
    responded_by?: string | null;
    responded_at?: string | null;
}

export interface InputDataShowProps {
    [key: string]: unknown;
    auth: {
        user: {
            id: number;
            name: string;
            email: string;
            role: 'admin' | 'operator' | 'operator_tim';
            avatar?: string;
        };
    };
    ticket: InputDataTicketDetail;
    can?: {
        edit: boolean;
        delete: boolean;
        reply?: boolean;
        reassign?: boolean;
        view_assignment_history?: boolean;
    };
    assignableOperators?: AssignableOperator[];
    assignmentLogs?: AssignmentLogItem[];
    activeAssignmentMode?: 'free' | 'round_robin' | 'claim';
    replyDelivery?: {
        mode: 'deliver' | 'internal' | 'disabled';
        on_duty_name: string | null;
    };
    from?: string;
    flash: {
        success?: string;
        conflict?: InputDataReplyConflict;
    };
}

export interface InputDataPageProps extends SharedData {
    tickets: PaginatedData<TicketItem>;
    channels: ChannelGroup[];
    filters: {
        search: string;
        filter: FilterTab;
        per_page: number;
        from: string | null;
        to: string | null;
        channels: number[];
    };
    counts: {
        semua: number;
        pengaduan: number;
        aspirasi: number;
        permintaan: number;
        respon_awal?: number;
        respon_substantif?: number;
        berkadar_pengawasan?: number;
        ditandai?: number;
        kedaluwarsa?: number;
        selesai?: number;
    };
    flash: {
        ticket_number?: string;
        success?: string;
    };
}

export interface InputDataAddTicketDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    channels: ChannelGroup[];
    routePrefix: string;
}

export interface InputDataDeleteTicketDialogProps {
    isDeleteOpen: boolean;
    setIsDeleteOpen: (open: boolean) => void;
    isDeleting: boolean;
    ticket: { ticket_number: string };
    handleDeleteSubmit: () => void;
}

export interface EditFormData {
    data: {
        title: string;
        reporter_name: string;
        reporter_email: string;
        reporter_wa: string;
        content: string;
    };
    setData: (field: string, value: string) => void;
    processing: boolean;
}

export interface InputDataUpdateTicketDialogProps {
    isEditOpen: boolean;
    setIsEditOpen: (open: boolean) => void;
    editForm: EditFormData;
    handleEditSubmit: (e: FormEvent) => void;
}
