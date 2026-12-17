import { ScrollableTabs } from '@/components/molecules/scrollable-tabs';
import { cn, formatCount } from '@/lib/utils';
import { type FilterTab, type IncomingReportsProps } from '@/types/incoming-reports';

interface IncomingReportsFilterTabsProps {
    currentFilter: FilterTab;
    counts: IncomingReportsProps['counts'];
    onFilterChange: (tab: FilterTab) => void;
    /** Tab "Tanpa PIC Aktif" tidak relevan di Laporan Saya. */
    showTanpaPic?: boolean;
    /** Tab "Internal Belum Terkirim" khusus halaman Laporan Masuk. */
    showInternalUnsent?: boolean;
}

export function IncomingReportsFilterTabs({
    currentFilter,
    counts,
    onFilterChange,
    showTanpaPic = true,
    showInternalUnsent = true,
}: IncomingReportsFilterTabsProps) {
    const filterTabs: { key: FilterTab; label: string; count?: number }[] = [
        { key: 'semua', label: 'Semua', count: counts.semua },
        { key: 'belum_dibaca', label: 'Belum Dibaca', count: counts.belum_dibaca },
        { key: 'pengaduan', label: 'Pengaduan', count: counts.pengaduan },
        { key: 'aspirasi', label: 'Aspirasi', count: counts.aspirasi },
        { key: 'permintaan', label: 'Permintaan Info', count: counts.permintaan },
        { key: 'respon_awal', label: 'Respon Awal', count: counts.respon_awal },
        { key: 'respon_substantif', label: 'Respon Substantif', count: counts.respon_substantif },
        { key: 'berkadar_pengawasan', label: 'Berkadar Pengawasan', count: counts.berkadar_pengawasan },
        { key: 'ditandai', label: 'Ditandai', count: counts.ditandai },
        { key: 'kedaluwarsa', label: 'Kedaluwarsa', count: counts.kedaluwarsa ?? 0 },
        ...(showInternalUnsent
            ? [{ key: 'internal_unsent' as FilterTab, label: 'Internal Belum Terkirim', count: counts.internal_unsent ?? 0 }]
            : []),
        ...(showTanpaPic
            ? [
                  { key: 'tanpa_pic_kosong' as FilterTab, label: 'Tanpa PIC', count: counts.tanpa_pic_kosong },
                  { key: 'tanpa_pic' as FilterTab, label: 'PIC Tidak Aktif', count: counts.tanpa_pic },
              ]
            : []),
    ];

    return (
        <ScrollableTabs activeIndex={filterTabs.findIndex((tab) => tab.key === currentFilter)} ariaLabel="Filter laporan masuk">
            {filterTabs.map((tab) => {
                const countInfo = tab.count !== undefined ? formatCount(tab.count) : null;
                const isShortened = countInfo ? countInfo.formatted !== countInfo.full : false;

                return (
                    <button
                        key={tab.key}
                        aria-pressed={currentFilter === tab.key}
                        onClick={() => onFilterChange(tab.key)}
                        className={cn(
                            'inline-flex shrink-0 items-center gap-2 rounded-full px-3 py-1.5 text-xs font-medium whitespace-nowrap transition-colors',
                            currentFilter === tab.key
                                ? 'bg-primary text-primary-foreground'
                                : 'text-muted-foreground hover:bg-muted hover:text-foreground',
                        )}
                    >
                        <span>{tab.label}</span>
                        {countInfo !== null && (
                            <span
                                title={isShortened ? `${countInfo.full} (${tab.label})` : undefined}
                                className={cn(
                                    'inline-flex h-5 min-w-5 shrink-0 items-center justify-center rounded-full px-1.5 text-[10px] leading-none font-semibold whitespace-nowrap tabular-nums transition-colors',
                                    currentFilter === tab.key
                                        ? 'bg-primary-foreground/20 text-primary-foreground'
                                        : tab.key === 'kedaluwarsa' && (tab.count ?? 0) > 0
                                          ? 'bg-rose-100 text-rose-700 dark:bg-rose-900/40 dark:text-rose-300'
                                          : tab.key === 'tanpa_pic_kosong' && (tab.count ?? 0) > 0
                                            ? 'bg-amber-100 text-amber-700 dark:bg-amber-900/40 dark:text-amber-300'
                                            : 'bg-muted text-muted-foreground group-hover:text-foreground dark:bg-muted/80',
                                )}
                            >
                                {countInfo.formatted}
                            </span>
                        )}
                    </button>
                );
            })}
        </ScrollableTabs>
    );
}
