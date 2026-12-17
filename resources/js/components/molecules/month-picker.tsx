import { Button } from '@/components/ui/button';
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover';
import { cn } from '@/lib/utils';
import { CalendarDays, ChevronLeft, ChevronRight } from 'lucide-react';
import { useState } from 'react';

const MONTHS_SHORT = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'] as const;
const MONTHS_FULL = [
    'Januari',
    'Februari',
    'Maret',
    'April',
    'Mei',
    'Juni',
    'Juli',
    'Agustus',
    'September',
    'Oktober',
    'November',
    'Desember',
] as const;

export function formatMonthLabel(monthValue: string): string {
    const match = /^(\d{4})-(\d{2})$/.exec(monthValue);
    if (!match) {
        return monthValue;
    }
    const year = Number(match[1]);
    const monthIndex = Number(match[2]) - 1;
    const monthName = MONTHS_FULL[monthIndex];
    if (!monthName) {
        return monthValue;
    }
    return `${monthName} ${year}`;
}

interface MonthPickerProps {
    id?: string;
    value: string; // YYYY-MM
    maxMonth?: string; // YYYY-MM opsional; jika diisi, bulan setelahnya dinonaktifkan
    minYear?: number;
    maxYear?: number;
    onChange: (month: string) => void;
    className?: string;
}

export function MonthPicker({ id, value, maxMonth, minYear = 2020, maxYear: maxYearProp, onChange, className }: MonthPickerProps) {
    const [open, setOpen] = useState(false);

    const parsedValue = /^(\d{4})-(\d{2})$/.exec(value);
    const parsedMax = maxMonth ? /^(\d{4})-(\d{2})$/.exec(maxMonth) : null;
    const selectedYear = parsedValue ? Number(parsedValue[1]) : parsedMax ? Number(parsedMax[1]) : new Date().getFullYear();
    const selectedMonth = parsedValue ? Number(parsedValue[2]) : parsedMax ? Number(parsedMax[2]) : new Date().getMonth() + 1;

    const maxYear = parsedMax ? Number(parsedMax[1]) : (maxYearProp ?? selectedYear + 5);
    const maxMonthNum = parsedMax ? Number(parsedMax[2]) : 12;

    const [viewYear, setViewYear] = useState<number>(selectedYear);

    const handleOpenChange = (nextOpen: boolean) => {
        if (nextOpen) {
            setViewYear(selectedYear);
        }
        setOpen(nextOpen);
    };

    const selectMonth = (monthNum: number) => {
        const formatted = `${viewYear}-${String(monthNum).padStart(2, '0')}`;
        onChange(formatted);
        setOpen(false);
    };

    return (
        <Popover open={open} onOpenChange={handleOpenChange}>
            <PopoverTrigger asChild>
                <Button
                    id={id}
                    type="button"
                    variant="outline"
                    className={cn('h-9 w-48 justify-start text-left font-normal', className)}
                >
                    <CalendarDays className="text-muted-foreground mr-2 size-4 shrink-0" />
                    <span className="truncate">{formatMonthLabel(value)}</span>
                </Button>
            </PopoverTrigger>
            <PopoverContent className="w-64 p-3" align="start">
                <div className="mb-3 flex items-center justify-between">
                    <Button
                        type="button"
                        variant="outline"
                        size="icon"
                        className="size-7"
                        disabled={viewYear <= minYear}
                        onClick={() => setViewYear((y) => Math.max(minYear, y - 1))}
                        aria-label="Tahun sebelumnya"
                    >
                        <ChevronLeft className="size-4" />
                    </Button>
                    <span className="text-sm font-semibold tabular-nums">{viewYear}</span>
                    <Button
                        type="button"
                        variant="outline"
                        size="icon"
                        className="size-7"
                        disabled={viewYear >= maxYear}
                        onClick={() => setViewYear((y) => Math.min(maxYear, y + 1))}
                        aria-label="Tahun berikutnya"
                    >
                        <ChevronRight className="size-4" />
                    </Button>
                </div>

                <div className="grid grid-cols-3 gap-1.5">
                    {MONTHS_SHORT.map((label, idx) => {
                        const monthNum = idx + 1;
                        const isFuture = viewYear > maxYear || (viewYear === maxYear && monthNum > maxMonthNum);
                        const isSelected = viewYear === selectedYear && monthNum === selectedMonth;

                        return (
                            <Button
                                key={label}
                                type="button"
                                variant={isSelected ? 'default' : 'ghost'}
                                size="sm"
                                disabled={isFuture}
                                onClick={() => selectMonth(monthNum)}
                                className={cn('h-8 text-xs font-medium', isFuture && 'opacity-40')}
                            >
                                {label}
                            </Button>
                        );
                    })}
                </div>
            </PopoverContent>
        </Popover>
    );
}
