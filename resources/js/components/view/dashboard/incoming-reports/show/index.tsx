import CompletedStamp from '@/components/atoms/completed-stamp';
import { extractSocialPlatform } from '@/components/atoms/social-platform-icon';
import { AttachmentPreviewDialog } from '@/components/molecules/attachment-preview-dialog';
import { type DeliveryFilterValue } from '@/components/molecules/delivery-filter-tabs';
import { IncomingReportsPresenceBar } from '@/components/molecules/incoming-reports-presence-bar';
import { TicketFlagButton } from '@/components/molecules/ticket-flag-button';
import { IncomingReportsDeleteDialog } from '@/components/organisms/incoming-reports/incoming-reports-delete-dialog';
import { IncomingReportsEditDialog } from '@/components/organisms/incoming-reports/incoming-reports-edit-dialog';
import { IncomingReportsReplyForm } from '@/components/organisms/incoming-reports/incoming-reports-reply-form';
import { TicketAssignmentBadges } from '@/components/organisms/incoming-reports/ticket-assignment-badges';
import { TicketAssignmentHistory } from '@/components/organisms/incoming-reports/ticket-assignment-history';
import { TicketClaimButton } from '@/components/organisms/incoming-reports/ticket-claim-button';
import { TicketReassignDialog } from '@/components/organisms/incoming-reports/ticket-reassign-dialog';
import { mapIncomingReportsToDetailData } from '@/components/organisms/ticket-detail/adapters';
import { buildTicketInfoFields } from '@/components/organisms/ticket-detail/info-fields';
import SensorToggleButton from '@/components/organisms/ticket-detail/sensor-toggle-button';
import { SupervisionToggle } from '@/components/organisms/ticket-detail/supervision-toggle';
import { TicketAttachments } from '@/components/organisms/ticket-detail/ticket-attachments';
import { TicketContentCard } from '@/components/organisms/ticket-detail/ticket-content-card';
import { TicketDetailHeader } from '@/components/organisms/ticket-detail/ticket-detail-header';
import { TicketDetailLayout } from '@/components/organisms/ticket-detail/ticket-detail-layout';
import { TicketEditDeleteActions } from '@/components/organisms/ticket-detail/ticket-edit-delete-actions';
import { TicketInfoGrid } from '@/components/organisms/ticket-detail/ticket-info-grid';
import { TicketResponseHistory } from '@/components/organisms/ticket-detail/ticket-response-history';
import { type TimelineReplyTarget, UnifiedChatTimeline } from '@/components/organisms/ticket-detail/unified-chat-timeline';
import { Button } from '@/components/ui/button';
import { Separator } from '@/components/ui/separator';
import { useAttachmentPreviewItem } from '@/hooks/use-attachment-preview-item';
import { useFlashMessage } from '@/hooks/use-flash-message';
import { useNavContext } from '@/hooks/use-nav-context';
import { useTicketEditDelete } from '@/hooks/use-ticket-edit-delete';
import { useTicketLive } from '@/hooks/use-ticket-live';
import { resolveTicketPermissions } from '@/lib/ticket-permissions';
import { type ReplyConflict, type ShowProps } from '@/types/incoming-reports';
import { router, usePage } from '@inertiajs/react';
import { RefreshCw, UserRoundCog } from 'lucide-react';
import { useEffect, useState } from 'react';
import { toast } from 'sonner';

export default function ShowIncomingReportsView() {
    const {
        auth,
        ticket,
        can,
        flash,
        assignableOperators = [],
        assignmentLogs = [],
        activeAssignmentMode = 'free',
        replyDelivery,
        privateReply = null,
        replyChannels = null,
        youtubeConnected = null,
        instagramThread = null,
    } = usePage<ShowProps>().props;
    const routePrefix = auth.user.role === 'admin' ? 'dashboard.admin' : 'dashboard.operator';

    const back = useNavContext();
    const perms = resolveTicketPermissions(can, auth.user.role);

    const [showReplyForm, setShowReplyForm] = useState(false);
    const [replyBubble, setReplyBubble] = useState<{ id: number; username: string | null } | null>(null);
    const [replyTarget, setReplyTarget] = useState<TimelineReplyTarget | null>(null);
    const [forwardedQuote, setForwardedQuote] = useState<{ text: string; key: number } | null>(null);
    const [showOriginal, setShowOriginal] = useState(false);
    const [isReassignOpen, setIsReassignOpen] = useState(false);
    const [syncingThread, setSyncingThread] = useState(false);
    const [deliveryFilter, setDeliveryFilter] = useState<DeliveryFilterValue>('all');
    const [conflict, setConflict] = useState<ReplyConflict | null>(flash?.conflict ?? null);

    useEffect(() => {
        setDeliveryFilter('all');
    }, [ticket.id]);
    const toggleOriginal = () => setShowOriginal((prev) => !prev);

    const handleSyncThread = () => {
        if (syncingThread) {
            return;
        }

        router.post(
            route(`${routePrefix}.incoming-reports.sync-thread`, { ticket: ticket.id }),
            {},
            {
                preserveScroll: true,
                onStart: () => setSyncingThread(true),
                onFinish: () => setSyncingThread(false),
            },
        );
    };

    const preview = useAttachmentPreviewItem();
    const flashMessage = useFlashMessage(flash?.success);
    const editDelete = useTicketEditDelete(ticket, routePrefix, { routeSegment: 'incoming-reports', noun: 'Laporan' });

    const live = useTicketLive({
        ticket,
        user: auth.user,
        showReplyForm,
        onCompleted: () => {
            setShowReplyForm(false);
            flashMessage.show('Pelapor menandai laporan ini selesai.');
            toast.info('Pelapor menyelesaikan laporan ini', {
                description: 'Status berubah menjadi Selesai. Balasan baru tidak dapat dikirim.',
            });
        },
    });

    useEffect(() => {
        if (flash?.conflict) {
            setConflict(flash.conflict);
            setShowReplyForm(true);
        }
    }, [flash?.conflict]);

    const detailData = mapIncomingReportsToDetailData({
        ...ticket,
        status: live.status,
        completed_at: live.completedAt,
        assigned_to: live.assignedTo,
        assigned_to_name: live.assignedToName,
        responses: live.responses,
    });

    const currentBubble = instagramThread?.bubbles.find((bubble) => bubble.is_current) ?? null;
    const threadUsernames = (instagramThread?.bubbles ?? [])
        .filter((bubble) => !bubble.is_own && bubble.username)
        .map((bubble) => bubble.username as string)
        .filter((username, index, all) => all.indexOf(username) === index);

    const openReplyForm = () => {
        if (showReplyForm) {
            setShowReplyForm(false);

            return;
        }

        const defaultUsername = currentBubble?.is_own ? null : (currentBubble?.username ?? null);
        setReplyBubble({
            id: currentBubble?.id ?? ticket.id,
            username: defaultUsername,
        });
        setReplyTarget(
            currentBubble
                ? {
                      kind: 'ticket',
                      id: currentBubble.id,
                      authorLabel: `@${currentBubble.username ?? 'pelapor'}`,
                      username: defaultUsername,
                      excerpt: currentBubble.content,
                  }
                : null,
        );
        setShowReplyForm(true);
    };

    const handleTimelineReply = (target: TimelineReplyTarget) => {
        if (target.kind === 'ticket') {
            setReplyBubble({ id: target.id, username: target.username });
        }
        setReplyTarget(target);
        setShowReplyForm(true);
    };

    const handleForwardToComposer = (quoteText: string) => {
        setForwardedQuote({ text: quoteText, key: Date.now() });
        setShowReplyForm(true);
    };

    const hasResponAwal =
        live.responses.some((r) => r.type === 'respon_awal') ||
        live.status === 'respon_awal' ||
        live.status === 'respon_substantif' ||
        live.status === 'selesai';

    const previewAttachment = (att: Parameters<typeof preview.preview>[0]) => preview.preview(att, detailData.attachments);

    return (
        <TicketDetailLayout
            ticketNumber={ticket.ticket_number}
            backHref={back.backHref}
            backLabel={back.backLabel}
            successMessage={flashMessage.message}
            headerActions={
                <TicketFlagButton
                    ticket={ticket}
                    tandaiRoute={route(`${routePrefix}.incoming-reports.tandai`, ticket.ticket_number)}
                    variant="badge-button"
                />
            }
            dialogs={
                <>
                    {perms.edit && (
                        <IncomingReportsEditDialog
                            open={editDelete.editOpen}
                            onOpenChange={editDelete.setEditOpen}
                            ticket={ticket}
                            data={editDelete.form.data}
                            setData={editDelete.form.setData}
                            errors={editDelete.form.errors}
                            processing={editDelete.form.processing}
                            onSubmit={editDelete.submitEdit}
                        />
                    )}

                    {perms.delete && (
                        <IncomingReportsDeleteDialog
                            open={editDelete.deleteOpen}
                            onOpenChange={editDelete.setDeleteOpen}
                            ticket={ticket}
                            isDeleting={editDelete.deleting}
                            onConfirm={editDelete.confirmDelete}
                        />
                    )}

                    {perms.reassign && (
                        <TicketReassignDialog
                            open={isReassignOpen}
                            onOpenChange={setIsReassignOpen}
                            ticketId={ticket.id}
                            currentPicId={ticket.assigned_to ?? null}
                            currentPicName={ticket.assigned_to_name ?? null}
                            operators={assignableOperators}
                        />
                    )}

                    <AttachmentPreviewDialog item={preview.item} items={preview.items} onClose={preview.close} />
                </>
            }
        >
            <div className="bg-card rounded-lg border">
                <TicketDetailHeader
                    ticketNumber={detailData.ticket_number}
                    classification={detailData.classification}
                    status={detailData.status}
                    createdAt={detailData.created_at}
                    autoCloseAt={detailData.auto_close_at}
                    isPengawasan={detailData.is_pengawasan}
                    pengawasanAt={detailData.pengawasan_at}
                    pengawasanByName={detailData.pengawasan_by_name}
                    kadarPengawasanDays={detailData.kadar_pengawasan_days}
                    badges={
                        <>
                            <TicketAssignmentBadges
                                assignedToName={detailData.assigned_to_name}
                                assignmentMode={activeAssignmentMode}
                                recordedAssignmentMode={ticket.assignment_mode}
                                alwaysShowMode
                                isOrphaned={detailData.is_orphaned}
                            />
                            {detailData.parent_ticket ? (
                                <a
                                    href={detailData.parent_ticket.url}
                                    className="border-primary/30 bg-primary/10 text-primary hover:bg-primary/15 inline-flex shrink-0 items-center gap-1 whitespace-nowrap rounded-full border px-2.5 py-0.5 text-xs font-medium transition-colors"
                                >
                                    Lanjutan dari {detailData.parent_ticket.ticket_number}
                                </a>
                            ) : null}
                            {detailData.creation_reason ? (
                                <span className="border-border bg-muted/60 text-muted-foreground inline-flex max-w-full items-center rounded-full border px-2.5 py-0.5 text-[11px]">
                                    {detailData.creation_reason}
                                </span>
                            ) : null}
                        </>
                    }
                    actions={
                        <>
                            {perms.claim && !live.assignedTo && <TicketClaimButton ticketId={ticket.id} />}
                            {perms.reassign && (
                                <Button type="button" variant="outline" onClick={() => setIsReassignOpen(true)} className="gap-2">
                                    <UserRoundCog className="size-4" />
                                    Ubah PIC
                                </Button>
                            )}
                            {detailData.has_any_profanity && <SensorToggleButton showOriginal={showOriginal} onToggle={toggleOriginal} />}
                            <SupervisionToggle
                                ticketNumber={detailData.ticket_number}
                                isPengawasan={detailData.is_pengawasan}
                                disabled={live.status === 'selesai'}
                                kadarPengawasanDays={detailData.kadar_pengawasan_days}
                                classificationDefaultDays={detailData.classification_default_days}
                                updateRoute={route(`${routePrefix}.incoming-reports.pengawasan`, {
                                    ticketNumber: detailData.ticket_number,
                                })}
                            />
                            <TicketEditDeleteActions
                                canEdit={perms.edit}
                                canDelete={perms.delete}
                                onEdit={() => editDelete.setEditOpen(true)}
                                onDelete={() => editDelete.setDeleteOpen(true)}
                            />
                        </>
                    }
                />

                <Separator />

                <TicketInfoGrid fields={buildTicketInfoFields(detailData)} />

                {(live.status === 'selesai' && live.completedAt) ||
                (detailData.has_been_completed && (detailData.first_completed_at || detailData.completed_at)) ? (
                    <CompletedStamp
                        completedAt={(live.completedAt || detailData.first_completed_at || detailData.completed_at) as string}
                        rating={live.rating}
                        reopened={live.status !== 'selesai' && Boolean(detailData.has_been_completed)}
                        firstCompletedAt={detailData.first_completed_at}
                        lastReopenedAt={detailData.last_reopened_at}
                        reopenCount={detailData.reopen_count ?? 0}
                    />
                ) : null}

                <TicketContentCard
                    title={detailData.title}
                    content={detailData.content}
                    hasProfanity={detailData.has_profanity}
                    titleOriginal={detailData.title_original}
                    contentOriginal={detailData.content_original}
                    showOriginal={showOriginal}
                    onToggle={toggleOriginal}
                />

                <TicketAttachments attachments={detailData.attachments} onPreview={previewAttachment} />
            </div>

            {perms.viewAssignmentHistory && <TicketAssignmentHistory logs={assignmentLogs} />}

            {instagramThread && ((instagramThread.related_tickets?.length ?? 0) > 0 || instagramThread.last_official_reply) ? (
                <div className="bg-card rounded-lg border p-4 shadow-xs">
                    <div className="mb-2 flex flex-wrap items-center justify-between gap-2">
                        <h3 className="text-sm font-semibold">Thread terkait</h3>
                        {instagramThread.last_official_reply ? (
                            <span className="text-muted-foreground text-xs">
                                Balasan terakhir akun resmi: <strong className="text-foreground">{instagramThread.last_official_reply.author}</strong>
                                {instagramThread.last_official_reply.sent_at
                                    ? ` · ${new Date(instagramThread.last_official_reply.sent_at).toLocaleString('id-ID', {
                                          day: '2-digit',
                                          month: 'short',
                                          year: 'numeric',
                                          hour: '2-digit',
                                          minute: '2-digit',
                                      })}`
                                    : ''}
                            </span>
                        ) : (
                            <span className="text-muted-foreground text-xs">Belum ada balasan akun resmi di thread ini</span>
                        )}
                    </div>
                    {instagramThread.related_tickets && instagramThread.related_tickets.length > 0 ? (
                        <div className="flex flex-wrap gap-2">
                            {instagramThread.related_tickets.map((rel) => (
                                <a
                                    key={rel.id}
                                    href={rel.url}
                                    className="hover:bg-accent inline-flex max-w-full flex-wrap items-center gap-x-2 gap-y-1 rounded-md border px-2.5 py-1.5 text-xs transition-colors"
                                >
                                    <span className="shrink-0 whitespace-nowrap font-mono font-medium">{rel.ticket_number}</span>
                                    <span className="text-muted-foreground min-w-0 truncate">
                                        {rel.username ? `@${rel.username}` : (rel.reporter_name ?? 'Pelapor')}
                                    </span>
                                    <span className="bg-secondary text-secondary-foreground shrink-0 whitespace-nowrap rounded px-1.5 py-0.5 text-[10px] capitalize">
                                        {rel.status.replace('_', ' ')}
                                    </span>
                                </a>
                            ))}
                        </div>
                    ) : null}
                </div>
            ) : null}

            {instagramThread ? (
                <UnifiedChatTimeline
                    ticketStatus={live.status}
                    hasResponAwal={hasResponAwal}
                    storeResponseUrl={route(`${routePrefix}.incoming-reports.responses.store`, { ticket: ticket.id })}
                    instagramThread={instagramThread}
                    responses={detailData.responses}
                    statusHistories={detailData.status_histories}
                    readOnly={false}
                    showReplyForm={showReplyForm}
                    canReply={Boolean(perms.reply)}
                    canResend={auth.user.role === 'admin'}
                    reporterEmail={ticket.reporter_email ?? ''}
                    onToggleReply={perms.reply ? openReplyForm : undefined}
                    onReplyToTarget={handleTimelineReply}
                    onForwardToComposer={handleForwardToComposer}
                    onPreviewAttachment={previewAttachment}
                    lastItemRef={live.lastItemRef}
                    showDeliveryFilter={Boolean(can?.filter_delivery)}
                    deliveryFilter={deliveryFilter}
                    onDeliveryFilterChange={setDeliveryFilter}
                    headerExtra={
                        <div className="flex flex-wrap items-center gap-2">
                            <IncomingReportsPresenceBar
                                viewers={live.viewers}
                                currentUserId={auth.user.id}
                                typingNames={live.typingNames}
                                className="min-w-0"
                            />
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                className="h-7 gap-1.5 text-xs"
                                onClick={handleSyncThread}
                                disabled={syncingThread}
                            >
                                <RefreshCw className={`h-3.5 w-3.5 ${syncingThread ? 'animate-spin' : ''}`} />
                                {syncingThread ? 'Menyinkronkan...' : 'Sinkronkan thread'}
                            </Button>
                        </div>
                    }
                    getResendUrl={(response) => route('dashboard.admin.incoming-reports.responses.resend', { ticket: ticket.id, response: response.id })}
                    getResendSocialUrl={(response) =>
                        route(`${routePrefix}.incoming-reports.responses.resend-social`, { ticket: ticket.id, response: response.id })
                    }
                    getResendSocialUrlFor={(responseId) =>
                        route(`${routePrefix}.incoming-reports.responses.resend-social`, { ticket: ticket.id, response: responseId })
                    }
                    canDeliverInternal={replyDelivery?.mode === 'deliver'}
                    getDeliverInternalUrl={(response) =>
                        route(`${routePrefix}.incoming-reports.responses.deliver-internal`, { ticket: ticket.id, response: response.id })
                    }
                    deliveryTargetLabel="Instagram"
                    reporterName={ticket.reporter_name}
                    youtubeConnected={youtubeConnected}
                    socialPlatform={extractSocialPlatform(ticket.source_app)}
                    showOriginal={showOriginal}
                    onToggle={toggleOriginal}
                    footerExtra={
                        perms.reply ? (
                            <IncomingReportsReplyForm
                                ticketId={ticket.id}
                                ticketStatus={live.status}
                                expectedVersion={live.liveVersion}
                                hasResponAwal={hasResponAwal}
                                routePrefix={routePrefix}
                                open={showReplyForm && live.status !== 'selesai'}
                                pendingNotice={live.pendingNotice}
                                conflict={conflict}
                                onDismissConflict={() => setConflict(null)}
                                onCancel={() => {
                                    setShowReplyForm(false);
                                    setReplyTarget(null);
                                }}
                                onSuccess={() => {
                                    setShowReplyForm(false);
                                    setReplyBubble(null);
                                    setReplyTarget(null);
                                    setForwardedQuote(null);
                                }}
                                onPreviewFile={preview.preview}
                                onTyping={live.broadcastTyping}
                                currentUserId={auth.user.id}
                                viewers={live.viewers}
                                typingNames={live.typingNames}
                                socialPlatform={extractSocialPlatform(ticket.source_app)}
                                channelType={detailData.channel_type}
                                reporterName={ticket.reporter_name}
                                replyDelivery={replyDelivery}
                                privateReply={privateReply}
                                replyChannels={replyChannels}
                                youtubeConnected={youtubeConnected}
                                replyToTicketId={replyBubble?.id ?? currentBubble?.id ?? ticket.id}
                                replyToUsername={replyBubble?.username ?? currentBubble?.username ?? null}
                                replyTarget={replyTarget}
                                onClearReplyTarget={() => setReplyTarget(null)}
                                forwardedQuote={forwardedQuote}
                                threadUsernames={threadUsernames}
                                maxExtraTags={3}
                            />
                        ) : perms.claim && live.status !== 'selesai' ? (
                            <p className="text-muted-foreground text-sm">
                                {replyDelivery?.reason ?? 'Ambil tiket terlebih dahulu untuk membalas laporan ini.'}
                            </p>
                        ) : !perms.reply &&
                          auth.user.role !== 'admin' &&
                          live.status !== 'selesai' &&
                          Boolean(detailData.assigned_to_name) &&
                          Number(detailData.assigned_to) !== Number(auth.user.id) ? (
                            <p className="text-muted-foreground text-sm">
                                Laporan ini ditangani oleh <span className="text-foreground font-medium">{detailData.assigned_to_name}</span>.
                            </p>
                        ) : live.status === 'selesai' ? (
                            <p className="text-muted-foreground text-xs">
                                Laporan selesai. Jika pelapor bertanya lagi, laporan akan dibuka kembali otomatis.
                            </p>
                        ) : undefined
                    }
                />
            ) : (
                <TicketResponseHistory
                responses={detailData.responses}
                ticketStatus={live.status}
                readOnly={false}
                showReplyForm={showReplyForm}
                canResend={auth.user.role === 'admin'}
                reporterEmail={ticket.reporter_email ?? ''}
                onToggleReply={perms.reply ? openReplyForm : undefined}
                onPreviewAttachment={previewAttachment}
                lastItemRef={live.lastItemRef}
                showDeliveryFilter={Boolean(can?.filter_delivery)}
                deliveryFilter={deliveryFilter}
                onDeliveryFilterChange={setDeliveryFilter}
                headerExtra={
                    <IncomingReportsPresenceBar
                        viewers={live.viewers}
                        currentUserId={auth.user.id}
                        typingNames={live.typingNames}
                        className="min-w-0"
                    />
                }
                getResendUrl={(response) => route('dashboard.admin.incoming-reports.responses.resend', { ticket: ticket.id, response: response.id })}
                getResendSocialUrl={(response) =>
                    route(`${routePrefix}.incoming-reports.responses.resend-social`, { ticket: ticket.id, response: response.id })
                }
                getResendSocialUrlFor={(responseId) =>
                    route(`${routePrefix}.incoming-reports.responses.resend-social`, { ticket: ticket.id, response: responseId })
                }
                canDeliverInternal={replyDelivery?.mode === 'deliver'}
                getDeliverInternalUrl={(response) =>
                    route(`${routePrefix}.incoming-reports.responses.deliver-internal`, { ticket: ticket.id, response: response.id })
                }
                deliveryTargetLabel={
                    extractSocialPlatform(ticket.source_app)
                        ? extractSocialPlatform(ticket.source_app) === 'youtube'
                            ? 'YouTube'
                            : extractSocialPlatform(ticket.source_app) === 'instagram'
                              ? 'Instagram'
                              : 'Facebook'
                        : 'Email'
                }
                reporterName={ticket.reporter_name}
                youtubeConnected={youtubeConnected}
                socialPlatform={extractSocialPlatform(ticket.source_app)}
                showOriginal={showOriginal}
                onToggle={toggleOriginal}
                footerExtra={
                    perms.reply ? (
                        <IncomingReportsReplyForm
                            ticketId={ticket.id}
                            ticketStatus={live.status}
                            expectedVersion={live.liveVersion}
                            hasResponAwal={hasResponAwal}
                            routePrefix={routePrefix}
                            open={showReplyForm && live.status !== 'selesai'}
                            pendingNotice={live.pendingNotice}
                            conflict={conflict}
                            onDismissConflict={() => setConflict(null)}
                            onCancel={() => setShowReplyForm(false)}
                            onSuccess={() => {
                                setShowReplyForm(false);
                                setReplyBubble(null);
                            }}
                            onPreviewFile={preview.preview}
                            onTyping={live.broadcastTyping}
                            currentUserId={auth.user.id}
                            viewers={live.viewers}
                            typingNames={live.typingNames}
                            socialPlatform={extractSocialPlatform(ticket.source_app)}
                            reporterName={ticket.reporter_name}
                            replyDelivery={replyDelivery}
                            privateReply={privateReply}
                            youtubeConnected={youtubeConnected}
                            replyToTicketId={replyBubble?.id ?? currentBubble?.id ?? ticket.id}
                            replyToUsername={replyBubble?.username ?? currentBubble?.username ?? null}
                            threadUsernames={threadUsernames}
                            maxExtraTags={3}
                        />
                    ) : perms.claim && live.status !== 'selesai' ? (
                        <p className="text-muted-foreground text-sm">
                            {replyDelivery?.reason ?? 'Ambil tiket terlebih dahulu untuk membalas laporan ini.'}
                        </p>
                    ) : !perms.reply &&
                      auth.user.role !== 'admin' &&
                      live.status !== 'selesai' &&
                      Boolean(detailData.assigned_to_name) &&
                      Number(detailData.assigned_to) !== Number(auth.user.id) ? (
                        <p className="text-muted-foreground text-sm">
                            Laporan ini ditangani oleh <span className="text-foreground font-medium">{detailData.assigned_to_name}</span>.
                        </p>
                    ) : undefined
                }
                />
            )}
        </TicketDetailLayout>
    );
}
