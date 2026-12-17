import { type ReplyChannelsInfo, type ReplyQuoteInfo, type TicketStatusHistoryItem } from '@/types/incoming-reports';

export type TicketClassification = 'pengaduan' | 'aspirasi' | 'permintaan_informasi';
export type TicketStatus = 'baru' | 'dibuka_kembali' | 'respon_awal' | 'respon_substantif' | 'selesai';

export interface TicketAttachmentItem {
    id: number;
    original_name: string;
    mime_type: string;
    size: number;
    url: string;
}

export interface SocialDeliveryInfo {
    id: number;
    platform: 'instagram' | 'facebook' | 'youtube' | string;
    status: 'pending' | 'sending' | 'sent' | 'failed' | 'skipped' | 'stuck' | string;
    reply_channel?: 'comment' | 'dm' | 'both' | string | null;
    platform_reply_id?: string | null;
    external_url?: string | null;
    last_error_code?: string | null;
    last_error_message?: string | null;
    sent_at?: string | null;
    queued_at?: string | null;
    last_attempt_at?: string | null;
    attempts?: number;
    tag_requested?: boolean;
    tag_mode?: 'real' | 'text_only' | 'none' | string | null;
    tag_error_code?: string | null;
    tag_error_message?: string | null;
    dm_status?: 'pending' | 'sending' | 'sent' | 'failed' | 'skipped' | null;
    dm_message_id?: string | null;
    dm_error_code?: string | null;
    dm_error_subcode?: string | null;
    dm_error_message?: string | null;
    dm_sent_at?: string | null;
}

export interface DeliveredResponseInfo {
    id: number;
    status: 'pending' | 'sending' | 'sent' | 'failed' | 'skipped' | 'stuck' | string | null;
    platform?: string | null;
    sent_at?: string | null;
    error?: string | null;
}

export interface TicketResponseEntry {
    id: number;
    ticket_id?: number;
    is_other_ticket?: boolean;
    target_username?: string | null;
    reply_target_username?: string | null;
    target_ticket_number?: string | null;
    target_ticket_url?: string | null;
    type: string;
    message: string;
    message_original?: string | null;
    user_name: string;
    is_reporter?: boolean;
    is_other_party?: boolean;
    ig_username?: string | null;
    ig_comment_id?: string | null;
    dm_already_sent?: boolean;
    is_system?: boolean;
    is_internal?: boolean;
    source?: string | null;
    channel_type?: string | null;
    is_echo?: boolean;
    reply_channels?: ReplyChannelsInfo | null;
    is_from_ig_direct?: boolean;
    ig_deleted_at?: string | null;
    source_response_id?: number | null;
    resent_via_comment?: boolean;
    reply_to_id?: number | null;
    reply_to_ticket_id?: number | null;
    reply_to?: ReplyQuoteInfo | null;
    source_flagged?: boolean;
    delivered_at?: string | null;
    delivered_by?: string | null;
    delivered_response?: DeliveredResponseInfo | null;
    sent_at: string | null;
    created_at?: string;
    email_status?: 'pending' | 'sent' | 'failed' | 'bounced' | 'skipped' | null;
    email_sent_at?: string | null;
    email_failed_at?: string | null;
    email_error?: string | null;
    delivery_state?: 'pending' | 'sent';
    social_delivery?: SocialDeliveryInfo | null;
    attachments: TicketAttachmentItem[];
    has_profanity?: boolean;
}

export interface TicketDetailData {
    id: number;
    ticket_number: string;
    period?: string;
    sequence?: number;
    classification: TicketClassification;
    title?: string | null;
    service_type?: string | null;
    satuan_tugas?: string | null;
    reporter_name?: string | null;
    reporter_email?: string | null;
    reporter_wa?: string | null;
    content?: string | null;
    status: TicketStatus;
    version?: number;
    is_read?: boolean;
    source_app?: string;
    channel_type?: 'comment' | 'dm' | string | null;
    last_inbound_dm_at?: string | null;
    dm_window_expires_at?: string | null;
    creation_reason?: string | null;
    parent_ticket?: {
        id: number;
        ticket_number: string;
        status: string;
        url: string;
    } | null;
    child_tickets?: Array<{
        id: number;
        ticket_number: string;
        status: string;
        url: string;
    }>;
    channel?: string;
    external_permalink?: string | null;
    created_by_name?: string | null;
    assigned_to?: number | null;
    assigned_to_name?: string | null;
    assigned_at?: string | null;
    assignment_mode?: 'free' | 'claim' | 'round_robin';
    is_orphaned?: boolean;
    completed_at?: string | null;
    first_completed_at?: string | null;
    last_reopened_at?: string | null;
    reopen_count?: number;
    has_been_completed?: boolean;
    status_histories?: TicketStatusHistoryItem[];
    closed_reason?: string | null;
    is_expired?: boolean;
    expired_at?: string | null;
    sla_waiting_for?: 'reporter' | 'operator' | null;
    sla_waiting_label?: string | null;
    sla_deadline_at?: string | null;
    sla_remaining_seconds?: number | null;
    sla_remaining_label?: string | null;
    rating?: number | null;
    rating_source?: 'reporter' | 'auto' | null;
    rating_comment?: string | null;
    rating_comment_original?: string | null;
    rated_at?: string | null;
    is_pengawasan?: boolean;
    pengawasan_at?: string | null;
    pengawasan_by_name?: string | null;
    is_flagged?: boolean;
    flagged_at?: string | null;
    flagged_by_name?: string | null;
    flag_note?: string | null;
    flag_note_original?: string | null;
    kadar_pengawasan_days?: number;
    classification_default_days?: number;
    auto_close_at?: string | null;
    created_at: string;
    updated_at?: string;
    title_original?: string | null;
    content_original?: string | null;
    has_profanity?: boolean;
    has_any_profanity?: boolean;
    attachments: TicketAttachmentItem[];
    responses: TicketResponseEntry[];
}
