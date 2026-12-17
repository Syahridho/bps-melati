import { type SocialImportState, type SocialPlatform } from '@/types/settings';

export function YoutubeLogo({ className }: { className?: string }) {
    return (
        <svg viewBox="0 0 24 24" className={className} aria-hidden="true">
            <rect x="1.5" y="4.5" width="21" height="15" rx="4.5" fill="#FF0000" />
            <path d="M10 8.9v6.2l5.3-3.1z" fill="#fff" />
        </svg>
    );
}

export function FacebookLogo({ className }: { className?: string }) {
    return (
        <svg viewBox="0 0 24 24" className={className} aria-hidden="true">
            <circle cx="12" cy="12" r="10.5" fill="#1877F2" />
            <path
                d="M13.4 22.4v-7.9h2.6l.4-3.1h-3V9.5c0-.9.3-1.5 1.5-1.5h1.6V5.2c-.3 0-1.2-.1-2.3-.1-2.3 0-3.9 1.4-3.9 4v2.3H7.7v3.1h2.6v7.9z"
                fill="#fff"
            />
        </svg>
    );
}

export function InstagramLogo({ className }: { className?: string }) {
    return (
        <svg viewBox="0 0 24 24" className={className} aria-hidden="true">
            <defs>
                <linearGradient id="ig-gradient" x1="0" y1="1" x2="1" y2="0">
                    <stop offset="0" stopColor="#FEDA75" />
                    <stop offset="0.35" stopColor="#FA7E1E" />
                    <stop offset="0.6" stopColor="#D62976" />
                    <stop offset="0.8" stopColor="#962FBF" />
                    <stop offset="1" stopColor="#4F5BD5" />
                </linearGradient>
            </defs>
            <rect x="1.5" y="1.5" width="21" height="21" rx="6" fill="url(#ig-gradient)" />
            <circle cx="12" cy="12" r="4.3" fill="none" stroke="#fff" strokeWidth="1.8" />
            <circle cx="17.3" cy="6.7" r="1.2" fill="#fff" />
        </svg>
    );
}

export const PLATFORMS: {
    key: SocialPlatform;
    label: string;
    icon: typeof YoutubeLogo;
}[] = [
    { key: 'youtube', label: 'YouTube', icon: YoutubeLogo },
    { key: 'facebook', label: 'Facebook', icon: FacebookLogo },
    { key: 'facebook_dm', label: 'Facebook DM', icon: FacebookLogo },
    { key: 'instagram', label: 'Instagram', icon: InstagramLogo },
    { key: 'instagram_dm', label: 'Instagram DM', icon: InstagramLogo },
];

export const PLATFORM_KEYS = PLATFORMS.map((platform) => platform.key);

export const SKIP_REASON_LABELS: Record<string, string> = {
    duplicate: 'duplikat',
    own_account: 'akun sendiri',
    own_reply: 'balasan akun resmi dari IG',
    too_short: 'terlalu pendek',
    too_few_words: 'kata terlalu sedikit',
    ignored_only: 'hanya kata diabaikan',
    unclassified: 'tidak terklasifikasi',
};

export const STATUS_LABELS: Record<SocialImportState, string> = {
    idle: 'Belum pernah',
    queued: 'Menunggu',
    running: 'Berjalan',
    success: 'Selesai',
    completed: 'Selesai',
    failed: 'Gagal',
    cancelled: 'Dibatalkan',
};

// Hanya status Gagal yang memakai warna peringatan/destruktif; semua status lain seragam netral.
export const STATUS_BADGE_CLASSES: Record<SocialImportState, string> = {
    idle: 'border-border bg-muted/50 text-muted-foreground',
    queued: 'border-border bg-muted/50 text-foreground',
    running: 'border-border bg-muted/50 text-foreground',
    success: 'border-border bg-muted/50 text-foreground',
    completed: 'border-border bg-muted/50 text-foreground',
    failed: 'border-destructive/40 bg-destructive/10 text-destructive',
    cancelled: 'border-border bg-muted/50 text-muted-foreground',
};

export function platformLabel(platform: SocialPlatform | string): string {
    return PLATFORMS.find((item) => item.key === platform)?.label ?? platform;
}

export function PlatformIcon({ platform, className = 'size-4' }: { platform: SocialPlatform | string; className?: string }) {
    const found = PLATFORMS.find((item) => item.key === platform);
    if (!found) {
        return null;
    }
    const Icon = found.icon;

    return <Icon className={className} />;
}

export function formatDateTime(value: string | null): string {
    if (!value) {
        return '-';
    }

    const date = new Date(value);
    if (Number.isNaN(date.getTime())) {
        return '-';
    }

    return date.toLocaleString('id-ID', {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
        timeZone: 'Asia/Jakarta',
    });
}

export function formatDateOnly(value: string | null | undefined): string {
    if (!value) {
        return '-';
    }

    const date = new Date(value.length === 10 ? `${value}T00:00:00+07:00` : value);
    if (Number.isNaN(date.getTime())) {
        return value;
    }

    return date.toLocaleDateString('id-ID', {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
        timeZone: 'Asia/Jakarta',
    });
}
