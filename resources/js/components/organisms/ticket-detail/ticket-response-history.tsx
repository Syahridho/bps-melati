import { type DeliveryFilterCounts, DeliveryFilterTabs, type DeliveryFilterValue } from '@/components/molecules/delivery-filter-tabs';
import { Button } from '@/components/ui/button';
import { Tooltip, TooltipContent, TooltipProvider, TooltipTrigger } from '@/components/ui/tooltip';
import { MessageSquare, MessageSquareReply } from 'lucide-react';
import { ReactNode, RefObject, useEffect, useMemo, useRef, useState } from 'react';
import { TicketResponseItem } from './ticket-response-item';
import { TicketAttachmentItem, TicketResponseEntry } from './types';

export interface TicketResponseHistoryProps {
    responses: TicketResponseEntry[];
    ticketStatus?: string;
    readOnly?: boolean;
    headerExtra?: ReactNode;
    footerExtra?: ReactNode;
    showReplyForm?: boolean;
    canResend?: boolean;
    reporterEmail?: string;
    onToggleReply?: () => void;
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

export function TicketResponseHistory({
    responses,
    ticketStatus,
    readOnly = false,
    headerExtra,
    footerExtra,
    showReplyForm = false,
    canResend = false,
    reporterEmail,
    onToggleReply,
    onPreviewAttachment,
    lastItemRef,
    getResendUrl,
    getResendSocialUrl,
    getResendSocialUrlFor,
    canDeliverInternal = false,
    getDeliverInternalUrl,
    deliveryTargetLabel,
    reporterName,
    youtubeConnected = null,
    socialPlatform = null,
    showOriginal = false,
    onToggle,
    showDeliveryFilter = false,
    deliveryFilter = 'all',
    onDeliveryFilterChange,
}: TicketResponseHistoryProps) {
    const isCompleted = ticketStatus === 'selesai';
    const [hiddenNewMessage, setHiddenNewMessage] = useState(false);
    const prevCountRef = useRef(responses.length);

    const counts = useMemo<DeliveryFilterCounts>(() => {
        let pending = 0;
        let sent = 0;
        for (const r of responses) {
            if ((r.delivery_state ?? 'sent') === 'pending') {
                pending++;
            } else {
                sent++;
            }
        }

        return { all: responses.length, pending, sent };
    }, [responses]);

    const visibleResponses = useMemo(() => {
        if (!showDeliveryFilter || deliveryFilter === 'all') {
            return responses;
        }

        return responses.filter((r) => (r.delivery_state ?? 'sent') === deliveryFilter);
    }, [responses, showDeliveryFilter, deliveryFilter]);

    useEffect(() => {
        if (responses.length > prevCountRef.current && showDeliveryFilter && deliveryFilter !== 'all') {
            const latest = responses[responses.length - 1];
            if (latest && (latest.delivery_state ?? 'sent') !== deliveryFilter) {
                setHiddenNewMessage(true);
            }
        }
        prevCountRef.current = responses.length;
    }, [responses, showDeliveryFilter, deliveryFilter]);

    useEffect(() => {
        if (deliveryFilter === 'all') {
            setHiddenNewMessage(false);
        }
    }, [deliveryFilter]);

    return (
        <div className="bg-card space-y-4 rounded-lg border p-4 sm:p-6">
            <div className="space-y-3">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <h3 className="flex items-center gap-2 font-semibold">
                        <MessageSquare className="size-4" />
                        Riwayat Tanggapan({responses.length})
                    </h3>

                    {headerExtra}
                </div>

                {showDeliveryFilter && onDeliveryFilterChange ? (
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <DeliveryFilterTabs value={deliveryFilter} counts={counts} onChange={onDeliveryFilterChange} />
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

            {responses.length === 0 ? (
                <p className="text-muted-foreground text-sm">Belum ada tanggapan untuk laporan ini.</p>
            ) : visibleResponses.length === 0 ? (
                <p className="text-muted-foreground text-sm">
                    {deliveryFilter === 'pending' ? 'Tidak ada pesan yang belum terkirim' : 'Tidak ada pesan yang terkirim'}
                </p>
            ) : (
                <div className="space-y-4">
                    {visibleResponses.map((response, index) => {
                        const isLast = index === visibleResponses.length - 1;

                        return (
                            <div key={response.id} ref={isLast ? lastItemRef : undefined}>
                                <TicketResponseItem
                                    response={response}
                                    showOriginal={showOriginal}
                                    onToggle={onToggle}
                                    onPreviewAttachment={onPreviewAttachment}
                                    resendUrl={
                                        canResend && !response.is_internal && (response.email_status === 'failed' || response.email_status === 'bounced') && getResendUrl
                                            ? getResendUrl(response)
                                            : undefined
                                    }
                                    resendSocialUrl={
                                        !readOnly &&
                                        !response.is_internal &&
                                        (response.social_delivery?.status === 'failed' || response.social_delivery?.status === 'stuck') &&
                                        getResendSocialUrl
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
                                />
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
                                            <MessageSquareReply className="mr-1.5 size-4" />
                                            Balas
                                        </Button>
                                    </span>
                                </TooltipTrigger>
                                <TooltipContent>
                                    <p>Tiket sudah selesai dan tidak dapat dibalas.</p>
                                </TooltipContent>
                            </Tooltip>
                        </TooltipProvider>
                    ) : (
                        <Button type="button" variant="outline" className="w-full sm:w-auto" onClick={onToggleReply}>
                            <MessageSquareReply className="mr-1.5 size-4" />
                            Balas
                        </Button>
                    )}
                </div>
            )}

            {footerExtra}
        </div>
    );
}
