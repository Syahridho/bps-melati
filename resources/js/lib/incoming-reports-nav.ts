import { resolveNavContext } from '@/lib/resolve-nav-context';

interface BackTargetInput {
    from?: string | null;
    url: string;
    routePrefix: string;
    ticket?: {
        status?: string | null;
        assigned_to?: number | null;
    } | null;
    currentUserId?: number | null;
}

export function resolveBackTarget({ from, url, routePrefix, ticket, currentUserId }: BackTargetInput) {
    const role = routePrefix === 'dashboard.admin' ? 'admin' : 'operator';
    const ctx = resolveNavContext({ url, role, from, ticket, currentUserId });

    return {
        href: ctx.backHref,
        label: ctx.backLabel,
    };
}
