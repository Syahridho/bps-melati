import { type NavContext, resolveNavContext } from '@/lib/resolve-nav-context';
import { type SharedData } from '@/types';
import { usePage } from '@inertiajs/react';

interface NavPageProps extends SharedData {
    from?: string | null;
    ticket?: {
        status?: string | null;
        assigned_to?: number | null;
    } | null;
}

export function useNavContext(): NavContext {
    const page = usePage<NavPageProps>();

    return resolveNavContext({
        url: page.url,
        role: page.props.auth?.user?.role,
        from: page.props.from,
        ticket: page.props.ticket,
        currentUserId: page.props.auth?.user?.id,
    });
}
