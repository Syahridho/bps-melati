import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';

interface RekapExpiredSelectProps {
    value: string;
    onValueChange: (value: string) => void;
    triggerClassName?: string;
    disabled?: boolean;
}

export function RekapExpiredSelect({
    value,
    onValueChange,
    triggerClassName = 'w-full sm:w-48 bg-background',
    disabled = false,
}: RekapExpiredSelectProps) {
    const normalizedValue = value === '0' ? '0' : '1';

    return (
        <Select value={normalizedValue} onValueChange={onValueChange} disabled={disabled}>
            <SelectTrigger className={triggerClassName} aria-label="Tampilan kolom kedaluwarsa">
                <SelectValue placeholder="Kolom Kedaluwarsa" />
            </SelectTrigger>
            <SelectContent>
                <SelectItem value="1">Dengan Kedaluwarsa</SelectItem>
                <SelectItem value="0">Tanpa Kedaluwarsa</SelectItem>
            </SelectContent>
        </Select>
    );
}
