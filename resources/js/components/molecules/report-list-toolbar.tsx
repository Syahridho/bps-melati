import { Search } from 'lucide-react';
import type { ReactNode } from 'react';

import { DateRangeFilter } from '@/components/molecules/date-range-filter';
import { Input } from '@/components/ui/input';

interface ReportListToolbarProps {
    search: string;
    onSearchChange: (value: string) => void;
    from?: string | null;
    to?: string | null;
    onRangeChange: (from: string | null, to: string | null) => void;
    channelFilter?: ReactNode;
    actions?: ReactNode;
}

export function ReportListToolbar({ search, onSearchChange, from, to, onRangeChange, channelFilter, actions }: ReportListToolbarProps) {
    return (
        <div className="flex flex-wrap items-center gap-2 border-b px-3 py-3 sm:px-4">
            <div className="relative w-full sm:min-w-[12rem] sm:flex-1">
                <Search className="text-muted-foreground absolute top-1/2 left-3 size-4 -translate-y-1/2" />
                <Input placeholder="Cari laporan..." className="h-10 pl-9 sm:h-9" value={search} onChange={(e) => onSearchChange(e.target.value)} />
            </div>
            <div className="grid w-full grid-cols-1 gap-2 min-[360px]:grid-cols-2 sm:flex sm:w-auto sm:flex-wrap sm:items-center">
                {channelFilter}
                <DateRangeFilter from={from} to={to} onRangeChange={onRangeChange} />
                {actions}
            </div>
        </div>
    );
}
