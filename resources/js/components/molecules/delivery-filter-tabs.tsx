import { cn } from '@/lib/utils';

export type DeliveryFilterValue = 'all' | 'pending' | 'sent';

export interface DeliveryFilterCounts {
    all: number;
    pending: number;
    sent: number;
}

interface DeliveryFilterTabsProps {
    value: DeliveryFilterValue;
    counts: DeliveryFilterCounts;
    onChange: (value: DeliveryFilterValue) => void;
    className?: string;
}

const OPTIONS: Array<{ value: DeliveryFilterValue; label: string }> = [
    { value: 'all', label: 'Semua' },
    { value: 'pending', label: 'Belum terkirim' },
    { value: 'sent', label: 'Terkirim' },
];

export function DeliveryFilterTabs({ value, counts, onChange, className }: DeliveryFilterTabsProps) {
    return (
        <div role="tablist" aria-label="Filter status pengiriman tanggapan" className={cn('flex flex-wrap items-center gap-1.5', className)}>
            {OPTIONS.map((option) => {
                const active = value === option.value;
                const count = counts[option.value];

                return (
                    <button
                        key={option.value}
                        type="button"
                        role="tab"
                        aria-selected={active}
                        onClick={() => onChange(option.value)}
                        className={cn(
                            'inline-flex items-center gap-1.5 rounded-md border px-2.5 py-1 text-xs font-medium transition-colors',
                            active
                                ? 'border-primary bg-primary text-primary-foreground shadow-xs'
                                : 'border-border bg-background text-muted-foreground hover:bg-muted hover:text-foreground',
                        )}
                    >
                        <span>{option.label}</span>
                        <span
                            className={cn(
                                'rounded-full px-1.5 py-0.2 text-[10px] font-semibold tabular-nums',
                                active ? 'bg-primary-foreground/20 text-primary-foreground' : 'bg-muted text-foreground',
                            )}
                        >
                            {count}
                        </span>
                    </button>
                );
            })}
        </div>
    );
}
