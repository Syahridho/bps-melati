import { type SharedData } from '@/types';

export interface DutyOperator {
    id: number;
    name: string;
    avatar_url: string | null;
}

export interface DayHours {
    start: string;
    end: string;
}

export interface DayHoliday {
    id: number;
    name: string;
    type: string;
    type_label: string;
}

export interface DayLeaveRef {
    user_id: number;
    type: string;
    type_label: string;
}

export interface DutyScheduleEntry {
    id: number;
    status: 'active' | 'conflict' | string;
    status_label: string;
    note: string | null;
    operator: DutyOperator;
}

export interface DutyOverrideEntry {
    id: number;
    reason: string;
    original_operator: DutyOperator | null;
    replacement_operator: DutyOperator;
    created_at: string | null;
}

export interface DutyDay {
    date: string;
    weekday: string;
    is_work_day: boolean;
    is_weekend: boolean;
    is_today: boolean;
    is_locked?: boolean;
    can_emergency_override?: boolean;
    hours: DayHours | null;
    holiday: DayHoliday | null;
    schedule: DutyScheduleEntry | null;
    override?: DutyOverrideEntry | null;
    approved_leaves: DayLeaveRef[];
    pending_leaves: DayLeaveRef[];
    has_other_operator?: boolean;
}

export interface DutyWeek {
    week_start: string;
    week_end: string;
    week_label: string;
    is_current_week: boolean;
    days: DutyDay[];
}

export interface LeaveRequestItem {
    id: number;
    user_id?: number;
    operator_name?: string | null;
    type: string;
    type_label: string;
    start_date: string;
    end_date: string;
    days: number;
    work_days?: number;
    reason: string;
    has_attachment: boolean;
    attachment_url?: string | null;
    attachment_download_url?: string | null;
    attachment_name?: string | null;
    attachment_mime?: string | null;
    attachment_size?: number | null;
    attachment_missing?: boolean;
    status: 'pending' | 'approved' | 'rejected' | 'cancelled' | string;
    status_label: string;
    reviewer_name?: string | null;
    reviewed_at?: string | null;
    review_note?: string | null;
    created_at?: string | null;
}

export interface LeaveHistoryMeta {
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
}

export interface LeaveHistoryPage {
    data: LeaveRequestItem[];
    meta: LeaveHistoryMeta;
}

export interface HolidayItem {
    id: number;
    date: string;
    name: string;
    type: string;
    type_label: string;
}

export interface AuthLoginLogUserOption {
    id: number;
    name: string;
    role: string;
    role_label: string;
}

export interface AuthLoginLogRow {
    id: number;
    user_id: number | null;
    name: string;
    role: string | null;
    role_label: string;
    date_wib: string;
    login_time_wib: string;
    logged_in_at: string | null;
    logged_in_at_wib: string;
    logged_out_at: string | null;
    logout_display: string;
    logout_state: 'logged_out' | 'active' | 'expired' | 'none';
    is_on_duty: boolean | null;
    duty_status_label: string;
    late_minutes: number | null;
    is_late: boolean;
    lateness_label: string;
    ip_address: string;
    device: string;
    status: 'success' | 'failed';
    status_label: string;
    event: string;
    reason: string | null;
}

export interface LoginLogItem {
    id: number;
    user_id: number;
    operator_name?: string | null;
    logged_in_at: string | null;
    is_on_duty: boolean;
    late_minutes: number | null;
    ip_address?: string | null;
}

export interface TodayDuty {
    date: string;
    hours: DayHours | null;
    holiday: DayHoliday | null;
    status: string;
    status_label: string;
    operator: DutyOperator;
    login: {
        logged_in_at: string | null;
        late_minutes: number | null;
        is_on_duty: boolean;
    } | null;
}

export interface DutyScheduleFlash {
    success?: string;
    error?: string;
}

export interface DutyScheduleAdminProps extends SharedData {
    week: DutyWeek;
    weekQuery: string;
    operators: DutyOperator[];
    leaveRequests: LeaveRequestItem[];
    leaveCounts: { pending: number; approved: number };
    holidays: HolidayItem[];
    holidayYear: number;
    loginLogs: LoginLogItem[];
    logMonth?: string;
    currentMonth?: string;
    allUsers?: AuthLoginLogUserOption[];
    today: TodayDuty | null;
    todayDate: string;
    leaveTypes: Record<string, string>;
    holidayTypes: Record<string, string>;
    lateToleranceMinutes: number;
    flash?: DutyScheduleFlash;
}

export interface DutyCalendarLeave {
    id: number;
    user_id: number;
    operator_name: string | null;
    type: string;
    type_label: string;
    status: 'pending' | 'approved' | 'rejected' | 'cancelled' | string;
    status_label: string;
    start_date: string;
    end_date: string;
}

export interface DutyCalendarDuty {
    operator_id: number | null;
    operator_name: string | null;
    is_mine: boolean;
    status: string;
    status_label: string;
    is_conflict: boolean;
}

export interface DutyCalendarDay {
    date: string;
    weekday: string;
    is_work_day: boolean;
    is_weekend: boolean;
    is_today: boolean;
    hours: DayHours | null;
    holiday: DayHoliday | null;
    duty: DutyCalendarDuty | null;
    my_leaves: DutyCalendarLeave[];
}

export interface DutyCalendarMonth {
    month: string;
    label: string;
    year: number;
    month_number: number;
    today: string;
    work_weekdays: number[];
    days: DutyCalendarDay[];
}

export interface MyDutyScheduleProps extends SharedData {
    calendar: DutyCalendarMonth;
    calendarEndpoint: string;
    upcoming: {
        id: number;
        date: string;
        day_label: string;
        hours: DayHours | null;
        status: string;
        status_label: string;
    }[];
    todayDate: string;
    isOnDutyToday: boolean;
    todayHours: DayHours | null;
    todayStatus?: string | null;
    lateToleranceMinutes: number;
    leaveTypes: Record<string, string>;
    holidays: Record<string, string>;
    workWeekdays: number[];
    leaveHistory: LeaveHistoryPage;
    leaveHistoryEndpoint: string;
    leaveStatuses: Record<string, string>;
    flash?: DutyScheduleFlash;
}
