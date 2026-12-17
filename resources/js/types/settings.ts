import { type SharedData } from '@/types';
import { FormEvent } from 'react';

export interface SettingValues {
    nama_penanda_tangan: string;
    jabatan_penanda_tangan: string;
    kota_penanda_tangan: string;
    auto_close_pengaduan_days: string;
    auto_close_aspirasi_days: string;
    auto_close_permintaan_informasi_days: string;
    kadar_pengawasan_hari: string;
    rating_enabled?: boolean;
}

export interface AutoCloseSettingValues {
    [key: string]: string;
    auto_close_pengaduan_days: string;
    auto_close_aspirasi_days: string;
    auto_close_permintaan_informasi_days: string;
    kadar_pengawasan_hari: string;
}

export interface ReportSignatureSettingValues {
    [key: string]: string;
    nama_penanda_tangan: string;
    jabatan_penanda_tangan: string;
    kota_penanda_tangan: string;
}

export type AssignmentModeValue = 'free' | 'claim' | 'round_robin';

export interface AssignmentModeOption {
    value: AssignmentModeValue;
    label: string;
    description: string;
}

export interface AssignmentModePending {
    mode: AssignmentModeValue;
    label: string;
    scheduled_at: string | null;
}

export interface AssignmentModeHistoryItem {
    id: number;
    old_label: string | null;
    new_label: string | null;
    changed_by_name: string | null;
    scheduled_at: string | null;
    applied_at: string | null;
    cancelled_at: string | null;
    status: 'applied' | 'cancelled' | 'scheduled';
}

export interface AssignmentModeSettings {
    current: AssignmentModeValue;
    current_label: string;
    options: AssignmentModeOption[];
    pending: AssignmentModePending | null;
    history: AssignmentModeHistoryItem[];
}

export interface SettingPageProps extends SharedData {
    settings: SettingValues;
    assignmentMode: AssignmentModeSettings;
    ratingEnabled?: boolean;
    flash: {
        success?: string;
    };
}

export type RedistributionState = 'idle' | 'queued' | 'running' | 'completed' | 'failed';

export interface RedistributionOperator {
    id: number;
    name: string;
    is_active: boolean;
    is_available: boolean;
}

export interface RedistributionOperatorResult {
    id: number;
    name: string;
    count: number;
}

export interface RedistributionProgress {
    state: RedistributionState;
    total: number | null;
    processed: number;
    assigned: number;
    per_operator: RedistributionOperatorResult[];
    started_at: string | null;
    finished_at: string | null;
    message: string | null;
    unassigned_count?: number;
}

export interface RedistributionSettings {
    unassigned_count: number;
    operators: RedistributionOperator[];
    progress: RedistributionProgress | null;
}

export interface AssignmentSettingPageProps extends SharedData {
    assignmentMode: AssignmentModeSettings;
    redistribution: RedistributionSettings;
}

export interface AutoCloseSettingPageProps extends SharedData {
    settings: AutoCloseSettingValues;
    flash?: {
        success?: string;
    };
}

export interface ReportSignatureSettingPageProps extends SharedData {
    settings: ReportSignatureSettingValues;
    flash?: {
        success?: string;
    };
}

export interface RatingSettingPageProps extends SharedData {
    ratingEnabled: boolean;
    flash?: {
        success?: string;
    };
}

export interface NotificationSettingsPageProps extends SharedData {
    dashboardLiveEnabled: boolean;
    canManageGlobal: boolean;
    ratingEnabled?: boolean;
    rating_enabled?: boolean;
}

export type SetSettingField = <K extends keyof SettingValues>(field: K, value: SettingValues[K]) => void;

// Impor Komentar Media Sosial
export type SocialPlatform = 'youtube' | 'facebook' | 'instagram' | 'instagram_dm' | 'facebook_dm';
export type SocialImportState = 'idle' | 'queued' | 'running' | 'success' | 'completed' | 'failed' | 'cancelled';
export type SocialImportPreset = 'latest' | '7d' | '30d' | '90d' | '6m' | '1y' | 'custom';

export interface ClassificationDistributionSummary {
    has_data: boolean;
    fetched: number;
    classified_total: number;
    counts: {
        pengaduan: number;
        aspirasi: number;
        permintaan_informasi: number;
        thread_replies: number;
        skipped: number;
    };
    percentages_of_fetched: {
        pengaduan: number | null;
        aspirasi: number | null;
        permintaan_informasi: number | null;
        thread_replies: number | null;
        skipped: number | null;
    };
    percentages_of_classified: {
        pengaduan: number | null;
        aspirasi: number | null;
        permintaan_informasi: number | null;
    };
}

export interface SocialImportAggregateSummary {
    period: 'today' | '7d' | '30d' | 'all' | string;
    platform: 'all' | SocialPlatform | string;
    source: 'all' | 'manual' | 'schedule' | string;
    runs_count: number;
    fetched: number;
    created: number;
    appended?: number;
    reopened?: number;
    echo?: number;
    skipped: number;
    summary: ClassificationDistributionSummary;
}

export interface SocialImportStatus {
    id?: number | null;
    platform: SocialPlatform;
    status: SocialImportState;
    is_backfill?: boolean;
    range_preset?: SocialImportPreset | string;
    since?: string | null;
    until?: string | null;
    media_total?: number;
    media_processed?: number;
    started_at: string | null;
    finished_at: string | null;
    fetched: number;
    created: number;
    appended?: number;
    reopened?: number;
    echo?: number;
    skipped: number;
    skipped_reasons: Record<string, number>;
    trigger_source?: 'manual' | 'schedule' | string;
    triggered_by_name?: string | null;
    classification_summary?: ClassificationDistributionSummary | null;
    error_message: string | null;
    can_cancel?: boolean;
    can_resume?: boolean;
}

export interface SocialImportHistoryItem {
    id: number;
    platform: SocialPlatform | string;
    status: SocialImportState;
    is_backfill: boolean;
    range_preset: string;
    since: string | null;
    until: string | null;
    fetched: number;
    created: number;
    appended?: number;
    reopened?: number;
    echo?: number;
    skipped: number;
    skipped_reasons?: Record<string, number>;
    media_total: number;
    media_processed: number;
    started_at: string | null;
    finished_at: string | null;
    trigger_source?: 'manual' | 'schedule' | string;
    triggered_by_name: string;
    classification_summary?: ClassificationDistributionSummary | null;
    error_message: string | null;
}

export interface PaginatedSocialImportHistory {
    data: SocialImportHistoryItem[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
}

export interface SocialBackfillConfig {
    max_range_days: number;
    default_max_comments: number;
    max_comments_limit: number;
}

export type SocialImportStatusMap = Record<SocialPlatform, SocialImportStatus>;

// API
export interface ApiSettingsProps {
    baseUrl: string;
    apiKeyHeaderName: string;
}

// Sumber Kanal

export interface ChannelChildItem {
    id: number;
    name: string;
    slug: string;
    color: string | null;
    effective_color?: string | null;
    parent_id: number | null;
    sort_order: number;
    is_active: boolean;
    tickets_count: number;
}

export interface ChannelItem {
    id: number;
    name: string;
    slug: string;
    color: string | null;
    effective_color?: string | null;
    parent_id: number | null;
    sort_order: number;
    is_active: boolean;
    tickets_count: number;
    children: ChannelChildItem[];
}

export interface ChannelParentOption {
    id: number;
    name: string;
    slug: string;
}

export interface ChannelFormData {
    name: string;
    parent_id: string;
    color: string;
    sort_order: string;
    is_active: boolean;
    [key: string]: string | boolean;
}

export interface SumberKanalPageProps extends SharedData {
    channels: ChannelItem[];
    parents: ChannelParentOption[];
    flash: {
        success?: string;
        error?: string;
    };
}

export interface ChannelFormDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    mode: 'create' | 'edit';
    data: ChannelFormData;
    setData: <K extends keyof ChannelFormData>(key: K, value: ChannelFormData[K]) => void;
    errors: Partial<Record<keyof ChannelFormData, string>>;
    processing: boolean;
    parents: ChannelParentOption[];
    editingId?: number | null;
    onSubmit: (e: FormEvent) => void;
}

export interface ChannelDeleteDialogProps {
    open: boolean;
    channel: ChannelItem | ChannelChildItem | null;
    onClose: () => void;
    onConfirm: () => void;
}

// Sensor
export interface CensoredWordItem {
    id: number;
    word: string;
    match_type: 'anywhere' | 'whole_word';
    is_active: boolean;
    created_at?: string | null;
    updated_at?: string | null;
}

export interface SensorsPageProps {
    words: CensoredWordItem[];
}

export interface SensorFormData {
    word: string;
    match_type: 'anywhere' | 'whole_word';
    is_active: boolean;
    [key: string]: string | boolean;
}

export interface SensorBulkFormDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
}

export interface SensorDeleteDialogProps {
    open: boolean;
    word: CensoredWordItem | null;
    onClose: () => void;
    onConfirm: () => void;
}

export interface MetaConnectionSummary {
    provider: string;
    configured: boolean;
    token_last_four: string | null;
    token_status: string;
    token_type: string | null;
    expires_at: string | null;
    never_expires: boolean;
    last_checked_at: string | null;
    last_error_code: string | null;
    last_error: string | null;
    scopes: string[];
    status: string;
    ig_user_id: string | null;
    ig_username: string | null;
    page_id?: string | null;
    checked: boolean;
    app_mode?: 'development' | 'live' | string;
    is_development_mode?: boolean;
    dm?: {
        facebook_messaging_granted: boolean;
        facebook_required_scope: string;
        instagram_messaging_granted: boolean;
        instagram_granted_scope: string | null;
        instagram_accepted_scopes: string[];
    } | null;
    app_credentials_warning?: string | null;
    facebook?: {
        ok: boolean;
        page_id: string | null;
        page_token_resolved: boolean;
        required_permissions: Array<{ scope: string; granted: boolean }>;
        missing_permissions: string[];
        message: string;
    } | null;
    instagram?: {
        ok: boolean;
        ig_user_id: string | null;
        ig_username: string | null;
        message: string;
    } | null;
}

export interface YouTubeConnectionSummary {
    provider: string;
    status: 'connected' | 'needs_reauth' | 'disconnected' | string;
    external_channel_id: string | null;
    channel_title: string | null;
    connected_at: string | null;
    connected_by_name: string | null;
    last_error: string | null;
    last_used_at: string | null;
    channel_mismatch: boolean;
    configured_channel_id: string | null;
    oauth_configured: boolean;
    app_testing: boolean;
}

export interface SensorFormDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    mode: 'create' | 'edit';
    data: SensorFormData;
    setData: <K extends keyof SensorFormData>(key: K, value: SensorFormData[K]) => void;
    errors: Partial<Record<keyof SensorFormData, string>>;
    processing: boolean;
    editingId?: number | null;
    onSubmit: (e: FormEvent) => void;
}
