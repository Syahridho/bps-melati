import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { Button } from '@/components/ui/button';
import { Command, CommandEmpty, CommandGroup, CommandInput, CommandItem, CommandList } from '@/components/ui/command';
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover';
import { cn } from '@/lib/utils';
import { ChevronsUpDown, LoaderCircle } from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';

export interface ComboboxOperator {
    id: number;
    name: string;
    avatar_url?: string | null;
}

interface OperatorComboboxProps {
    operators: ComboboxOperator[];
    assignedIds?: number[];
    disabled?: boolean;
    loading?: boolean;
    placeholder?: string;
    ariaLabel?: string;
    onSelect: (operatorId: number) => void;
    /** Opsional untuk >200 operator: pencarian jarak jauh (debounce 300ms). */
    onSearchRemote?: (query: string) => Promise<ComboboxOperator[]>;
}

function getInitials(name: string): string {
    return name
        .split(/\s+/)
        .filter(Boolean)
        .slice(0, 2)
        .map((part) => part[0]?.toUpperCase() ?? '')
        .join('');
}

export function OperatorCombobox({
    operators,
    assignedIds = [],
    disabled = false,
    loading = false,
    placeholder = 'Pilih operator',
    ariaLabel,
    onSelect,
    onSearchRemote,
}: OperatorComboboxProps) {
    const [open, setOpen] = useState(false);
    const [search, setSearch] = useState('');
    const [remoteOperators, setRemoteOperators] = useState<ComboboxOperator[] | null>(null);
    const [remoteLoading, setRemoteLoading] = useState(false);
    const triggerRef = useRef<HTMLButtonElement>(null);

    const assignedSet = useMemo(() => new Set(assignedIds), [assignedIds]);

    useEffect(() => {
        if (!open || !onSearchRemote || operators.length <= 200) {
            setRemoteOperators(null);
            return;
        }

        const trimmed = search.trim();
        const timer = window.setTimeout(() => {
            setRemoteLoading(true);
            onSearchRemote(trimmed)
                .then((items) => setRemoteOperators(items.slice(0, 20)))
                .catch(() => setRemoteOperators(null))
                .finally(() => setRemoteLoading(false));
        }, 300);

        return () => window.clearTimeout(timer);
    }, [open, search, onSearchRemote, operators.length]);

    const availableOperators = useMemo(() => {
        const source = remoteOperators ?? operators;
        return source.filter((op) => !assignedSet.has(op.id));
    }, [remoteOperators, operators, assignedSet]);

    const handleOpenChange = (nextOpen: boolean) => {
        setOpen(nextOpen);
        if (!nextOpen) {
            setSearch('');
            window.requestAnimationFrame(() => triggerRef.current?.focus());
        }
    };

    return (
        <Popover open={open} onOpenChange={handleOpenChange}>
            <PopoverTrigger asChild>
                <Button
                    ref={triggerRef}
                    type="button"
                    variant="outline"
                    role="combobox"
                    aria-expanded={open}
                    aria-label={ariaLabel ?? placeholder}
                    disabled={disabled || loading}
                    className={cn(
                        'h-8 w-full justify-between px-2.5 text-xs font-normal',
                        'text-muted-foreground hover:text-foreground',
                    )}
                >
                    <span className="truncate">{loading ? 'Menyimpan...' : placeholder}</span>
                    {loading ? (
                        <LoaderCircle className="ml-2 size-3.5 shrink-0 animate-spin opacity-60" />
                    ) : (
                        <ChevronsUpDown className="ml-2 size-3.5 shrink-0 opacity-50" />
                    )}
                </Button>
            </PopoverTrigger>
            <PopoverContent
                align="start"
                sideOffset={4}
                collisionPadding={12}
                className="z-50 w-[var(--radix-popover-trigger-width)] min-w-[220px] p-0"
            >
                <Command shouldFilter={!remoteOperators}>
                    <CommandInput
                        placeholder="Cari operator..."
                        value={search}
                        onValueChange={setSearch}
                        className="h-9 text-xs"
                    />
                    <CommandList className="max-h-60 overflow-y-auto">
                        {remoteLoading ? (
                            <div className="text-muted-foreground flex items-center justify-center gap-2 py-4 text-xs">
                                <LoaderCircle className="size-3.5 animate-spin" />
                                <span>Mencari...</span>
                            </div>
                        ) : (
                            <>
                                <CommandEmpty className="py-4 text-center text-xs">Operator tidak ditemukan</CommandEmpty>
                                <CommandGroup>
                                    {availableOperators.map((operator) => (
                                        <CommandItem
                                            key={operator.id}
                                            value={`${operator.name} ${operator.id}`}
                                            onSelect={() => {
                                                setOpen(false);
                                                setSearch('');
                                                onSelect(operator.id);
                                                window.requestAnimationFrame(() => triggerRef.current?.focus());
                                            }}
                                            className="gap-2 text-xs"
                                        >
                                            <Avatar className="size-5 shrink-0">
                                                {operator.avatar_url ? (
                                                    <AvatarImage src={operator.avatar_url} alt={operator.name} />
                                                ) : null}
                                                <AvatarFallback className="bg-muted text-muted-foreground text-[9px] font-medium">
                                                    {getInitials(operator.name)}
                                                </AvatarFallback>
                                            </Avatar>
                                            <span className="truncate" title={operator.name}>
                                                {operator.name}
                                            </span>
                                        </CommandItem>
                                    ))}
                                </CommandGroup>
                            </>
                        )}
                    </CommandList>
                </Command>
            </PopoverContent>
        </Popover>
    );
}
