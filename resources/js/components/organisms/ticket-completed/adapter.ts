import type { TicketListEntry } from '@/components/organisms/ticket-list/types';
import { type TicketItem } from '@/types/completed-reports';

export function toTicketListEntry(ticket: TicketItem, routePrefix: string): TicketListEntry {
    const title =
        ticket.title && ticket.title.trim().length > 0
            ? ticket.title
            : ticket.content && ticket.content.trim().length > 0
              ? ticket.content.trim().length > 60
                  ? ticket.content.trim().slice(0, 60) + '...'
                  : ticket.content.trim()
              : ticket.ticket_number;

    return {
        id: ticket.id,
        ticket_number: ticket.ticket_number,
        display_title: title,
        content: ticket.content,
        classification: ticket.classification,
        status: ticket.status,
        channel: ticket.channel,
        created_at: ticket.completed_at ?? ticket.updated_at ?? ticket.created_at,
        reporter_name: ticket.reporter_name,
        show_href: route(`${routePrefix}.completed-reports.show`, { ticketNumber: ticket.ticket_number }),
        is_flagged: ticket.is_flagged,
        flag_note: ticket.flag_note,
        flagged_by_name: ticket.flagged_by_name,
        tandai_route: route(`${routePrefix}.completed-reports.tandai`, ticket.ticket_number),
        is_read: null,
        is_pengawasan: ticket.is_pengawasan,
        recently_answered_by: null,
        has_profanity: ticket.has_profanity,
        closed_reason: ticket.closed_reason ?? null,
        is_expired: ticket.is_expired ?? false,
        has_ever_expired: ticket.has_ever_expired ?? false,
        expired_at: ticket.expired_at ?? null,
        sla_waiting_for: ticket.sla_waiting_for ?? null,
        sla_waiting_label: ticket.sla_waiting_label ?? null,
        sla_deadline_at: ticket.sla_deadline_at ?? null,
        sla_remaining_seconds: ticket.sla_remaining_seconds ?? null,
        sla_remaining_label: ticket.sla_remaining_label ?? null,
    };
}

export { mapCompletedReportsToDetailData } from '@/components/organisms/ticket-detail/adapters';
