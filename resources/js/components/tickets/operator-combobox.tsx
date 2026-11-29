import { Button } from '@/components/ui/button';
import { Command, CommandEmpty, CommandGroup, CommandInput, CommandItem, CommandList, CommandSeparator } from '@/components/ui/command';
import { type AssignableOperator } from '@/types/incoming-reports';
import { Check, ChevronsUpDown } from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';

interface OperatorComboboxProps {
    operators: AssignableOperator[];
    value: string;
    onChange: (value: string) => void;
    disabled?: boolean;
    placeholder?: string;
    selectedLabel?: string | null;
}

function initials(name: string): string {
    return name
        .split(/\s+/)
        .filter(Boolean)
        .slice(0, 2)
        .map((part) => part[0]?.toUpperCase() ?? '')
        .join('');
}

export function OperatorCombobox({
    operators,
    value,
    onChange,
    disabled = false,
    placeholder = 'Pilih operator',
    selectedLabel = null,
}: OperatorComboboxProps) {
    const [open, setOpen] = useState(false);
    const inputRef = useRef<HTMLInputElement>(null);

    const selectedName = useMemo(() => {
        if (value === 'none') {
            return 'Tanpa PIC';
        }

        return operators.find((operator) => String(operator.id) === value)?.name ?? selectedLabel ?? placeholder;
    }, [operators, placeholder, selectedLabel, value]);

    useEffect(() => {
        if (open) {
            // Fokus input pencarian saat daftar dibuka.
            const timer = window.setTimeout(() => inputRef.current?.focus(), 0);
            return () => window.clearTimeout(timer);
        }
    }, [open]);

    return (
        <div className="space-y-2">
            <Button
                type="button"
                variant="outline"
                role="combobox"
                aria-expanded={open}
                disabled={disabled}
                onClick={() => setOpen((prev) => !prev)}
                className="w-full justify-between"
            >
                <span className="truncate">{selectedName}</span>
                <ChevronsUpDown className="ml-2 size-4 shrink-0 opacity-50" />
            </Button>

            {open && (
                <div className="rounded-md border bg-popover text-popover-foreground shadow-md">
                    <Command>
                        <CommandInput
                            ref={inputRef}
                            placeholder="Cari nama operator..."
                            onKeyDown={(event) => {
                                if (event.key === 'Escape') {
                                    event.preventDefault();
                                    event.stopPropagation();
                                    setOpen(false);
                                }
                            }}
                        />
                        <CommandList className="max-h-64">
                            <CommandEmpty>Operator tidak ditemukan</CommandEmpty>
                            <CommandGroup>
                                <CommandItem
                                    value="Tanpa PIC"
                                    onSelect={() => {
                                        onChange('none');
                                        setOpen(false);
                                    }}
                                >
                                    <span className="flex size-6 items-center justify-center rounded-full bg-muted text-[10px] font-medium text-muted-foreground">
                                        -
                                    </span>
                                    <span className="flex-1">Tanpa PIC</span>
                                    {value === 'none' && <Check className="ml-auto size-4" />}
                                </CommandItem>
                            </CommandGroup>
                            <CommandSeparator />
                            <CommandGroup>
                                {operators.map((operator) => (
                                    <CommandItem
                                        key={operator.id}
                                        value={operator.name}
                                        onSelect={() => {
                                            onChange(String(operator.id));
                                            setOpen(false);
                                        }}
                                    >
                                        <span className="flex size-6 items-center justify-center rounded-full bg-muted text-[10px] font-medium">
                                            {initials(operator.name)}
                                        </span>
                                        <span className="flex-1 truncate">{operator.name}</span>
                                        {value === String(operator.id) && <Check className="ml-auto size-4" />}
                                    </CommandItem>
                                ))}
                            </CommandGroup>
                        </CommandList>
                    </Command>
                </div>
            )}
        </div>
    );
}