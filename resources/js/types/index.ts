import { LucideIcon } from 'lucide-react';

export interface Auth {
    user: User;
}

export interface BreadcrumbItem {
    title: string;
    href: string;
}

export interface NavGroup {
    title: string;
    items: NavItem[];
}

export interface NavItem {
    title: string;
    url: string;
    icon?: LucideIcon | null;
    isActive?: boolean;
    badge?: number;
    external?: boolean;
    items?: NavItem[];
    activePrefix?: string;
}

export interface DeliveryHealth {
    worker_active: boolean;
    heartbeat_at: string | null;
    pending_jobs: number;
    oldest_pending_at: string | null;
    failed_jobs: number;
    stuck: number;
    failed: number;
    affected: number;
    threshold_minutes: number;
    url: string;
}

export interface SharedData {
    name: string;
    quote: { message: string; author: string };
    auth: Auth;
    inbox_open_count: number;
    my_reports_open_count?: number;
    audit_log_badge?: number;
    notifications_unread_count?: number;
    vapid_public_key?: string;
    delivery_health?: DeliveryHealth | null;
    meta_token_issue?: { message: string; url: string } | null;
    [key: string]: unknown;
}

export interface User {
    id: number;
    name: string;
    email: string;
    role: 'admin' | 'operator' | 'operator_tim';
    avatar?: string;
    avatar_url?: string | null;
    email_verified_at: string | null;
    created_at: string;
    updated_at: string;
    [key: string]: unknown; // This allows for additional properties...
}
