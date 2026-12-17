import { type PaginatedData } from '@/components/molecules/pagination';
import { type SharedData } from '@/types';
import { type ChannelGroup } from '@/types/input-data';

export type Classification = 'pengaduan' | 'aspirasi' | 'permintaan_informasi';
export type Status = 'baru' | 'dibuka_kembali' | 'respon_awal' | 'respon_substantif' | 'selesai';
export type ResponseType = 'respon_awal' | 'respon_substantif' | 'balasan_pelapor';
export type RealtimeStatus = 'baru' | 'dibuka_kembali' | 'respon_awal' | 'respon_substantif' | 'selesai';
export type ClosedReason = 'reporter' | 'staff' | 'auto_close';
export type FilterTab =
    | 'semua'
    | 'belum_dibaca'
    | 'pengaduan'
    | 'aspirasi'
    | 'permintaan'
    | 'respon_awal'
    | 'respon_substantif'
    | 'berkadar_pengawasan'
    | 'ditandai'
    | 'internal_unsent'
    | 'kedaluwarsa'
    | 'tanpa_pic'
    | 'tanpa_pic_kosong';

export interface TicketStatusHistoryItem {
    id: number;
    from_status: string | null;
    to_status: string;
    reason: string;
    trigger_author: string | null;
    occurred_at: string | null;
}

export interface Attachment {
    id: number;
    original_name: string;
    mime_type: string;
    size: number;
    url: string;
}

export interface TicketResponseItem {
    id: number;
    ticket_id?: number;
    is_other_ticket?: boolean;
    target_username?: string | null;
    reply_target_username?: string | null;
    target_ticket_number?: string | null;
    target_ticket_url?: string | null;
    type: ResponseType | string;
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
    reply_to_id?: number | null;
    reply_to_ticket_id?: number | null;
    reply_to?: ReplyQuoteInfo | null;
    source_flagged?: boolean;
    delivered_at?: string | null;
    delivered_by?: string | null;
    delivered_response?: {
        id: number;
        status: 'pending' | 'sending' | 'sent' | 'failed' | 'skipped' | 'stuck' | string | null;
        platform?: string | null;
        sent_at?: string | null;
        error?: string | null;
    } | null;
    sent_at: string | null;
    created_at?: string;
    email_status?: 'pending' | 'sent' | 'failed' | 'bounced' | 'skipped' | null;
    email_sent_at?: string | null;
    email_failed_at?: string | null;
    email_error?: string | null;
    delivery_state?: 'pending' | 'sent';
    social_delivery?: {
        id: number;
        platform: 'instagram' | 'facebook' | 'youtube' | string;
        status: 'pending' | 'sending' | 'sent' | 'failed' | 'skipped' | 'stuck' | string;
        reply_channel?: 'comment' | 'dm' | 'both' | string | null;
        platform_reply_id?: string | null;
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
    } | null;
    attachments: Attachment[];
    has_profanity?: boolean;
}

/** Anggota presence channel (routes/channels.php -> ticket.{id}). */
export interface PresenceMember {
    id: number;
    name: string;
    role: 'admin' | 'operator' | 'operator_tim';
}

/** Client event (whisper) "sedang mengetik balasan". */
export interface TypingSignal {
    user_id: number;
    name: string;
    at: number;
}

/** Payload `.ticket.updated` (App\Events\TicketUpdated). */
export interface TicketUpdatedEvent {
    ticket_id: number;
    ticket_number: string;
    status: RealtimeStatus;
    version: number;
    actor_id: number | null;
    completed_at?: string | null;
    rating?: number | null;
    rating_comment?: string | null;
    rated_at?: string | null;
    response?: TicketResponseItem;
    assigned_to?: number | null;
    assigned_to_name?: string | null;
    assignment_mode?: 'free' | 'claim' | 'round_robin';
}

/**
 * Payload `.ticket.response.created` (App\Events\TicketResponseCreated).
 */
export interface TicketResponseCreatedEvent extends Omit<TicketUpdatedEvent, 'response'> {
    response: TicketResponseItem & { user_role?: 'admin' | 'operator' };
}

/** Bentuk gabungan yang diterima listener di presence channel. */
export type TicketBroadcastEvent = TicketResponseCreatedEvent | TicketUpdatedEvent;

/**
 * Payload `.ticket.reply.from.reporter` (App\Events\TicketReplyFromReporter).
 *
 * Dikirim ke kanal privat per pengguna, bukan presence channel tiket, agar
 * toast muncul di halaman dashboard mana pun.
 */
export interface ReporterReplyEvent {
    ticket_id: number;
    ticket_number: string;
    reply_id: number;
    reporter_name: string;
    excerpt: string;
    has_attachment: boolean;
    created_at: string;
    is_input_data: boolean;
    url: string;
}

/** Payload `.inbox.updated` (App\Events\InboxUpdated). */
export interface InboxUpdatedEvent {
    ticket_id: number;
    ticket_number: string;
    status: RealtimeStatus;
    version: number;
    is_read: boolean;
    actor_id: number | null;
    actor_name: string | null;
}

/** Payload `.inbox.changed` (App\Events\InboxChanged). */
export interface InboxChangedEvent {
    reason: 'created' | 'read' | 'replied' | 'status_changed' | 'completed' | 'auto_closed';
    ticket_ids: number[];
    closed_count: number;
}

/** Banner konflik yang dikirim server lewat flash saat balasan ditolak (409). */
export interface ReplyConflict {
    code: 'already_responded' | 'already_completed' | 'duplicate_social_reply';
    message: string;
    responded_by?: string | null;
    responded_at?: string | null;
}

export interface InboxTicketItem {
    id: number;
    ticket_number: string;
    classification: Classification;
    title?: string | null;
    reporter_name: string | null;
    reporter_email: string | null;
    reporter_wa: string | null;
    content: string;
    status: Status;
    has_been_completed?: boolean;
    reopen_count?: number;
    last_reopened_at?: string | null;
    is_pengawasan?: boolean;
    is_flagged?: boolean;
    flagged_at?: string | null;
    flagged_by_name?: string | null;
    flag_note?: string | null;
    flag_note_original?: string | null;
    version: number;
    is_read: boolean;
    source_app: string;
    channel_type?: 'comment' | 'dm' | string | null;
    has_dm_responses?: boolean;
    channel: string;
    thread_ticket_count?: number;
    created_at: string;
    last_responded_by: string | null;
    assigned_to?: number | null;
    assigned_to_name?: string | null;
    assignment_mode?: 'free' | 'claim' | 'round_robin';
    can_claim?: boolean;
    closed_reason?: ClosedReason | null;
    is_expired?: boolean;
    expired_at?: string | null;
    sla_waiting_for?: 'reporter' | 'operator' | null;
    sla_waiting_label?: string | null;
    sla_deadline_at?: string | null;
    sla_remaining_seconds?: number | null;
    sla_remaining_label?: string | null;
    title_original?: string | null;
    content_original?: string | null;
    has_profanity?: boolean;
}

export interface IncomingReportsProps extends SharedData {
    tickets: PaginatedData<InboxTicketItem>;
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
        belum_dibaca: number;
        pengaduan: number;
        aspirasi: number;
        permintaan: number;
        respon_awal: number;
        respon_substantif: number;
        berkadar_pengawasan: number;
        ditandai: number;
        internal_unsent?: number;
        kedaluwarsa?: number;
        tanpa_pic: number;
        tanpa_pic_kosong: number;
    };
    inbox_open_count: number;
    activeAssignmentMode: 'free' | 'claim' | 'round_robin';
}

export interface TicketDetail {
    id: number;
    ticket_number: string;
    period: string;
    sequence: number;
    classification: Classification;
    title?: string | null;
    service_type: string | null;
    satuan_tugas: string | null;
    reporter_name: string | null;
    reporter_email: string | null;
    reporter_wa: string | null;
    content: string;
    status: Status;
    version: number;
    is_read: boolean;
    source_app: string;
    channel_type?: 'comment' | 'dm' | string | null;
    has_dm_responses?: boolean;
    channel: string;
    created_by_name: string | null;
    assigned_to?: number | null;
    assigned_to_name?: string | null;
    assigned_at?: string | null;
    assignment_mode?: 'free' | 'claim' | 'round_robin';
    is_orphaned?: boolean;
    completed_at: string | null;
    first_completed_at?: string | null;
    last_reopened_at?: string | null;
    reopen_count?: number;
    has_been_completed?: boolean;
    status_histories?: TicketStatusHistoryItem[];
    closed_reason: ClosedReason | null;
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
    auto_close_at: string | null;
    created_at: string;
    updated_at: string;
    title_original?: string | null;
    content_original?: string | null;
    has_profanity?: boolean;
    has_any_profanity?: boolean;
    attachments: Attachment[];
    responses: TicketResponseItem[];
}

export interface AssignmentLogItem {
    id: number;
    action: string;
    action_label: string;
    from_user_name: string | null;
    to_user_name: string | null;
    performed_by_name: string | null;
    note: string | null;
    created_at: string | null;
}

export interface AssignableOperator {
    id: number;
    name: string;
}

export type ReplyDeliveryMode = 'deliver' | 'internal' | 'disabled';

export interface ReplyDeliveryInfo {
    mode: ReplyDeliveryMode;
    on_duty_name: string | null;
    reason?: string | null;
}

export interface ReplyQuoteInfo {
    kind: 'ticket' | 'response';
    id: number;
    author_name: string;
    excerpt: string;
    anchor_id: string;
}

export interface InstagramThreadBubble {
    id: number;
    ticket_number: string;
    comment_id: string | null;
    parent_id: string | null;
    username: string | null;
    content: string;
    created_at: string | null;
    is_own: boolean;
    is_current: boolean;
    is_current_reporter?: boolean;
    is_other_party?: boolean;
    target_username?: string | null;
    target_ticket_number?: string | null;
    target_ticket_url?: string | null;
    ig_deleted_at?: string | null;
    reply_to?: ReplyQuoteInfo | null;
}

export interface RelatedThreadTicket {
    id: number;
    ticket_number: string;
    reporter_name: string | null;
    username: string | null;
    status: string;
    url: string;
}

export interface InstagramThread {
    media_id: string | null;
    own_username: string | null;
    max_extra_tags: number;
    bubbles: InstagramThreadBubble[];
    related_tickets?: RelatedThreadTicket[];
    last_official_reply?: {
        author: string;
        message_excerpt: string;
        sent_at: string | null;
    } | null;
}

export interface ReplyChannelsInfo {
    default_channel: 'comment' | 'dm' | 'both';
    target_type: 'comment' | 'dm';
    is_development_mode: boolean;
    target_username: string | null;
    comment: {
        available: boolean;
        reason: string | null;
        via: string | null;
    };
    dm: {
        available: boolean;
        reason: string | null;
        info: string | null;
        warnings?: string[];
        via: 'private_reply' | 'send_api' | null;
        remaining_label: string | null;
        expires_at: string | null;
        target_igsid: string | null;
        target_external_id: string | null;
    };
    both: {
        available: boolean;
        reason: string | null;
        via: string | null;
    };
}

export interface PrivateReplyEligibilityInfo {
    supported: boolean;
    eligible: boolean;
    expired: boolean;
    already_sent: boolean;
    permission_ok: boolean;
    is_development_mode: boolean;
    remaining_days: number | null;
    remaining_label: string | null;
    expires_at: string | null;
    reason: string | null;
    target_external_id: string | null;
}

export interface ShowProps extends SharedData {
    ticket: TicketDetail;
    can?: {
        edit: boolean;
        delete: boolean;
        reply?: boolean;
        claim?: boolean;
        reassign?: boolean;
        view_assignment_history?: boolean;
        filter_delivery?: boolean;
    };
    assignableOperators?: AssignableOperator[];
    assignmentLogs?: AssignmentLogItem[];
    activeAssignmentMode?: 'free' | 'claim' | 'round_robin';
    can_deliver?: boolean;
    can_claim?: boolean;
    claimed_by?: string | null;
    claim_block_reason?: string | null;
    replyDelivery?: ReplyDeliveryInfo;
    privateReply?: PrivateReplyEligibilityInfo;
    replyChannels?: ReplyChannelsInfo | null;
    youtubeConnected?: boolean | null;
    instagramThread?: InstagramThread | null;
    from?: 'input-data' | 'incoming-reports' | 'my-reports';
    flash: {
        success?: string;
        error?: string;
        conflict?: ReplyConflict;
    };
}
