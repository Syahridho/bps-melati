import { TicketSlaBadge } from '@/components/atoms/ticket-sla-badge';
import { TicketFlagButton } from '@/components/molecules/ticket-flag-button';
import { TicketClaimButton } from '@/components/organisms/incoming-reports/ticket-claim-button';
import type { TicketListEntry } from '@/components/organisms/ticket-list/types';
import { Badge } from '@/components/ui/badge';
import { assignmentModeLabel, classificationLabel, classificationVariant, formatDate, statusLabel } from '@/lib/incoming-reports-utils';
import { cn } from '@/lib/utils';
import { Link, router } from '@inertiajs/react';
import { CheckCircle2, ShieldAlert, UserRound } from 'lucide-react';
import { memo } from 'react';

interface TicketListItemProps {
    ticket: TicketListEntry;
    isPopoverOpen: boolean;
    onPopoverOpenChange: (open: boolean) => void;
    onSelect?: (ticketId: number) => void;
}

export const TicketListItem = memo(function TicketListItem({ ticket, isPopoverOpen, onPopoverOpenChange, onSelect }: TicketListItemProps) {
    const unread = ticket.is_read === false;

    return (
        <div className={cn('group hover:bg-muted/50 transition-colors', unread && 'bg-primary/[0.03]')}>
            <div className="flex gap-2.5 px-3 py-3 sm:gap-3 sm:px-4">
                <Link href={ticket.show_href} className="min-w-0 flex-1" onClick={() => onSelect?.(ticket.id)}>
                    <div className="mb-1">
                        <span className={cn('block truncate text-sm', unread ? 'text-foreground font-semibold' : 'text-foreground font-medium')}>
                            {ticket.display_title}
                        </span>
                    </div>
                    <div className="text-muted-foreground mb-1 flex min-w-0 items-center gap-1.5 text-xs sm:gap-2">
                        {unread && <span className="inline-block size-2 shrink-0 rounded-full bg-blue-500" />}
                        <span className="text-foreground shrink-0 whitespace-nowrap font-medium">{ticket.ticket_number}</span>
                        {ticket.reporter_name && (
                            <>
                                <span className="shrink-0">•</span>
                                <span className="min-w-0 truncate">{ticket.reporter_name}</span>
                            </>
                        )}
                    </div>
                    {/* <p className="text-muted-foreground mb-2 truncate text-xs">{ticket.content}</p> */}
                    <div className="flex flex-wrap items-center gap-1.5">
                        <Badge variant={classificationVariant(ticket.classification)} className="text-[10px]">
                            {classificationLabel(ticket.classification)}
                        </Badge>
                        {ticket.is_pengawasan && (
                            <Badge
                                variant="outline"
                                className="gap-1 border-amber-500/40 bg-amber-500/10 text-[10px] text-amber-700 dark:text-amber-400"
                            >
                                <ShieldAlert className="size-3" />
                                Pengawasan
                            </Badge>
                        )}
                        {ticket.status === 'selesai' ? (
                            <Badge variant="outline" className="gap-1 border-emerald-500/30 bg-emerald-500/10 text-[10px] text-emerald-600">
                                <CheckCircle2 className="size-3" />
                                Selesai
                            </Badge>
                        ) : ticket.status === 'dibuka_kembali' ? (
                            <Badge variant="outline" className="border-amber-500/40 bg-amber-500/10 text-[10px] text-amber-700 dark:text-amber-400">
                                {statusLabel(ticket.status)}
                            </Badge>
                        ) : ticket.status !== 'baru' ? (
                            <Badge variant="outline" className="text-[10px]">
                                {statusLabel(ticket.status)}
                            </Badge>
                        ) : null}
                        <TicketSlaBadge
                            isExpired={ticket.is_expired}
                            hasEverExpired={ticket.has_ever_expired}
                            slaWaitingFor={ticket.sla_waiting_for}
                            slaWaitingLabel={ticket.sla_waiting_label}
                            slaRemainingLabel={ticket.sla_remaining_label}
                            slaDeadlineAt={ticket.sla_deadline_at}
                            status={ticket.status}
                            className="text-[10px]"
                        />
                        <span className="text-muted-foreground text-[10px]">
                            {(ticket.channel === 'Instagram' || ticket.channel === 'Facebook') && ticket.channel_type === 'dm'
                                ? `${ticket.channel} · DM`
                                : ticket.channel}
                        </span>
                        {!ticket.is_read && (ticket.has_dm_responses || ticket.channel_type === 'dm') && (
                            <Badge
                                variant="outline"
                                className="border-fuchsia-500/40 bg-fuchsia-500/10 text-[10px] text-fuchsia-700 dark:text-fuchsia-300"
                            >
                                DM baru
                            </Badge>
                        )}
                        {ticket.assigned_to_name && (
                            <Badge variant="outline" className="gap-1 text-[10px]">
                                <UserRound className="size-3" />
                                PIC: {ticket.assigned_to_name}
                            </Badge>
                        )}
                        {ticket.show_assignment_mode_badge && (
                            <Badge variant="secondary" className="text-[10px]">
                                Mode: {assignmentModeLabel(ticket.assignment_mode)}
                            </Badge>
                        )}
                        {ticket.recently_answered_by && (
                            <Badge variant="outline" className="text-[10px]">
                                dibalas oleh {ticket.recently_answered_by}
                            </Badge>
                        )}
                        {ticket.has_profanity && (
                            <Badge
                                variant="destructive"
                                className="border-destructive/20 bg-destructive/5 text-destructive hover:bg-destructive/10 gap-1 text-[10px]"
                            >
                                Mengandung kata kasar
                            </Badge>
                        )}
                        {(ticket.thread_ticket_count ?? 1) > 1 && (
                            <Badge
                                variant="outline"
                                className="border-pink-500/30 bg-pink-500/10 text-[10px] text-pink-700 dark:text-pink-300"
                            >
                                Thread bersama ({ticket.thread_ticket_count} tiket)
                            </Badge>
                        )}
                    </div>
                </Link>

                {/* Right column: flag button + time (Laporan Masuk reference layout) */}
                <div className="flex shrink-0 flex-col items-end gap-1 pt-1">
                    {ticket.can_claim && <TicketClaimButton ticketId={ticket.id} compact />}

                    {ticket.tandai_route ? (
                        <TicketFlagButton
                            ticket={{
                                ticket_number: ticket.ticket_number,
                                is_flagged: ticket.is_flagged,
                                flag_note: ticket.flag_note,
                                flagged_by_name: ticket.flagged_by_name,
                            }}
                            tandaiRoute={ticket.tandai_route}
                            open={isPopoverOpen}
                            onOpenChange={onPopoverOpenChange}
                            onFlagChange={() => {
                                router.reload({ only: ['counts'] });
                            }}
                            variant="icon"
                        />
                    ) : (
                        /* Placeholder to keep time alignment consistent when flag is disabled */
                        <span className="size-7" />
                    )}
                    <span className="text-muted-foreground mt-1 text-[11px] whitespace-nowrap">{formatDate(ticket.created_at)}</span>
                </div>
            </div>
        </div>
    );
});
