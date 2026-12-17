import { type DeliveryFilterCounts, DeliveryFilterTabs, type DeliveryFilterValue } from '@/components/molecules/delivery-filter-tabs';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { Tooltip, TooltipContent, TooltipProvider, TooltipTrigger } from '@/components/ui/tooltip';
import { formatFullDate } from '@/lib/incoming-reports-utils';
import { splitTextWithMentions } from '@/lib/social-reply-tags';
import { cn } from '@/lib/utils';
import { type InstagramThread, type InstagramThreadBubble, type ReplyChannelsInfo, type ReplyQuoteInfo, type TicketStatusHistoryItem } from '@/types/incoming-reports';
import { router } from '@inertiajs/react';
import { CornerDownRight, Forward, LoaderCircle, Lock, MessageSquare, MessageSquareReply, MoreVertical, Reply, RotateCcw, ShieldCheck } from 'lucide-react';
import { type ReactNode, type RefObject, useEffect, useMemo, useRef, useState } from 'react';
import { toast } from 'sonner';
import { TicketResponseItem } from './ticket-response-item';
import { type TicketAttachmentItem, type TicketResponseEntry } from './types';

export interface TimelineReplyTarget {
    kind: 'ticket' | 'response';
    id: number;
    authorLabel: string;
    username: string | null;
    excerpt: string;
    channelType?: 'comment' | 'dm' | null;
    replyChannels?: ReplyChannelsInfo | null;
    dmAlreadySent?: boolean;
    createdAt?: string | null;
}

export interface UnifiedChatTimelineProps {
    ticketStatus?: string;
    hasResponAwal?: boolean;
    storeResponseUrl: string;
    instagramThread?: InstagramThread | null;
    responses: TicketResponseEntry[];
    statusHistories?: TicketStatusHistoryItem[];
    readOnly?: boolean;
    headerExtra?: ReactNode;
    footerExtra?: ReactNode;
    showReplyForm?: boolean;
    canReply?: boolean;
    canResend?: boolean;
    reporterEmail?: string;
    onToggleReply?: () => void;
    onReplyToTarget?: (target: TimelineReplyTarget) => void;
    onForwardToComposer?: (quoteText: string) => void;
    onPreviewAttachment: (attachment: TicketAttachmentItem, list?: TicketAttachmentItem[]) => void;
    lastItemRef?: RefObject<HTMLDivElement | null>;
    getResendUrl?: (response: TicketResponseEntry) => string | undefined;
    getResendSocialUrl?: (response: TicketResponseEntry) => string | undefined;
    getResendSocialUrlFor?: (responseId: number) => string;
    canDeliverInternal?: boolean;
    getDeliverInternalUrl?: (response: TicketResponseEntry) => string | undefined;
    deliveryTargetLabel?: string;
    reporterName?: string | null;
    youtubeConnected?: boolean | null;
    socialPlatform?: string | null;
    showOriginal?: boolean;
    onToggle?: () => void;
    showDeliveryFilter?: boolean;
    deliveryFilter?: DeliveryFilterValue;
    onDeliveryFilterChange?: (value: DeliveryFilterValue) => void;
}

export type TimelineItem =
    | {
          kind: 'ig';
          sortTime: number;
          sortOrder: number;
          anchorId: string;
          bubble: InstagramThreadBubble;
      }
    | {
          kind: 'response';
          sortTime: number;
          sortOrder: number;
          anchorId: string;
          response: TicketResponseEntry;
      }
    | {
          kind: 'lifecycle';
          sortTime: number;
          sortOrder: number;
          anchorId: string;
          history: TicketStatusHistoryItem;
      };

const SWIPE_THRESHOLD_PX = 60;
const MAX_SWIPE_PX = 84;

/**
 * Satu pintu penentuan sisi percakapan:
 * - true  (sisi KANAN): pelapor / komentar Instagram.
 * - false (sisi KIRI) : pihak aplikasi (Administrator/Operator, catatan internal, sistem).
 */
export function isFromReporter(item: TimelineItem): boolean {
    if (item.kind === 'ig') {
        return true;
    }
    if (item.kind === 'lifecycle') {
        return false;
    }

    return item.response.is_reporter === true;
}

function parseTimestamp(value: string | null | undefined): number {
    if (!value) {
        return 0;
    }
    const ms = Date.parse(value);

    return Number.isNaN(ms) ? 0 : ms;
}

function getInitials(name: string): string {
    const clean = name.replace(/^@/, '').trim();
    if (!clean) {
        return '?';
    }
    const parts = clean.split(/[\s_.-]+/).filter(Boolean);
    if (parts.length >= 2) {
        return (parts[0][0] + parts[1][0]).toUpperCase();
    }

    return clean.slice(0, 2).toUpperCase();
}

function QuotePreview({ quote, onJump }: { quote: ReplyQuoteInfo; onJump: (anchorId: string) => void }) {
    return (
        <button
            type="button"
            onClick={() => onJump(quote.anchor_id)}
            className="bg-muted/70 hover:bg-muted border-primary/60 mb-1 flex w-fit max-w-full items-start gap-1.5 rounded-lg border-l-2 px-2.5 py-1.5 text-left text-xs transition-colors"
            title="Lihat pesan asal"
        >
            <CornerDownRight className="text-muted-foreground mt-0.5 size-3 shrink-0" />
            <div className="min-w-0 flex-1">
                <p className="text-foreground truncate font-medium">{quote.author_name}</p>
                <p className="text-muted-foreground line-clamp-2 break-words [overflow-wrap:anywhere]">{quote.excerpt}</p>
            </div>
        </button>
    );
}

function SwipeableRow({
    anchorId,
    highlighted,
    canSwipe,
    reporterSide,
    onSwipeReply,
    children,
}: {
    anchorId: string;
    highlighted: boolean;
    canSwipe: boolean;
    reporterSide: boolean;
    onSwipeReply: () => void;
    children: ReactNode;
}) {
    const [offsetX, setOffsetX] = useState(0);
    const startXRef = useRef<number | null>(null);
    const startYRef = useRef<number | null>(null);
    const swipingRef = useRef(false);

    const handlePointerDown = (e: React.PointerEvent<HTMLDivElement>) => {
        if (!canSwipe || e.pointerType === 'mouse') {
            return;
        }
        startXRef.current = e.clientX;
        startYRef.current = e.clientY;
        swipingRef.current = false;
    };

    const handlePointerMove = (e: React.PointerEvent<HTMLDivElement>) => {
        if (!canSwipe || startXRef.current === null || startYRef.current === null) {
            return;
        }
        const dx = e.clientX - startXRef.current;
        const dy = Math.abs(e.clientY - startYRef.current);

        if (!swipingRef.current && dy > Math.abs(dx)) {
            startXRef.current = null;
            return;
        }

        // Sisi kiri (admin) digeser ke kanan (+dx); sisi kanan (pelapor) digeser ke kiri (-dx).
        if (!reporterSide && dx > 8) {
            swipingRef.current = true;
            setOffsetX(Math.min(MAX_SWIPE_PX, dx));
        } else if (reporterSide && dx < -8) {
            swipingRef.current = true;
            setOffsetX(-Math.min(MAX_SWIPE_PX, Math.abs(dx)));
        }
    };

    const resetSwipe = () => {
        if (Math.abs(offsetX) >= SWIPE_THRESHOLD_PX) {
            onSwipeReply();
        }
        startXRef.current = null;
        startYRef.current = null;
        swipingRef.current = false;
        setOffsetX(0);
    };

    return (
        <div
            id={anchorId}
            data-side={reporterSide ? 'right' : 'left'}
            onPointerDown={handlePointerDown}
            onPointerMove={handlePointerMove}
            onPointerUp={resetSwipe}
            onPointerCancel={resetSwipe}
            style={{
                transform: offsetX !== 0 ? `translateX(${offsetX}px)` : undefined,
                transition: offsetX === 0 ? 'transform 180ms ease-out' : undefined,
            }}
            className={cn('group relative rounded-xl transition-shadow', highlighted && 'ring-primary/60 bg-primary/5 ring-2')}
        >
            {offsetX > 18 && (
                <div className="text-primary pointer-events-none absolute top-1/2 -left-7 -translate-y-1/2 opacity-80" aria-hidden="true">
                    <Reply className="size-4" />
                </div>
            )}
            {offsetX < -18 && (
                <div className="text-primary pointer-events-none absolute top-1/2 -right-7 -translate-y-1/2 opacity-80" aria-hidden="true">
                    <Reply className="size-4" />
                </div>
            )}
            {children}
        </div>
    );
}

export function UnifiedChatTimeline({
    ticketStatus,
    hasResponAwal = false,
    storeResponseUrl,
    instagramThread,
    responses,
    statusHistories = [],
    readOnly = false,
    headerExtra,
    footerExtra,
    showReplyForm = false,
    canReply = false,
    canResend = false,
    reporterEmail,
    onToggleReply,
    onReplyToTarget,
    onForwardToComposer,
    onPreviewAttachment,
    lastItemRef,
    getResendUrl,
    getResendSocialUrl,
    getResendSocialUrlFor,
    canDeliverInternal = false,
    getDeliverInternalUrl,
    deliveryTargetLabel = 'Pelapor',
    reporterName,
    youtubeConnected = null,
    socialPlatform = null,
    showOriginal = false,
    onToggle,
    showDeliveryFilter = false,
    deliveryFilter = 'all',
    onDeliveryFilterChange,
}: UnifiedChatTimelineProps) {
    const isCompleted = ticketStatus === 'selesai';
    const [highlightedId, setHighlightedId] = useState<string | null>(null);
    const [hiddenNewMessage, setHiddenNewMessage] = useState(false);
    const prevResponseCountRef = useRef(responses.length);
    const [forwardInternalOpen, setForwardInternalOpen] = useState(false);
    const [forwardInternalText, setForwardInternalText] = useState('');
    const [forwardInternalError, setForwardInternalError] = useState<string | null>(null);
    const [savingForward, setSavingForward] = useState(false);
    const savingForwardRef = useRef(false);

    const items = useMemo<TimelineItem[]>(() => {
        const list: TimelineItem[] = [];

        (instagramThread?.bubbles ?? []).forEach((bubble, idx) => {
            list.push({
                kind: 'ig',
                sortTime: parseTimestamp(bubble.created_at),
                sortOrder: idx,
                anchorId: `timeline-ig-${bubble.id}`,
                bubble,
            });
        });

        responses.forEach((response, idx) => {
            list.push({
                kind: 'response',
                sortTime: parseTimestamp(response.sent_at || response.created_at),
                sortOrder: 10000 + idx,
                anchorId: `timeline-response-${response.id}`,
                response,
            });
        });

        statusHistories.forEach((history, idx) => {
            if (history.reason !== 'reopened_by_inbound_message' && history.reason !== 'reporter') {
                return;
            }
            list.push({
                kind: 'lifecycle',
                sortTime: parseTimestamp(history.occurred_at),
                sortOrder: 20000 + idx,
                anchorId: `timeline-lifecycle-${history.id}`,
                history,
            });
        });

        return list.sort((a, b) => (a.sortTime !== b.sortTime ? a.sortTime - b.sortTime : a.sortOrder - b.sortOrder));
    }, [instagramThread?.bubbles, responses, statusHistories]);

    const deliveryCounts = useMemo<DeliveryFilterCounts>(() => {
        let pending = 0;
        let sent = 0;
        for (const item of items) {
            if (item.kind === 'lifecycle') {
                continue;
            }
            const state = item.kind === 'ig' ? 'sent' : (item.response.delivery_state ?? 'sent');
            if (state === 'pending') {
                pending++;
            } else {
                sent++;
            }
        }

        return { all: pending + sent, pending, sent };
    }, [items]);

    const visibleItems = useMemo(() => {
        if (!showDeliveryFilter || deliveryFilter === 'all') {
            return items;
        }

        return items.filter((item) => {
            if (item.kind === 'lifecycle') {
                return false;
            }
            const state = item.kind === 'ig' ? 'sent' : (item.response.delivery_state ?? 'sent');

            return state === deliveryFilter;
        });
    }, [items, showDeliveryFilter, deliveryFilter]);

    useEffect(() => {
        if (responses.length > prevResponseCountRef.current && showDeliveryFilter && deliveryFilter !== 'all') {
            const latest = responses[responses.length - 1];
            if (latest && (latest.delivery_state ?? 'sent') !== deliveryFilter) {
                setHiddenNewMessage(true);
            }
        }
        prevResponseCountRef.current = responses.length;
    }, [responses, showDeliveryFilter, deliveryFilter]);

    useEffect(() => {
        if (deliveryFilter === 'all') {
            setHiddenNewMessage(false);
        }
    }, [deliveryFilter]);

    const jumpToAnchor = (anchorId: string) => {
        const el = document.getElementById(anchorId);
        if (!el) {
            return;
        }
        el.scrollIntoView({ behavior: 'smooth', block: 'center' });
        setHighlightedId(anchorId);
        window.setTimeout(() => setHighlightedId((curr) => (curr === anchorId ? null : curr)), 1600);
    };

    const openForwardAsInternal = (author: string, text: string) => {
        setForwardInternalText(`Kutipan dari ${author}:\n"${text}"`);
        setForwardInternalError(null);
        savingForwardRef.current = false;
        setForwardInternalOpen(true);
    };

    const submitForwardInternal = () => {
        if (savingForward || savingForwardRef.current || forwardInternalText.trim() === '') {
            return;
        }
        savingForwardRef.current = true;
        setSavingForward(true);
        setForwardInternalError(null);

        router.post(
            storeResponseUrl,
            {
                response_type: hasResponAwal || ticketStatus !== 'baru' ? 'respon_substantif' : 'respon_awal',
                response_message: forwardInternalText,
                force_internal: true,
                send_to_social: false,
            },
            {
                preserveScroll: true,
                onSuccess: () => {
                    toast.success('Kutipan disimpan sebagai catatan internal.');
                    setForwardInternalOpen(false);
                },
                onError: (errors) => {
                    const msg = errors.response_message ?? Object.values(errors)[0] ?? 'Gagal menyimpan catatan internal.';
                    setForwardInternalError(typeof msg === 'string' ? msg : 'Gagal menyimpan catatan internal.');
                },
                onFinish: () => {
                    savingForwardRef.current = false;
                    setSavingForward(false);
                },
            },
        );
    };

    return (
        <div className="bg-card space-y-4 rounded-lg border p-4 sm:p-6">
            <div className="space-y-3">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <h3 className="flex items-center gap-2 font-semibold">
                        <MessageSquare className="size-4" />
                        Percakapan & Riwayat Tanggapan ({items.length})
                    </h3>

                    {headerExtra}
                </div>

                {showDeliveryFilter && onDeliveryFilterChange ? (
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <DeliveryFilterTabs value={deliveryFilter} counts={deliveryCounts} onChange={onDeliveryFilterChange} />
                        {hiddenNewMessage ? (
                            <Button
                                type="button"
                                variant="link"
                                size="sm"
                                className="h-auto px-0 text-xs"
                                onClick={() => onDeliveryFilterChange('all')}
                            >
                                Ada pesan baru — lihat Semua
                            </Button>
                        ) : null}
                    </div>
                ) : null}
            </div>

            {items.length === 0 ? (
                <p className="text-muted-foreground text-sm">Belum ada percakapan untuk laporan ini.</p>
            ) : visibleItems.length === 0 ? (
                <p className="text-muted-foreground text-sm">
                    {deliveryFilter === 'pending' ? 'Tidak ada pesan yang belum terkirim' : 'Tidak ada pesan yang terkirim'}
                </p>
            ) : (
                <div className="space-y-4">
                    {visibleItems.map((item, index) => {
                        const isLast = index === visibleItems.length - 1;
                        const reporterSide = isFromReporter(item);

                        if (item.kind === 'lifecycle') {
                            const { history } = item;
                            const label =
                                history.reason === 'reopened_by_inbound_message'
                                    ? `Laporan dibuka kembali otomatis oleh balasan ${history.trigger_author || 'pelapor'}`
                                    : 'Laporan ditandai selesai oleh pelapor';

                            return (
                                <div key={item.anchorId} id={item.anchorId} className="my-2 flex justify-center">
                                    <div className="bg-muted/70 text-muted-foreground inline-flex flex-wrap items-center justify-center gap-1.5 rounded-full border px-3 py-1 text-center text-[11px]">
                                        <RotateCcw className="size-3 shrink-0" />
                                        <span>{label}</span>
                                        {history.occurred_at && <span>· {formatFullDate(history.occurred_at)}</span>}
                                    </div>
                                </div>
                            );
                        }

                        if (item.kind === 'ig') {
                            const { bubble } = item;
                            const authorLabel = `@${bubble.username ?? 'tanpa-username'}`;
                            const triggerReply = () =>
                                onReplyToTarget?.({
                                    kind: 'ticket',
                                    id: bubble.id,
                                    authorLabel,
                                    username: bubble.is_own ? null : bubble.username,
                                    excerpt: bubble.content,
                                    channelType: 'comment',
                                });

                            const actionMenu =
                                canReply && !readOnly && !isCompleted ? (
                                    <div className="flex shrink-0 items-center gap-0.5 opacity-100 transition-opacity sm:opacity-0 sm:group-hover:opacity-100 sm:focus-within:opacity-100">
                                        {onReplyToTarget ? (
                                            <TooltipProvider>
                                                <Tooltip>
                                                    <TooltipTrigger asChild>
                                                        <Button
                                                            type="button"
                                                            size="icon"
                                                            variant="ghost"
                                                            className="size-7"
                                                            aria-label={`Balas ${authorLabel}`}
                                                            onClick={triggerReply}
                                                        >
                                                            <Reply className="size-3.5" />
                                                        </Button>
                                                    </TooltipTrigger>
                                                    <TooltipContent>
                                                        <p>Balas</p>
                                                    </TooltipContent>
                                                </Tooltip>
                                            </TooltipProvider>
                                        ) : null}

                                        <DropdownMenu>
                                            <DropdownMenuTrigger asChild>
                                                <Button type="button" size="icon" variant="ghost" className="size-7" aria-label="Opsi pesan">
                                                    <MoreVertical className="size-3.5" />
                                                </Button>
                                            </DropdownMenuTrigger>
                                            <DropdownMenuContent align={reporterSide ? 'end' : 'start'}>
                                                {onForwardToComposer ? (
                                                    <DropdownMenuItem
                                                        onClick={() => onForwardToComposer(`> ${authorLabel}: "${bubble.content}"\n\n`)}
                                                    >
                                                        <Forward className="mr-2 size-3.5" />
                                                        Salin ke komposer sebagai kutipan
                                                    </DropdownMenuItem>
                                                ) : null}
                                                <DropdownMenuItem onClick={() => openForwardAsInternal(authorLabel, bubble.content)}>
                                                    <Lock className="mr-2 size-3.5" />
                                                    Jadikan catatan internal
                                                </DropdownMenuItem>
                                            </DropdownMenuContent>
                                        </DropdownMenu>
                                    </div>
                                ) : null;

                            return (
                                <div key={item.anchorId} ref={isLast ? lastItemRef : undefined}>
                                    <SwipeableRow
                                        anchorId={item.anchorId}
                                        highlighted={highlightedId === item.anchorId}
                                        canSwipe={Boolean(canReply && !readOnly && !isCompleted && onReplyToTarget)}
                                        reporterSide={reporterSide}
                                        onSwipeReply={triggerReply}
                                    >
                                        <div
                                            className={cn(
                                                'flex w-full items-start gap-2.5',
                                                reporterSide ? 'flex-row-reverse justify-start' : 'flex-row justify-start',
                                            )}
                                        >
                                            <div
                                                className="bg-muted text-muted-foreground mt-5 flex size-8 shrink-0 items-center justify-center rounded-full border text-[11px] font-semibold"
                                                aria-hidden="true"
                                            >
                                                {getInitials(bubble.username ?? 'IG')}
                                            </div>
                                            <div
                                                className={cn(
                                                    'flex min-w-0 max-w-[85%] flex-col gap-1 sm:max-w-[min(70%,600px)]',
                                                    reporterSide ? 'items-end' : 'items-start',
                                                )}
                                            >
                                                <div
                                                    className={cn(
                                                        'flex flex-wrap items-center gap-2 px-1 text-xs',
                                                        reporterSide ? 'justify-end' : 'justify-start',
                                                    )}
                                                >
                                                    <span className="text-foreground font-medium">{authorLabel}</span>
                                                    <span className="inline-flex items-center rounded-full border border-border bg-muted/60 px-1.5 py-0.5 text-[10px] text-muted-foreground">
                                                        Komentar
                                                    </span>
                                                    {bubble.is_own && (
                                                        <span className="inline-flex items-center gap-1 rounded-full border border-emerald-500/30 bg-emerald-500/10 px-1.5 py-0.5 text-[10px] text-emerald-700 dark:text-emerald-400">
                                                            <ShieldCheck className="size-3" /> akun sendiri
                                                        </span>
                                                    )}
                                                    {bubble.is_other_party && (
                                                        <span className="inline-flex items-center rounded-full border border-slate-400/40 bg-slate-500/10 px-1.5 py-0.5 text-[10px] text-slate-700 dark:text-slate-300">
                                                            Pihak lain
                                                        </span>
                                                    )}
                                                    {bubble.target_username && (
                                                        <span className="text-muted-foreground inline-flex items-center gap-1 text-[10px]">
                                                            untuk @{bubble.target_username}
                                                            {bubble.target_ticket_number && bubble.target_ticket_url ? (
                                                                <a
                                                                    href={bubble.target_ticket_url}
                                                                    className="text-primary underline hover:opacity-80"
                                                                >
                                                                    (tiket {bubble.target_ticket_number})
                                                                </a>
                                                            ) : null}
                                                        </span>
                                                    )}
                                                    {bubble.ig_deleted_at && (
                                                        <span className="inline-flex items-center rounded-full border border-red-500/30 bg-red-500/10 px-1.5 py-0.5 text-[10px] text-red-700 dark:text-red-400">
                                                            Dihapus di Instagram
                                                        </span>
                                                    )}
                                                    {bubble.is_current && <span className="text-muted-foreground text-[11px]">(dibuka)</span>}
                                                </div>

                                                {bubble.reply_to ? <QuotePreview quote={bubble.reply_to} onJump={jumpToAnchor} /> : null}

                                                <div
                                                    className={cn(
                                                        'flex max-w-full items-end gap-1.5',
                                                        reporterSide ? 'flex-row-reverse' : 'flex-row',
                                                    )}
                                                >
                                                    <div
                                                        className={cn(
                                                            'text-foreground w-fit max-w-full rounded-2xl border px-4 py-2.5 text-sm leading-relaxed break-words whitespace-pre-wrap [overflow-wrap:anywhere]',
                                                            reporterSide ? 'rounded-tr-sm' : 'rounded-tl-sm',
                                                            bubble.is_current || bubble.is_current_reporter
                                                                ? 'border-pink-500/40 bg-pink-500/10 ring-1 ring-pink-500/20 dark:bg-pink-500/15'
                                                                : bubble.target_username
                                                                  ? 'bg-secondary/60 text-secondary-foreground opacity-75'
                                                                  : 'bg-secondary text-secondary-foreground',
                                                        )}
                                                    >
                                                        {splitTextWithMentions(bubble.content).map((seg, segIdx) =>
                                                            seg.isMention ? (
                                                                <span key={segIdx} className="font-semibold text-blue-600 dark:text-blue-400">
                                                                    {seg.text}
                                                                </span>
                                                            ) : (
                                                                <span key={segIdx}>{seg.text}</span>
                                                            ),
                                                        )}
                                                    </div>
                                                    {actionMenu}
                                                </div>

                                                {bubble.created_at ? (
                                                    <span
                                                        className={cn(
                                                            'text-muted-foreground px-1 text-[11px]',
                                                            reporterSide ? 'text-right' : 'text-left',
                                                        )}
                                                    >
                                                        {formatFullDate(bubble.created_at)}
                                                    </span>
                                                ) : null}
                                            </div>
                                        </div>
                                    </SwipeableRow>
                                </div>
                            );
                        }

                        const { response } = item;
                        const canReplyResponse = Boolean(canReply && !readOnly && !isCompleted && !response.is_system && onReplyToTarget);
                        const normalizedResponseUsername = response.ig_username ? response.ig_username.replace(/^@+/, '').trim() : '';
                        const targetResponseUsername =
                            response.is_reporter && normalizedResponseUsername !== '' ? normalizedResponseUsername : null;
                        const isDmResponse =
                            response.channel_type === 'dm' ||
                            response.source === 'instagram_dm' ||
                            response.source === 'instagram_dm_direct' ||
                            response.source === 'facebook_dm' ||
                            response.source === 'facebook_dm_direct';
                        const triggerResponseReply = () =>
                            onReplyToTarget?.({
                                kind: 'response',
                                id: response.id,
                                authorLabel: targetResponseUsername ? `@${targetResponseUsername}` : response.user_name,
                                username: targetResponseUsername,
                                excerpt: response.message,
                                channelType: isDmResponse ? 'dm' : 'comment',
                                replyChannels: response.reply_channels ?? null,
                                dmAlreadySent: response.dm_already_sent ?? false,
                                createdAt: response.sent_at ?? response.created_at ?? null,
                            });

                        return (
                            <div key={item.anchorId} ref={isLast ? lastItemRef : undefined}>
                                <SwipeableRow
                                    anchorId={item.anchorId}
                                    highlighted={highlightedId === item.anchorId}
                                    canSwipe={canReplyResponse}
                                    reporterSide={reporterSide}
                                    onSwipeReply={triggerResponseReply}
                                >
                                    {response.reply_to ? (
                                        <div className={cn('mb-1 flex w-full', reporterSide ? 'justify-end' : 'justify-start')}>
                                            <div className="min-w-0 max-w-[85%] sm:max-w-[min(70%,600px)]">
                                                <QuotePreview quote={response.reply_to} onJump={jumpToAnchor} />
                                            </div>
                                        </div>
                                    ) : null}

                                    <div className="relative">
                                        <TicketResponseItem
                                            response={response}
                                            showOriginal={showOriginal}
                                            onToggle={onToggle}
                                            onPreviewAttachment={onPreviewAttachment}
                                            resendUrl={
                                                canResend &&
                                                !response.is_internal &&
                                                (response.email_status === 'failed' || response.email_status === 'bounced') &&
                                                getResendUrl
                                                    ? getResendUrl(response)
                                                    : undefined
                                            }
                                            resendSocialUrl={
                                                !readOnly && !response.is_internal && response.social_delivery?.status === 'failed' && getResendSocialUrl
                                                    ? getResendSocialUrl(response)
                                                    : undefined
                                            }
                                            resendSocialUrlFor={getResendSocialUrlFor}
                                            canDeliverInternal={!readOnly && !isCompleted && canDeliverInternal}
                                            deliverInternalUrl={
                                                !readOnly && !isCompleted && canDeliverInternal && response.is_internal && getDeliverInternalUrl
                                                    ? getDeliverInternalUrl(response)
                                                    : undefined
                                            }
                                            deliveryTargetLabel={deliveryTargetLabel}
                                            reporterName={reporterName}
                                            youtubeConnected={youtubeConnected}
                                            socialPlatform={socialPlatform}
                                            reporterEmail={reporterEmail}
                                            onJumpToAnchor={jumpToAnchor}
                                        />

                                        {canReplyResponse && (
                                            <div
                                                className={cn(
                                                    '-mt-2 mb-2 flex items-center gap-0.5 px-1 opacity-100 transition-opacity sm:opacity-0 sm:group-hover:opacity-100 sm:focus-within:opacity-100',
                                                    reporterSide ? 'justify-end' : 'justify-start',
                                                )}
                                            >
                                                <TooltipProvider>
                                                    <Tooltip>
                                                        <TooltipTrigger asChild>
                                                            <Button
                                                                type="button"
                                                                size="icon"
                                                                variant="ghost"
                                                                className="size-7"
                                                                aria-label={`Balas ${response.user_name}`}
                                                                onClick={triggerResponseReply}
                                                            >
                                                                <Reply className="size-3.5" />
                                                            </Button>
                                                        </TooltipTrigger>
                                                        <TooltipContent>
                                                            <p>Balas</p>
                                                        </TooltipContent>
                                                    </Tooltip>
                                                </TooltipProvider>

                                                <DropdownMenu>
                                                    <DropdownMenuTrigger asChild>
                                                        <Button
                                                            type="button"
                                                            size="icon"
                                                            variant="ghost"
                                                            className="size-7"
                                                            aria-label="Opsi pesan"
                                                        >
                                                            <MoreVertical className="size-3.5" />
                                                        </Button>
                                                    </DropdownMenuTrigger>
                                                    <DropdownMenuContent align={reporterSide ? 'end' : 'start'}>
                                                        {onForwardToComposer ? (
                                                            <DropdownMenuItem
                                                                onClick={() =>
                                                                    onForwardToComposer(`> ${response.user_name}: "${response.message}"\n\n`)
                                                                }
                                                            >
                                                                <Forward className="mr-2 size-3.5" />
                                                                Salin ke komposer sebagai kutipan
                                                            </DropdownMenuItem>
                                                        ) : null}
                                                        {!response.is_internal ? (
                                                            <DropdownMenuItem
                                                                onClick={() => openForwardAsInternal(response.user_name, response.message)}
                                                            >
                                                                <Lock className="mr-2 size-3.5" />
                                                                Jadikan catatan internal
                                                            </DropdownMenuItem>
                                                        ) : null}
                                                    </DropdownMenuContent>
                                                </DropdownMenu>
                                            </div>
                                        )}
                                    </div>
                                </SwipeableRow>
                            </div>
                        );
                    })}
                </div>
            )}

            {!readOnly && !showReplyForm && onToggleReply && (
                <div className="pt-1">
                    {isCompleted ? (
                        <TooltipProvider>
                            <Tooltip>
                                <TooltipTrigger asChild>
                                    <span className="inline-flex w-full sm:w-auto">
                                        <Button type="button" variant="outline" className="w-full sm:w-auto" disabled>
                                            <MessageSquareReply className="mr-2 size-4" />
                                            Balas
                                        </Button>
                                    </span>
                                </TooltipTrigger>
                                <TooltipContent>
                                    <p>Laporan sudah selesai dan tidak dapat dibalas lagi</p>
                                </TooltipContent>
                            </Tooltip>
                        </TooltipProvider>
                    ) : (
                        <Button type="button" onClick={onToggleReply} className="w-full sm:w-auto">
                            <MessageSquareReply className="mr-2 size-4" />
                            Balas
                        </Button>
                    )}
                </div>
            )}

            {footerExtra}

            <Dialog open={forwardInternalOpen} onOpenChange={setForwardInternalOpen}>
                <DialogContent className="sm:max-w-lg">
                    <DialogHeader>
                        <DialogTitle>Simpan sebagai catatan internal?</DialogTitle>
                        <DialogDescription>
                            Kutipan ini hanya akan tersimpan di riwayat internal petugas dan tidak pernah dikirim ke Instagram atau email pelapor.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="space-y-1.5">
                        <Label htmlFor="forward-internal-text">Isi catatan internal</Label>
                        <Textarea
                            id="forward-internal-text"
                            rows={4}
                            value={forwardInternalText}
                            onChange={(e) => {
                                setForwardInternalText(e.target.value);
                                if (forwardInternalError) {
                                    setForwardInternalError(null);
                                }
                            }}
                            disabled={savingForward}
                        />
                        {forwardInternalError ? (
                            <p role="alert" className="text-destructive text-xs">
                                {forwardInternalError}
                            </p>
                        ) : null}
                    </div>
                    <DialogFooter className="gap-2">
                        <Button type="button" variant="outline" onClick={() => setForwardInternalOpen(false)} disabled={savingForward}>
                            Batal
                        </Button>
                        <Button type="button" onClick={submitForwardInternal} disabled={savingForward || forwardInternalText.trim() === ''}>
                            {savingForward ? (
                                <>
                                    <LoaderCircle className="mr-1.5 size-4 animate-spin" />
                                    Menyimpan...
                                </>
                            ) : (
                                <>
                                    <Lock className="mr-1.5 size-4" />
                                    Simpan Catatan Internal
                                </>
                            )}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </div>
    );
}
