import { Button } from '@/components/ui/button';
import { HoverCard, HoverCardContent, HoverCardTrigger } from '@/components/ui/hover-card';
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover';
import { Textarea } from '@/components/ui/textarea';
import { Tooltip, TooltipContent, TooltipProvider, TooltipTrigger } from '@/components/ui/tooltip';
import { usePage } from '@inertiajs/react';
import { Flag, FlagOff } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';

export interface GenericFlagTicket {
    ticket_number: string;
    is_flagged?: boolean;
    flag_note?: string | null;
    flagged_by_name?: string | null;
    flagged_at?: string | null;
}

interface TicketFlagButtonProps {
    ticket: GenericFlagTicket;
    tandaiRoute: string;
    onFlagChange?: (isFlagged: boolean, note: string | null) => void;
    variant?: 'icon' | 'badge-button';
    open?: boolean;
    onOpenChange?: (open: boolean) => void;
}

function formatRelativeTimeId(value: string | null | undefined): string | null {
    if (!value) {
        return null;
    }

    const date = new Date(value);
    if (Number.isNaN(date.getTime())) {
        return null;
    }

    const diffSeconds = Math.round((date.getTime() - Date.now()) / 1000);
    const absSeconds = Math.abs(diffSeconds);

    if (absSeconds < 45) {
        return 'Baru saja';
    }

    const rtf = new Intl.RelativeTimeFormat('id-ID', { numeric: 'auto' });

    if (absSeconds < 3600) {
        return rtf.format(Math.round(diffSeconds / 60), 'minute');
    }
    if (absSeconds < 86400) {
        return rtf.format(Math.round(diffSeconds / 3600), 'hour');
    }
    if (absSeconds < 2592000) {
        return rtf.format(Math.round(diffSeconds / 86400), 'day');
    }

    return date.toLocaleDateString('id-ID', { day: 'numeric', month: 'short', year: 'numeric' });
}

export function TicketFlagButton({
    ticket,
    tandaiRoute,
    onFlagChange,
    variant = 'icon',
    open: controlledOpen,
    onOpenChange: setControlledOpen,
}: TicketFlagButtonProps) {
    const [flagged, setFlagged] = useState(ticket.is_flagged ?? false);
    const [note, setNote] = useState('');
    const [flagNote, setFlagNote] = useState(ticket.flag_note ?? '');
    const [flaggedByName, setFlaggedByName] = useState(ticket.flagged_by_name ?? '');
    const [flaggedAt, setFlaggedAt] = useState(ticket.flagged_at ?? '');
    const [internalOpen, setInternalOpen] = useState(false);
    const [hoverCardOpen, setHoverCardOpen] = useState(false);
    const [openedByTouch, setOpenedByTouch] = useState(false);
    const [processing, setProcessing] = useState(false);

    const lastPointerTypeRef = useRef<string>('mouse');

    useEffect(() => {
        setFlagged(ticket.is_flagged ?? false);
        setFlagNote(ticket.flag_note ?? '');
        setFlaggedByName(ticket.flagged_by_name ?? '');
        setFlaggedAt(ticket.flagged_at ?? '');
    }, [ticket.is_flagged, ticket.flag_note, ticket.flagged_by_name, ticket.flagged_at]);

    const { auth } = usePage<{ auth: { user: { name: string } } }>().props;

    const isControlled = controlledOpen !== undefined;
    const open = isControlled ? controlledOpen : internalOpen;

    const handleOpenChange = (nextOpen: boolean) => {
        if (!nextOpen) {
            setNote('');
        }
        if (isControlled) {
            setControlledOpen?.(nextOpen);
        } else {
            setInternalOpen(nextOpen);
        }
    };

    const csrfToken = () => document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';

    const restoreFlag = async (previousNote: string, previousByName: string, previousAt: string) => {
        setFlagged(true);
        setFlagNote(previousNote);
        setFlaggedByName(previousByName);
        setFlaggedAt(previousAt);
        setProcessing(true);

        try {
            const res = await fetch(tandaiRoute, {
                method: 'PATCH',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken(),
                    Accept: 'application/json',
                },
                credentials: 'same-origin',
                body: JSON.stringify({ aktif: true, note: previousNote || null }),
            });
            if (!res.ok) {
                throw new Error();
            }
            toast.success('Laporan ditandai kembali');
            onFlagChange?.(true, previousNote || null);
        } catch {
            setFlagged(false);
            setFlagNote('');
            setFlaggedByName('');
            setFlaggedAt('');
            toast.error('Gagal mengembalikan tandai');
        } finally {
            setProcessing(false);
        }
    };

    const performUnflag = async () => {
        const previousNote = flagNote;
        const previousByName = flaggedByName;
        const previousAt = flaggedAt;

        setHoverCardOpen(false);
        setOpenedByTouch(false);
        setFlagged(false);
        setFlagNote('');
        setFlaggedByName('');
        setFlaggedAt('');
        setProcessing(true);

        try {
            const res = await fetch(tandaiRoute, {
                method: 'PATCH',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken(),
                    Accept: 'application/json',
                },
                credentials: 'same-origin',
                body: JSON.stringify({ aktif: false }),
            });
            if (!res.ok) {
                throw new Error();
            }
            toast.success('Tandai berhasil dilepas', {
                action: {
                    label: 'Urungkan',
                    onClick: () => void restoreFlag(previousNote, previousByName, previousAt),
                },
            });
            onFlagChange?.(false, null);
        } catch {
            setFlagged(true);
            setFlagNote(previousNote);
            setFlaggedByName(previousByName);
            setFlaggedAt(previousAt);
            toast.error('Gagal melepas tandai');
        } finally {
            setProcessing(false);
        }
    };

    const handleToggle = async (e: React.MouseEvent) => {
        e.preventDefault();
        e.stopPropagation();

        if (!flagged) {
            return;
        }

        // Di perangkat sentuh tanpa hover, tap pertama membuka kartu detail agar tidak salah lepas.
        if (variant === 'badge-button' && lastPointerTypeRef.current === 'touch' && !hoverCardOpen) {
            setOpenedByTouch(true);
            setHoverCardOpen(true);
            return;
        }

        await performUnflag();
    };

    const handleFlag = async () => {
        const submittedNote = note.trim();
        const nowIso = new Date().toISOString();
        setFlagged(true);
        setFlagNote(submittedNote);
        setFlaggedByName(auth.user.name);
        setFlaggedAt(nowIso);
        handleOpenChange(false);
        setProcessing(true);

        try {
            const res = await fetch(tandaiRoute, {
                method: 'PATCH',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken(),
                    Accept: 'application/json',
                },
                credentials: 'same-origin',
                body: JSON.stringify({ aktif: true, note: submittedNote || null }),
            });
            if (!res.ok) {
                throw new Error();
            }
            toast.success('Laporan berhasil ditandai');
            onFlagChange?.(true, submittedNote || null);
        } catch {
            setFlagged(false);
            setFlagNote('');
            setFlaggedByName('');
            setFlaggedAt('');
            toast.error('Gagal menandai laporan');
        } finally {
            setProcessing(false);
        }
    };

    if (variant === 'badge-button') {
        const trimmedNote = flagNote.trim();
        const relativeTime = formatRelativeTimeId(flaggedAt);
        const actorName = flaggedByName || 'Petugas';

        if (flagged) {
            return (
                <HoverCard
                    open={hoverCardOpen}
                    onOpenChange={(nextOpen) => {
                        setHoverCardOpen(nextOpen);
                        if (!nextOpen) {
                            setOpenedByTouch(false);
                        }
                    }}
                    openDelay={150}
                    closeDelay={100}
                >
                    <HoverCardTrigger asChild>
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            disabled={processing}
                            onPointerDown={(e) => {
                                lastPointerTypeRef.current = e.pointerType;
                            }}
                            onClick={handleToggle}
                            onKeyDown={(e) => {
                                if (e.key === 'Escape') {
                                    setHoverCardOpen(false);
                                    setOpenedByTouch(false);
                                }
                            }}
                            aria-label={`Laporan ditandai oleh ${actorName}. Klik untuk melepas tandai.`}
                            className="group h-8 gap-1.5 border-orange-500/40 bg-orange-500/10 text-orange-700 transition-colors hover:border-destructive/50 hover:bg-destructive/10 hover:text-destructive focus-visible:border-destructive/50 focus-visible:bg-destructive/10 focus-visible:text-destructive dark:border-orange-400/40 dark:bg-orange-500/15 dark:text-orange-300 dark:hover:border-destructive/50 dark:hover:bg-destructive/15 dark:hover:text-destructive"
                        >
                            <Flag className="size-3.5 fill-orange-500 text-orange-500 group-hover:hidden group-focus-visible:hidden dark:fill-orange-400 dark:text-orange-400" />
                            <FlagOff className="hidden size-3.5 group-hover:inline-block group-focus-visible:inline-block" />
                            <span className="group-hover:hidden group-focus-visible:hidden">Ditandai</span>
                            <span className="hidden group-hover:inline group-focus-visible:inline">Lepas Tandai</span>
                        </Button>
                    </HoverCardTrigger>
                    <HoverCardContent
                        side="bottom"
                        align="end"
                        sideOffset={6}
                        avoidCollisions
                        collisionPadding={12}
                        className="z-50 w-72 p-3"
                        onKeyDown={(e) => {
                            if (e.key === 'Escape') {
                                setHoverCardOpen(false);
                                setOpenedByTouch(false);
                            }
                        }}
                    >
                        <div className="space-y-1.5">
                            <p className="text-muted-foreground text-xs">Ditandai oleh {actorName}</p>
                            {trimmedNote !== '' && (
                                <p className="text-foreground line-clamp-3 text-xs italic [overflow-wrap:anywhere] break-words">
                                    &ldquo;{trimmedNote}&rdquo;
                                </p>
                            )}
                            {relativeTime && <p className="text-muted-foreground text-[11px]">{relativeTime}</p>}
                            <div className={`${openedByTouch ? 'flex' : 'hidden [@media(hover:none)]:flex'} justify-end border-t pt-2`}>
                                <Button
                                    type="button"
                                    variant="destructive"
                                    size="sm"
                                    disabled={processing}
                                    onClick={() => void performUnflag()}
                                    className="h-7 gap-1.5 px-2.5 text-xs"
                                >
                                    <FlagOff className="size-3.5" />
                                    Lepas Tandai
                                </Button>
                            </div>
                        </div>
                    </HoverCardContent>
                </HoverCard>
            );
        }

        return (
            <Popover open={open} onOpenChange={handleOpenChange}>
                <PopoverTrigger asChild>
                    <Button type="button" variant="outline" size="sm" disabled={processing} aria-label="Tandai laporan" className="h-8 gap-1.5">
                        <Flag className="size-3.5" />
                        Tandai
                    </Button>
                </PopoverTrigger>
                <PopoverContent className="z-50 w-72" align="end" sideOffset={6} avoidCollisions collisionPadding={12}>
                    <div className="space-y-3">
                        <p className="text-sm font-medium">Tandai Laporan</p>
                        <Textarea
                            placeholder="Catatan alasan (opsional, maks 255 karakter)"
                            maxLength={255}
                            value={note}
                            onChange={(e) => setNote(e.target.value)}
                            className="min-h-[60px] text-sm"
                        />
                        <div className="flex justify-end gap-2">
                            <Button variant="ghost" size="sm" onClick={() => handleOpenChange(false)}>
                                Batal
                            </Button>
                            <Button size="sm" onClick={handleFlag} disabled={processing}>
                                Tandai
                            </Button>
                        </div>
                    </div>
                </PopoverContent>
            </Popover>
        );
    }

    if (flagged) {
        return (
            <TooltipProvider delayDuration={200}>
                <Tooltip>
                    <TooltipTrigger asChild>
                        <button
                            type="button"
                            onClick={handleToggle}
                            disabled={processing}
                            className="flex size-7 shrink-0 items-center justify-center rounded transition-colors hover:bg-orange-500/10 focus-visible:outline-none"
                            aria-label="Lepas tandai"
                        >
                            <Flag className="size-3.5 fill-orange-500 text-orange-500" />
                        </button>
                    </TooltipTrigger>
                    <TooltipContent side="top">
                        <p className="text-xs">
                            Ditandai oleh {flaggedByName || 'Petugas'}
                            {flagNote ? `: "${flagNote}"` : ''} · Klik untuk lepas
                        </p>
                    </TooltipContent>
                </Tooltip>
            </TooltipProvider>
        );
    }

    return (
        <Popover open={open} onOpenChange={handleOpenChange}>
            <TooltipProvider delayDuration={200}>
                <Tooltip>
                    <TooltipTrigger asChild>
                        <PopoverTrigger asChild>
                            <button
                                type="button"
                                disabled={processing}
                                className="text-muted-foreground/40 hover:text-muted-foreground flex size-7 shrink-0 items-center justify-center rounded focus-visible:outline-none"
                                aria-label="Tandai laporan"
                            >
                                <Flag className="size-3.5" />
                            </button>
                        </PopoverTrigger>
                    </TooltipTrigger>
                    <TooltipContent side="top">
                        <p className="text-xs">Tandai laporan</p>
                    </TooltipContent>
                </Tooltip>
            </TooltipProvider>

            <PopoverContent
                className="w-72"
                align="start"
                onClick={(e) => {
                    e.preventDefault();
                    e.stopPropagation();
                }}
            >
                <div className="space-y-3">
                    <p className="text-sm font-medium">Tandai Laporan</p>
                    <Textarea
                        placeholder="Catatan alasan (opsional, maks 255 karakter)"
                        maxLength={255}
                        value={note}
                        onChange={(e) => setNote(e.target.value)}
                        className="min-h-[60px] text-sm"
                    />
                    <div className="flex justify-end gap-2">
                        <Button
                            variant="ghost"
                            size="sm"
                            onClick={(e) => {
                                e.stopPropagation();
                                handleOpenChange(false);
                            }}
                        >
                            Batal
                        </Button>
                        <Button size="sm" onClick={handleFlag} disabled={processing}>
                            Tandai
                        </Button>
                    </div>
                </div>
            </PopoverContent>
        </Popover>
    );
}
