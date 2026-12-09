export type NavOrigin = 'incoming' | 'my-reports' | 'completed';

export interface NavContextInput {
    url: string;
    role?: string | null;
    from?: string | null;
    ticket?: {
        status?: string | null;
        assigned_to?: number | null;
    } | null;
    currentUserId?: number | null;
}

export interface NavContext {
    origin: NavOrigin | null;
    activeMenuPath: string | null;
    parentLabel: string;
    parentHref: string;
    backLabel: string;
    backHref: string;
    preservedQuery: string;
}

const VALID_ORIGINS = new Set<NavOrigin>(['incoming', 'my-reports', 'completed']);

function stripQueryAndHash(url: string): string {
    return url.split('?')[0].split('#')[0];
}

function normalizeOrigin(raw: string | null | undefined, isAdmin: boolean): NavOrigin | null {
    if (!raw) {
        return null;
    }

    const mapped =
        raw === 'incoming-reports'
            ? 'incoming'
            : raw === 'completed-reports'
              ? 'completed'
              : raw;

    if (!VALID_ORIGINS.has(mapped as NavOrigin)) {
        return null;
    }

    // Admin tidak memiliki menu Laporan Saya.
    if (isAdmin && mapped === 'my-reports') {
        return 'incoming';
    }

    return mapped as NavOrigin;
}

function buildPreservedQuery(url: string): string {
    const queryPart = url.split('?')[1]?.split('#')[0] ?? '';
    if (queryPart === '') {
        return '';
    }

    const params = new URLSearchParams(queryPart);
    params.delete('origin');

    return params.toString();
}

function appendQuery(basePath: string, query: string): string {
    return query !== '' ? `${basePath}?${query}` : basePath;
}

/**
 * Satu sumber kebenaran untuk konteks navigasi laporan (sidebar, breadcrumb, dan tombol kembali).
 * Fungsi murni tanpa efek samping.
 */
export function resolveNavContext({ url, role, from, ticket, currentUserId }: NavContextInput): NavContext {
    const isAdmin = role === 'admin';
    const prefix = isAdmin ? '/dashboard/admin' : '/dashboard/operator';
    const path = stripQueryAndHash(url);
    const queryPart = url.split('?')[1]?.split('#')[0] ?? '';
    const params = new URLSearchParams(queryPart);
    const preservedQuery = buildPreservedQuery(url);

    let origin: NavOrigin | null = null;

    if (path === `${prefix}/completed-reports` || path.startsWith(`${prefix}/completed-reports/`)) {
        origin = 'completed';
    } else if (!isAdmin && (path === `${prefix}/my-reports` || path.startsWith(`${prefix}/my-reports/`))) {
        origin = 'my-reports';
    } else if (path === `${prefix}/incoming-reports`) {
        origin = 'incoming';
    } else if (path.startsWith(`${prefix}/incoming-reports/`)) {
        const queryOrigin = normalizeOrigin(params.get('origin'), isAdmin);
        const propOrigin = normalizeOrigin(from, isAdmin);

        if (queryOrigin !== null) {
            origin = queryOrigin;
        } else if (propOrigin !== null) {
            origin = propOrigin;
        } else if (
            !isAdmin &&
            ticket?.assigned_to != null &&
            currentUserId != null &&
            Number(ticket.assigned_to) === Number(currentUserId) &&
            ticket.status !== 'selesai'
        ) {
            origin = 'my-reports';
        } else {
            origin = 'incoming';
        }
    }

    if (origin === null) {
        return {
            origin: null,
            activeMenuPath: null,
            parentLabel: 'Laporan Masuk',
            parentHref: `${prefix}/incoming-reports`,
            backLabel: 'Laporan Masuk',
            backHref: `${prefix}/incoming-reports`,
            preservedQuery,
        };
    }

    const meta: Record<NavOrigin, { label: string; basePath: string }> = {
        incoming: { label: 'Laporan Masuk', basePath: `${prefix}/incoming-reports` },
        'my-reports': { label: 'Laporan Saya', basePath: `${prefix}/my-reports` },
        completed: { label: 'Laporan Selesai', basePath: `${prefix}/completed-reports` },
    };

    const target = meta[origin];
    const href = appendQuery(target.basePath, preservedQuery);

    return {
        origin,
        activeMenuPath: target.basePath,
        parentLabel: target.label,
        parentHref: href,
        backLabel: target.label,
        backHref: href,
        preservedQuery,
    };
}
