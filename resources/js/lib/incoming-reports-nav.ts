interface BackTargetInput {
    from?: string | null;
    url: string;
    routePrefix: string;
}

export function resolveBackTarget({ from, url, routePrefix }: BackTargetInput) {
    if (from !== 'my-reports') {
        return { href: route(`${routePrefix}.incoming-reports.index`), label: 'Laporan Masuk' };
    }

    // kembali ke Laporan Saya dengan filter/pagination yang tadi dipakai
    const params = new URLSearchParams(url.split('?')[1] ?? '');
    params.delete('origin');
    const base = route(`${routePrefix}.my-reports.index`);
    const queryString = params.toString();

    return {
        href: queryString !== '' ? `${base}?${queryString}` : base,
        label: 'Laporan Saya',
    };
}
