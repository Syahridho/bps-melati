import { router } from '@inertiajs/react';
import { useCallback, useEffect, useRef, useState } from 'react';

import { useTicketRealtime } from '@/hooks/use-ticket-realtime';
import type { ShowProps, Status, TicketResponseItem } from '@/types/incoming-reports';

const EMAIL_POLL_INTERVAL = 4000;
const EMAIL_POLL_MAX = 2 * 60 * 1000;

interface Options {
    ticket: ShowProps['ticket'];
    user: { id: number; name: string };
    showReplyForm: boolean;
    onCompleted: () => void;
}

export function useTicketLive({ ticket, user, showReplyForm, onCompleted }: Options) {
    const [responses, setResponses] = useState<TicketResponseItem[]>(ticket.responses);
    const [status, setStatus] = useState<Status>(ticket.status);
    const [completedAt, setCompletedAt] = useState<string | null>(ticket.completed_at ?? null);
    const [rating, setRating] = useState<number | null>(ticket.rating ?? null);
    const [version, setVersion] = useState<number>(ticket.version ?? 0);
    const [assignedTo, setAssignedTo] = useState<number | null>(ticket.assigned_to ?? null);
    const [assignedToName, setAssignedToName] = useState<string | null>(ticket.assigned_to_name ?? null);
    const [assignmentMode, setAssignmentMode] = useState(ticket.assignment_mode);
    const [highlightLast, setHighlightLast] = useState(false);
    const [pendingNotice, setPendingNotice] = useState<string | null>(null);

    // sinkron dengan props dari server
    useEffect(() => {
        setResponses(ticket.responses);
        setStatus(ticket.status);
        setCompletedAt(ticket.completed_at ?? null);
        setRating(ticket.rating ?? null);
        setVersion(ticket.version ?? 0);
        setAssignedTo(ticket.assigned_to ?? null);
        setAssignedToName(ticket.assigned_to_name ?? null);
        setAssignmentMode(ticket.assignment_mode);
    }, [ticket]);

    // polling selama ada email atau balasan media sosial berstatus pending (maks 2 menit)
    const hasPendingDelivery = responses.some((r) => r.email_status === 'pending' || r.social_delivery?.status === 'pending');
    useEffect(() => {
        if (!hasPendingDelivery) return;

        const startedAt = Date.now();
        const interval = setInterval(() => {
            if (Date.now() - startedAt >= EMAIL_POLL_MAX) {
                clearInterval(interval);
                return;
            }
            router.reload({ only: ['ticket'] });
        }, EMAIL_POLL_INTERVAL);

        return () => clearInterval(interval);
    }, [hasPendingDelivery]);

    // catat jumlah balasan saat form dibuka, untuk notifikasi balasan baru
    const responseCountRef = useRef(responses.length);
    responseCountRef.current = responses.length;
    const responsesAtFormOpen = useRef(responses.length);

    useEffect(() => {
        if (showReplyForm) {
            responsesAtFormOpen.current = responseCountRef.current;
            setPendingNotice(null);
        }
    }, [showReplyForm]);

    // scroll ke balasan terakhir
    const lastItemRef = useRef<HTMLDivElement>(null);
    useEffect(() => {
        if (highlightLast) lastItemRef.current?.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    }, [highlightLast, responses.length]);

    const handleIncomingResponse = useCallback((response: TicketResponseItem) => {
        setResponses((prev) => {
            const exists = prev.some((r) => r.id === response.id);
            const updatedPrev =
                response.source_response_id != null
                    ? prev.map((r) =>
                          r.id === response.source_response_id
                              ? {
                                    ...r,
                                    delivered_at: r.delivered_at ?? response.sent_at ?? response.created_at ?? new Date().toISOString(),
                                    delivered_by: r.delivered_by ?? response.user_name,
                                    delivery_state: 'sent' as const,
                                }
                              : r,
                      )
                    : prev;

            return exists ? updatedPrev : [...updatedPrev, response];
        });

        setHighlightLast(true);
        window.setTimeout(() => setHighlightLast(false), 2000);

        setPendingNotice((current) =>
            responsesAtFormOpen.current >= responseCountRef.current ? current : `Ada balasan baru dari ${response.user_name}.`,
        );
    }, []);

    const realtime = useTicketRealtime({
        ticketId: ticket.id,
        currentUserId: user.id,
        currentUserName: user.name,
        initialVersion: version,
        onResponse: handleIncomingResponse,
        onEmailStatusUpdate: (event) => {
            setResponses((prev) =>
                prev.map((r) =>
                    r.id === event.response_id
                        ? {
                              ...r,
                              email_status: event.email_status as TicketResponseItem['email_status'],
                              email_sent_at: event.email_sent_at ?? null,
                              email_failed_at: event.email_failed_at ?? null,
                              email_error: event.email_error ?? null,
                              delivery_state: event.delivery_state ?? r.delivery_state,
                          }
                        : r,
                ),
            );
        },
        onSocialStatusUpdate: (event) => {
            setResponses((prev) =>
                prev.map((r) =>
                    r.id === event.response_id
                        ? {
                              ...r,
                              social_delivery: event.social_delivery,
                              delivery_state: event.delivery_state ?? r.delivery_state,
                          }
                        : r,
                ),
            );
        },
        onStatusChange: (nextStatus, nextVersion, event) => {
            setStatus(nextStatus);
            setVersion((prev) => Math.max(prev, nextVersion));
            // Klaim operator lain: tombol Ambil Tiket berubah menjadi PIC X tanpa reload.
            if ('assigned_to' in event) {
                setAssignedTo(event.assigned_to ?? null);
                setAssignedToName(event.assigned_to_name ?? null);
            }
            if ('assignment_mode' in event && event.assignment_mode) {
                setAssignmentMode(event.assignment_mode);
            }
        },
        onCompleted: (eventCompletedAt, eventRating) => {
            setCompletedAt(eventCompletedAt ?? new Date().toISOString());
            setRating(eventRating ?? null);
            setPendingNotice(null);
            onCompleted();
        },
    });

    return {
        responses,
        status,
        completedAt,
        rating,
        assignedTo,
        assignedToName,
        assignmentMode,
        pendingNotice,
        lastItemRef,
        viewers: realtime.viewers,
        typingNames: realtime.typingNames,
        broadcastTyping: realtime.broadcastTyping,
        liveVersion: realtime.version,
    };
}
