import { EmailStatusBadge } from '@/components/atoms/email-status-badge';
import { SocialPlatformIcon, socialPlatformLabel, type SocialPlatform } from '@/components/atoms/social-platform-icon';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { Tooltip, TooltipContent, TooltipProvider, TooltipTrigger } from '@/components/ui/tooltip';
import { formatFileSize, formatFullDate, isImageMime, isPdfMime, responseTypeLabel, responseTypeVariant } from '@/lib/incoming-reports-utils';
import { splitTextWithMentions } from '@/lib/social-reply-tags';
import { cn } from '@/lib/utils';
import { router, useForm } from '@inertiajs/react';
import {
    AlertTriangle,
    ArrowDown,
    CheckCircle2,
    Clock,
    CornerDownRight,
    Download,
    ExternalLink,
    FileText,
    ImageIcon,
    LoaderCircle,
    Lock,
    Paperclip,
    RefreshCw,
    Send,
    TimerOff,
    XCircle,
} from 'lucide-react';
import { useRef, useState } from 'react';
import { toast } from 'sonner';
import { TicketAttachmentItem, TicketResponseEntry } from './types';

export interface TicketResponseItemProps {
    response: TicketResponseEntry;
    showOriginal?: boolean;
    onToggle?: () => void;
    onPreviewAttachment: (attachment: TicketAttachmentItem, list?: TicketAttachmentItem[]) => void;
    resendUrl?: string;
    resendSocialUrl?: string;
    resendSocialUrlFor?: (responseId: number) => string;
    canDeliverInternal?: boolean;
    deliverInternalUrl?: string;
    deliveryTargetLabel?: string;
    reporterName?: string | null;
    youtubeConnected?: boolean | null;
    socialPlatform?: string | null;
    reporterEmail?: string;
    onJumpToAnchor?: (anchorId: string) => void;
}

export function TicketResponseItem({
    response,
    showOriginal = false,
    // onToggle,
    onPreviewAttachment,
    resendUrl,
    resendSocialUrl,
    resendSocialUrlFor,
    canDeliverInternal = false,
    deliverInternalUrl,
    deliveryTargetLabel = 'Pelapor',
    reporterName,
    youtubeConnected = null,
    socialPlatform = null,
    reporterEmail,
    onJumpToAnchor,
}: TicketResponseItemProps) {
    const dateSource = response.sent_at || response.created_at;
    const isSystem = response.is_system === true;
    const isReporter = response.is_reporter === true;
    const isInternal = response.is_internal === true;
    const showEmailWarning = !isInternal && (response.email_status === 'failed' || response.email_status === 'bounced');
    const socialDelivery = !isReporter && !isInternal ? response.social_delivery : null;
    const showCommentWarning = socialDelivery?.status === 'failed' || socialDelivery?.status === 'stuck';
    const showDmWarning = socialDelivery?.dm_status === 'failed';
    const deliveredResponse = isInternal ? (response.delivered_response ?? null) : null;
    const deliveredNeedsResend = deliveredResponse?.status === 'failed' || deliveredResponse?.status === 'stuck';
    const [resendingSocial, setResendingSocial] = useState(false);
    const [resendConfirming, setResendConfirming] = useState(false);
    const [deliverDialogOpen, setDeliverDialogOpen] = useState(false);
    const [deliverBody, setDeliverBody] = useState(response.source_flagged ? '' : response.message);
    const [deliverError, setDeliverError] = useState<string | null>(null);
    const [delivering, setDelivering] = useState(false);
    const deliveringRef = useRef(false);

    const canShowDeliverButton = isInternal && !isSystem && !isReporter && canDeliverInternal && Boolean(deliverInternalUrl) && !response.delivered_at;

    const openDeliverDialog = () => {
        // Catatan yang terdeteksi berisi teks sistem tidak dijadikan nilai awal.
        setDeliverBody(response.source_flagged ? '' : response.message);
        setDeliverError(null);
        deliveringRef.current = false;
        setDeliverDialogOpen(true);
    };

    const handleDeliverSubmit = async () => {
        if (!deliverInternalUrl || delivering || deliveringRef.current || deliverBody.trim() === '') {
            return;
        }
        deliveringRef.current = true;
        setDelivering(true);
        setDeliverError(null);

        try {
            const res = await fetch(deliverInternalUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-XSRF-TOKEN': readXsrfToken(),
                },
                body: JSON.stringify({ body: deliverBody }),
            });

            const payload = (await res.json().catch(() => ({}))) as {
                message?: string;
                errors?: Record<string, string[] | string>;
                data?: { response_id?: number; status?: string | null };
            };

            if (res.ok) {
                toast.success(payload.message ?? 'Tanggapan dijadwalkan dikirim ke pelapor.');
                setDeliverDialogOpen(false);
                router.reload({ only: ['ticket', 'can', 'replyDelivery', 'youtubeConnected', 'flash', 'delivery_health'] });

                return;
            }

            if (res.status === 409) {
                // Catatan sudah pernah dikirim: jelaskan status tanggapan hasil kirimnya.
                setDeliverError(payload.message ?? 'Catatan internal ini sudah pernah dikirim ke pelapor.');

                return;
            }

            if (res.status === 422) {
                const fieldError = payload.errors?.body;
                const message = Array.isArray(fieldError) ? fieldError[0] : fieldError;
                setDeliverError(typeof message === 'string' ? message : (payload.message ?? 'Isi tanggapan belum valid.'));

                return;
            }

            setDeliverError(payload.message ?? 'Gagal mengirim catatan internal. Silakan coba lagi.');
        } catch {
            setDeliverError('Tidak dapat menghubungi server. Periksa koneksi lalu coba lagi.');
        } finally {
            deliveringRef.current = false;
            setDelivering(false);
        }
    };

    const doResendSocial = (url: string, payload: { channel?: 'comment' | 'dm' | 'both' } = {}) => {
        if (resendingSocial) {
            return;
        }

        setResendingSocial(true);
        router.post(
            url,
            payload,
            {
                preserveScroll: true,
                onSuccess: () => {
                    toast.success('Balasan dijadwalkan untuk dikirim ulang.');
                    setResendConfirming(false);
                },
                onError: () => toast.error('Gagal menjadwalkan pengiriman ulang.'),
                onFinish: () => setResendingSocial(false),
            },
        );
    };

    // const canShowOriginal = Boolean(response.has_profanity && response.message_original != null);

    const displayMessage = showOriginal && response.message_original ? response.message_original : response.message;

    return (
        <div id={`response-${response.id}`} className={cn('mb-4 flex w-full scroll-mt-24', isReporter ? 'justify-end' : 'justify-start')}>
            <div
                className={cn(
                    'flex w-full min-w-0 flex-col gap-1.5',
                    isReporter ? 'items-end' : 'items-start',
                )}
            >
                {/* Bagian Atas: Nama & Badge (DI LUAR BUBBLE) */}
                <div className={cn('flex max-w-[85%] flex-wrap items-center gap-2 px-1 sm:max-w-[min(70%,600px)]', isReporter ? 'justify-end' : 'justify-start')}>
                    <span className={cn('text-foreground text-sm font-medium', isSystem && 'text-muted-foreground')}>
                        {isSystem && <TimerOff className="mr-1 inline size-3.5" />}
                        {response.user_name}
                    </span>
                    {isReporter && response.is_other_party && (
                        <Badge
                            variant="outline"
                            className="h-4 border-slate-400/40 bg-slate-500/10 px-1.5 py-0 text-[10px] text-slate-700 dark:text-slate-300"
                        >
                            Pihak lain
                        </Badge>
                    )}
                    {!isReporter && (
                        <>
                            <Badge variant={responseTypeVariant(response.type)} className="h-4 px-1.5 py-0 text-[10px]">
                                {isSystem ? 'Otomatis' : responseTypeLabel(response.type)}
                            </Badge>
                            {isInternal && (
                                <Badge
                                    variant="outline"
                                    className="h-4 border-amber-500/50 bg-amber-500/10 px-1.5 py-0 text-[10px] text-amber-800 dark:text-amber-300"
                                >
                                    <Lock className="mr-0.5 size-2.5" />
                                    Internal
                                </Badge>
                            )}
                            {(response.channel_type === 'dm' ||
                                response.source === 'instagram_dm' ||
                                response.source === 'instagram_dm_direct' ||
                                response.source === 'facebook_dm' ||
                                response.source === 'facebook_dm_direct') && (
                                <Badge
                                    variant="outline"
                                    className="h-4 border-fuchsia-500/40 bg-fuchsia-500/10 px-1.5 py-0 text-[10px] text-fuchsia-700 dark:text-fuchsia-300"
                                >
                                    DM
                                </Badge>
                            )}
                            {!(
                                response.channel_type === 'dm' ||
                                response.source === 'instagram_dm' ||
                                response.source === 'instagram_dm_direct'
                            ) &&
                                !isInternal &&
                                !isSystem &&
                                (isReporter || Boolean(response.social_delivery) || Boolean(response.is_from_ig_direct)) && (
                                    <Badge variant="outline" className="text-muted-foreground h-4 px-1.5 py-0 text-[10px]">
                                        Komentar
                                    </Badge>
                                )}
                            {(response.is_from_ig_direct || response.source === 'instagram_direct') && (
                                <Badge
                                    variant="outline"
                                    className="h-4 border-pink-500/40 bg-pink-500/10 px-1.5 py-0 text-[10px] text-pink-700 dark:text-pink-300"
                                >
                                    Dibalas langsung dari Instagram
                                </Badge>
                            )}
                            {response.ig_deleted_at && (
                                <Badge
                                    variant="outline"
                                    className="h-4 border-red-500/40 bg-red-500/10 px-1.5 py-0 text-[10px] text-red-700 dark:text-red-300"
                                >
                                    Dihapus di Instagram
                                </Badge>
                            )}
                            {response.is_other_ticket && response.target_username && (
                                <span className="text-muted-foreground inline-flex items-center gap-1 text-[10px]">
                                    untuk @{response.target_username}
                                    {response.target_ticket_number && response.target_ticket_url ? (
                                        <a href={response.target_ticket_url} className="text-primary underline hover:opacity-80">
                                            (tiket {response.target_ticket_number})
                                        </a>
                                    ) : null}
                                </span>
                            )}
                        </>
                    )}
                </div>

                {/* Label target balasan Administrator */}
                {!isReporter && !isInternal && !isSystem && response.reply_target_username && (
                    response.reply_to?.anchor_id && onJumpToAnchor ? (
                        <button
                            type="button"
                            onClick={() => onJumpToAnchor(response.reply_to!.anchor_id)}
                            className="text-muted-foreground hover:text-foreground inline-flex items-center gap-1 px-1 text-xs transition-colors"
                            title="Lihat pesan yang dibalas"
                        >
                            <CornerDownRight className="size-3 shrink-0" />
                            <span>Membalas @{response.reply_target_username}</span>
                        </button>
                    ) : (
                        <div className="text-muted-foreground inline-flex items-center gap-1 px-1 text-xs">
                            <CornerDownRight className="size-3 shrink-0" />
                            <span>Membalas @{response.reply_target_username}</span>
                        </div>
                    )
                )}

                {/* Bagian Tengah: Bubble Pesan */}
                <div className={cn('flex w-full max-w-[85%] items-end gap-2 sm:max-w-[min(70%,600px)]', isReporter ? 'justify-end' : 'justify-start', 'flex-wrap sm:flex-nowrap')}>
                    <div
                        className={cn(
                            'w-fit max-w-full rounded-2xl px-4 py-2.5 text-sm leading-relaxed break-words whitespace-pre-wrap [overflow-wrap:anywhere]',
                            isSystem
                                ? 'bg-muted text-muted-foreground border border-dashed italic'
                                : isInternal
                                  ? 'text-foreground max-h-60 overflow-y-auto rounded-tl-sm border border-dashed border-amber-500/50 bg-amber-500/10 dark:bg-amber-500/15 dark:text-amber-100'
                                  : isReporter
                                    ? 'bg-secondary text-secondary-foreground rounded-tr-sm'
                                    : response.is_other_ticket
                                      ? 'bg-primary/70 text-primary-foreground rounded-tl-sm opacity-80 shadow-sm'
                                      : 'bg-primary text-primary-foreground rounded-tl-sm shadow-sm',
                        )}
                    >
                        {splitTextWithMentions(displayMessage).map((seg, idx) =>
                            seg.isMention ? (
                                <span
                                    key={idx}
                                    className={cn(
                                        'font-semibold',
                                        !isReporter && !isInternal && !isSystem
                                            ? 'underline decoration-current/40 underline-offset-2'
                                            : 'text-blue-600 dark:text-blue-400',
                                    )}
                                >
                                    {seg.text}
                                </span>
                            ) : (
                                <span key={idx}>{seg.text}</span>
                            ),
                        )}
                    </div>
                    {canShowDeliverButton ? (
                        <TooltipProvider>
                            <Tooltip>
                                <TooltipTrigger asChild>
                                    <Button
                                        type="button"
                                        size="icon"
                                        variant="outline"
                                        aria-label="Kirim ke pelapor"
                                        onClick={openDeliverDialog}
                                        className="size-8 shrink-0"
                                    >
                                        <Send className="size-3.5" />
                                    </Button>
                                </TooltipTrigger>
                                <TooltipContent>
                                    <p>Kirim ke pelapor</p>
                                </TooltipContent>
                            </Tooltip>
                        </TooltipProvider>
                    ) : null}
                </div>

                {/* Penanda catatan internal yang sudah dikirim ke pelapor. */}
                {isInternal && response.delivered_at ? (
                    <div className="mt-1 w-full rounded-md border border-emerald-500/30 bg-emerald-500/10 px-3 py-2 text-xs text-emerald-800 dark:text-emerald-300">
                        <div className="flex flex-wrap items-center gap-2">
                            <CheckCircle2 className="size-3.5 shrink-0" />
                            <span className="min-w-0">
                                Sudah dikirim ke pelapor
                                {response.delivered_by ? ` oleh ${response.delivered_by}` : ''} · {formatFullDate(response.delivered_at)}
                            </span>
                            {deliveredResponse ? (
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="ghost"
                                    className="h-6 gap-1 px-1.5 text-[10px]"
                                    onClick={() =>
                                        document.getElementById(`response-${deliveredResponse.id}`)?.scrollIntoView({ behavior: 'smooth', block: 'center' })
                                    }
                                >
                                    <ArrowDown className="size-3" />
                                    Lihat tanggapan
                                </Button>
                            ) : null}
                            {deliveredResponse ? (
                                <span
                                    className={cn(
                                        'rounded px-1.5 py-0.5 text-[10px] font-medium',
                                        deliveredNeedsResend
                                            ? 'bg-red-500/15 text-red-700 dark:text-red-300'
                                            : 'bg-emerald-500/15 text-emerald-700 dark:text-emerald-300',
                                    )}
                                >
                                    {deliveryStatusLabel(deliveredResponse.status)}
                                </span>
                            ) : null}
                        </div>

                        {deliveredNeedsResend && deliveredResponse?.error ? (
                            <p className="mt-1 text-red-700 dark:text-red-400">{deliveredResponse.error}</p>
                        ) : null}

                        {deliveredNeedsResend && deliveredResponse && deliveredResponse.platform && resendSocialUrlFor ? (
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                disabled={resendingSocial}
                                className="bg-background mt-2 h-7 gap-1.5 text-[11px]"
                                onClick={() => doResendSocial(resendSocialUrlFor(deliveredResponse.id))}
                            >
                                <RefreshCw className={cn('size-3', resendingSocial && 'animate-spin')} />
                                {resendingSocial ? 'Mengirim...' : 'Kirim ulang hasil kirim'}
                            </Button>
                        ) : null}
                    </div>
                ) : null}

                {/* Bagian Bawah: Lampiran (Jika Ada) */}
                {response.attachments && response.attachments.length > 0 && (
                    <div className={cn('mt-1 flex max-w-[85%] flex-wrap gap-2 sm:max-w-[min(70%,600px)]', isReporter ? 'justify-end' : 'justify-start')}>
                        {response.attachments.map((att) => (
                            <div key={att.id} className="bg-background flex items-center rounded-md border shadow-sm">
                                <button
                                    type="button"
                                    onClick={() => onPreviewAttachment(att, response.attachments)}
                                    className="hover:bg-accent flex min-w-0 items-center gap-1.5 rounded-l-md py-1.5 pr-1.5 pl-2 text-xs transition-colors"
                                >
                                    {isImageMime(att.mime_type, att.original_name) ? (
                                        <ImageIcon className="size-3 shrink-0 text-blue-500" />
                                    ) : isPdfMime(att.mime_type, att.original_name) ? (
                                        <FileText className="size-3 shrink-0 text-red-500" />
                                    ) : (
                                        <Paperclip className="text-muted-foreground size-3 shrink-0" />
                                    )}
                                    <span className="text-foreground max-w-[150px] truncate">{att.original_name}</span>
                                    {att.size ? <span className="text-muted-foreground text-[10px]">{formatFileSize(att.size)}</span> : null}
                                </button>
                                <a
                                    href={att.url}
                                    download
                                    aria-label={`Unduh ${att.original_name}`}
                                    title="Unduh lampiran"
                                    className="text-muted-foreground hover:text-foreground hover:bg-accent shrink-0 rounded-r-md border-l p-1.5 transition-colors"
                                >
                                    <Download className="size-3.5" />
                                </a>
                            </div>
                        ))}
                    </div>
                )}

                {/* Bagian Paling Bawah: Tanggal & Status (DI LUAR BUBBLE) */}
                {dateSource && (
                    <div
                        className={cn(
                            'text-muted-foreground flex w-full flex-wrap items-center gap-x-2 gap-y-1 px-1 text-[11px]',
                            isReporter ? 'justify-end' : 'justify-start',
                        )}
                    >
                        <span className="shrink-0 whitespace-nowrap">{formatFullDate(dateSource)}</span>
                        {response.email_status && !isReporter && !isInternal && (
                            <>
                                <span aria-hidden="true" className="hidden shrink-0 sm:inline">
                                    •
                                </span>
                                <EmailStatusBadge
                                    status={response.email_status}
                                    sentAt={response.email_sent_at}
                                    failedAt={response.email_failed_at}
                                    error={response.email_error}
                                />
                            </>
                        )}
                        {isInternal && response.delivered_at ? (
                            <>
                                <span aria-hidden="true" className="hidden shrink-0 sm:inline">
                                    •
                                </span>
                                <Badge
                                    variant="outline"
                                    className="h-5 shrink-0 gap-1 whitespace-nowrap border-emerald-500/30 bg-emerald-500/10 px-1.5 py-0 text-[10px] font-medium text-emerald-700 dark:text-emerald-400"
                                    title={`Dikirim ${formatFullDate(response.delivered_at)}${response.delivered_by ? ` oleh ${response.delivered_by}` : ''}`}
                                >
                                    <CheckCircle2 className="size-3" />
                                    Sudah dikirim ke pelapor
                                </Badge>
                            </>
                        ) : null}
                        {socialDelivery && (
                            <>
                                {socialDelivery.reply_channel !== 'dm' && (
                                    <>
                                        <span aria-hidden="true" className="hidden shrink-0 sm:inline">
                                            •
                                        </span>
                                        <SocialDeliveryBadge delivery={socialDelivery} />
                                        {socialDelivery.platform === 'facebook' && socialDelivery.tag_mode && (
                                            <SocialFacebookTagBadge delivery={socialDelivery} />
                                        )}
                                    </>
                                )}
                                {socialDelivery.dm_status && (socialDelivery.reply_channel === 'dm' || socialDelivery.reply_channel === 'both') && (
                                    <>
                                        <span aria-hidden="true" className="hidden shrink-0 sm:inline">
                                            •
                                        </span>
                                        <SocialDmDeliveryBadge delivery={socialDelivery} />
                                    </>
                                )}
                                {socialDelivery.status === 'sent' && socialDelivery.external_url ? (
                                    <a
                                        href={socialDelivery.external_url}
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        className="text-primary inline-flex shrink-0 items-center gap-1 whitespace-nowrap text-[11px] hover:underline"
                                    >
                                        Lihat di YouTube
                                        <ExternalLink className="size-2.5" />
                                    </a>
                                ) : null}
                            </>
                        )}
                    </div>
                )}

                {/* Peringatan Email Gagal */}
                {showEmailWarning && (
                    <div className="mt-1 w-full max-w-[85%] space-y-2 rounded-md border border-amber-500/30 bg-amber-500/10 px-3 py-2 sm:max-w-[min(28rem,100%)]">
                        <div className="flex items-start gap-2 text-xs text-amber-700 dark:text-amber-400">
                            <AlertTriangle className="mt-0.5 size-3.5 shrink-0" />
                            <span>
                                Pelapor kemungkinan tidak menerima balasan ini. Hubungi pelapor lewat kanal lain (telepon/WhatsApp), atau perbarui
                                email pelapor dan kirim ulang.
                            </span>
                        </div>
                        {resendUrl && <ResendForm url={resendUrl} currentEmail={reporterEmail ?? ''} />}
                    </div>
                )}

                {/* Peringatan Pengiriman Media Sosial Macet/Gagal */}
                {showCommentWarning && socialDelivery && (
                    <div className="mt-1 w-full max-w-[85%] space-y-2 rounded-md border border-red-500/30 bg-red-500/10 px-3 py-2 sm:max-w-[min(28rem,100%)]">
                        <div className="flex items-start gap-2 text-xs text-red-700 dark:text-red-400">
                            <XCircle className="mt-0.5 size-3.5 shrink-0" />
                            <span>
                                {socialDelivery.status === 'stuck'
                                    ? `Belum diproses lebih dari 2 menit. Pastikan queue worker berjalan.`
                                    : `Gagal mengirim ke ${socialPlatformLabel(socialDelivery.platform)}: ${
                                          socialDelivery.last_error_message || 'Terjadi kesalahan saat mengirim balasan.'
                                      }`}
                            </span>
                        </div>

                        {resendSocialUrl &&
                            (resendConfirming ? (
                                <div className="flex flex-wrap items-center gap-2">
                                    <span className="text-xs text-red-700 dark:text-red-400">Kirim ulang sekarang?</span>
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="outline"
                                        disabled={resendingSocial}
                                        className="bg-background h-8 gap-1.5 text-xs"
                                        onClick={() => doResendSocial(resendSocialUrl, { channel: 'comment' })}
                                    >
                                        <RefreshCw className={cn('size-3', resendingSocial && 'animate-spin')} />
                                        {resendingSocial ? 'Mengirim...' : 'Ya, kirim ulang'}
                                    </Button>
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="ghost"
                                        disabled={resendingSocial}
                                        className="h-8 text-xs"
                                        onClick={() => setResendConfirming(false)}
                                    >
                                        Batal
                                    </Button>
                                </div>
                            ) : (
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    disabled={resendingSocial}
                                    className="bg-background h-8 gap-1.5 text-xs"
                                    onClick={() => setResendConfirming(true)}
                                >
                                    <RefreshCw className="size-3" />
                                    Kirim ulang
                                </Button>
                            ))}
                    </div>
                )}

                {showDmWarning && socialDelivery && (
                    <div className="mt-1 w-full max-w-[85%] space-y-2 rounded-md border border-red-500/30 bg-red-500/10 px-3 py-2 sm:max-w-[min(28rem,100%)]">
                        <div className="flex items-start gap-2 text-xs text-red-700 dark:text-red-400">
                            <XCircle className="mt-0.5 size-3.5 shrink-0" />
                            <div className="space-y-0.5">
                                <p>
                                    Gagal mengirim DM {socialPlatformLabel(socialDelivery.platform)}:{' '}
                                    {socialDelivery.dm_error_message || 'Terjadi kesalahan saat mengirim DM.'}
                                </p>
                                {response.resent_via_comment ? (
                                    <Badge
                                        variant="outline"
                                        className="mt-1 h-4 border-emerald-500/40 bg-emerald-500/10 px-1.5 py-0 text-[10px] text-emerald-700 dark:text-emerald-400"
                                    >
                                        Dikirim ulang lewat komentar
                                    </Badge>
                                ) : (
                                    <p className="text-muted-foreground text-[11px]">Balas di komentar jika DM tidak dapat dikirim.</p>
                                )}
                            </div>
                        </div>

                        {resendSocialUrl && (
                            <div className="flex flex-wrap items-center gap-2">
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    disabled={resendingSocial}
                                    className="bg-background h-8 gap-1.5 text-xs"
                                    onClick={() => doResendSocial(resendSocialUrl, { channel: 'dm' })}
                                >
                                    <RefreshCw className={cn('size-3', resendingSocial && 'animate-spin')} />
                                    {resendingSocial ? 'Mengirim...' : 'Kirim ulang DM'}
                                </Button>
                                {socialDelivery.reply_channel === 'dm' && socialDelivery.status === 'skipped' && !response.resent_via_comment && (
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="outline"
                                        disabled={resendingSocial}
                                        className="bg-background h-8 gap-1.5 text-xs"
                                        onClick={() => doResendSocial(resendSocialUrl, { channel: 'comment' })}
                                    >
                                        <Send className="size-3" />
                                        Balas di komentar
                                    </Button>
                                )}
                            </div>
                        )}
                    </div>
                )}
            </div>

            <Dialog open={deliverDialogOpen} onOpenChange={setDeliverDialogOpen}>
                <DialogContent className="sm:max-w-lg">
                    <DialogHeader>
                        <DialogTitle>Kirim ke pelapor?</DialogTitle>
                        <DialogDescription>
                            Catatan internal asli tetap tersimpan. Sistem akan membuat tanggapan baru yang dikirim ke{' '}
                            <span className="text-foreground font-medium">{reporterName || 'Pelapor'}</span> melalui{' '}
                            <span className="text-foreground font-medium">{deliveryTargetLabel}</span>.
                        </DialogDescription>
                    </DialogHeader>

                    <div className="space-y-3">
                        {socialPlatform === 'youtube' && youtubeConnected === false ? (
                            <div
                                role="alert"
                                className="flex items-start gap-2 rounded-md border border-amber-500/40 bg-amber-500/10 px-3 py-2 text-xs text-amber-800 dark:text-amber-300"
                            >
                                <AlertTriangle className="mt-0.5 size-4 shrink-0" />
                                <span>
                                    YouTube belum terhubung, hubungi admin. Tanggapan tetap akan disimpan dengan status gagal dan dapat dikirim ulang
                                    setelah YouTube terhubung.
                                </span>
                            </div>
                        ) : null}

                        {response.source_flagged ? (
                            <div
                                role="alert"
                                className="flex items-start gap-2 rounded-md border border-amber-500/40 bg-amber-500/10 px-3 py-2 text-xs text-amber-800 dark:text-amber-300"
                            >
                                <AlertTriangle className="mt-0.5 size-4 shrink-0" />
                                <span>Catatan ini tampak berisi teks sistem. Tulis jawaban baru untuk pelapor.</span>
                            </div>
                        ) : null}

                        <div className="space-y-1.5">
                            <Label htmlFor={`deliver-body-${response.id}`}>Isi tanggapan untuk pelapor</Label>
                            <Textarea
                                id={`deliver-body-${response.id}`}
                                rows={5}
                                placeholder="Tulis jawaban yang akan dikirim ke pelapor..."
                                value={deliverBody}
                                onChange={(e) => {
                                    setDeliverBody(e.target.value);
                                    if (deliverError) {
                                        setDeliverError(null);
                                    }
                                }}
                                disabled={delivering}
                                className="text-sm"
                            />
                            {deliverError ? (
                                <p role="alert" className="text-destructive text-xs">
                                    {deliverError}
                                </p>
                            ) : null}
                        </div>
                    </div>

                    <DialogFooter className="gap-2">
                        <Button type="button" variant="outline" onClick={() => setDeliverDialogOpen(false)} disabled={delivering}>
                            Batal
                        </Button>
                        <Button type="button" onClick={handleDeliverSubmit} disabled={delivering || deliverBody.trim() === ''}>
                            {delivering ? (
                                <>
                                    <LoaderCircle className="mr-1.5 size-4 animate-spin" />
                                    Mengirim...
                                </>
                            ) : (
                                <>
                                    <Send className="mr-1.5 size-4" />
                                    Kirim ke pelapor
                                </>
                            )}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </div>
    );
}

function ResendForm({ url, currentEmail }: { url: string; currentEmail: string }) {
    const { data, setData, post, processing, errors } = useForm({
        reporter_email: currentEmail,
    });

    return (
        <form
            onSubmit={(e) => {
                e.preventDefault();
                post(url, { preserveScroll: true });
            }}
            className="flex flex-wrap items-start gap-2"
        >
            <div className="min-w-[14rem] flex-1">
                <Input
                    type="email"
                    placeholder="Email pelapor baru"
                    value={data.reporter_email}
                    onChange={(e) => setData('reporter_email', e.target.value)}
                    className="bg-background h-8 text-xs"
                />
                {errors.reporter_email && <p className="text-destructive mt-1 text-[10px]">{errors.reporter_email}</p>}
            </div>
            <Button type="submit" size="sm" variant="outline" disabled={processing} className="bg-background h-8 gap-1.5 text-xs">
                <RefreshCw className={cn('size-3', processing && 'animate-spin')} />
                Kirim ulang email
            </Button>
        </form>
    );
}

function SocialDeliveryBadge({ delivery }: { delivery: NonNullable<TicketResponseEntry['social_delivery']> }) {
    const label = socialPlatformLabel(delivery.platform);
    const platform = (
        delivery.platform === 'instagram' || delivery.platform === 'facebook' || delivery.platform === 'youtube' ? delivery.platform : 'instagram'
    ) as SocialPlatform;

    if (delivery.status === 'sent') {
        return (
            <Badge
                variant="outline"
                className="h-5 shrink-0 gap-1 whitespace-nowrap border-emerald-500/30 bg-emerald-500/10 px-1.5 py-0 text-[10px] font-medium text-emerald-700 dark:text-emerald-400"
            >
                <SocialPlatformIcon platform={platform} className="size-3" />
                <CheckCircle2 className="size-3" />
                Terkirim ke {label}
            </Badge>
        );
    }

    if (delivery.status === 'stuck') {
        return (
            <Badge
                variant="outline"
                title="Belum diproses lebih dari 2 menit. Pastikan queue worker berjalan."
                className="h-5 shrink-0 gap-1 whitespace-nowrap border-amber-500/40 bg-amber-500/10 px-1.5 py-0 text-[10px] font-medium text-amber-800 dark:text-amber-300"
            >
                <SocialPlatformIcon platform={platform} className="size-3" />
                <TimerOff className="size-3" />
                Macet
            </Badge>
        );
    }

    if (delivery.status === 'failed') {
        return (
            <Badge
                variant="outline"
                className="h-5 shrink-0 gap-1 whitespace-nowrap border-red-500/30 bg-red-500/10 px-1.5 py-0 text-[10px] font-medium text-red-700 dark:text-red-400"
            >
                <SocialPlatformIcon platform={platform} className="size-3" />
                <XCircle className="size-3" />
                Gagal ke {label}
            </Badge>
        );
    }

    if (delivery.status === 'skipped') {
        return (
            <Badge variant="outline" className="text-muted-foreground h-5 shrink-0 gap-1 whitespace-nowrap px-1.5 py-0 text-[10px] font-medium">
                <SocialPlatformIcon platform={platform} className="size-3" />
                Dilewati ({label})
            </Badge>
        );
    }

    return (
        <Badge
            variant="outline"
            className="h-5 shrink-0 gap-1 whitespace-nowrap border-amber-500/30 bg-amber-500/10 px-1.5 py-0 text-[10px] font-medium text-amber-700 dark:text-amber-400"
        >
            <SocialPlatformIcon platform={platform} className="size-3" />
            {delivery.status === 'pending' || delivery.status === 'sending' ? (
                <LoaderCircle className="size-3 animate-spin" />
            ) : (
                <Clock className="size-3" />
            )}
            {delivery.status === 'sending' ? 'Mengirim' : 'Menunggu'} ({label})
        </Badge>
    );
}

function SocialFacebookTagBadge({ delivery }: { delivery: NonNullable<TicketResponseEntry['social_delivery']> }) {
    if (delivery.tag_mode === 'real') {
        return (
            <Badge
                variant="outline"
                className="h-5 shrink-0 whitespace-nowrap border-blue-500/30 bg-blue-500/10 px-1.5 py-0 text-[10px] font-medium text-blue-700 dark:text-blue-300"
            >
                Tag aktif
            </Badge>
        );
    }

    if (delivery.tag_mode === 'text_only') {
        return (
            <Badge
                variant="outline"
                title={delivery.tag_error_message ?? 'Tag akun Facebook tidak tersedia atau ditolak Meta; dikirim sebagai teks @Nama.'}
                className="h-5 shrink-0 whitespace-nowrap border-amber-500/30 bg-amber-500/10 px-1.5 py-0 text-[10px] font-medium text-amber-800 dark:text-amber-300"
            >
                Hanya teks @Nama (bukan notifikasi)
            </Badge>
        );
    }

    if (delivery.tag_mode === 'none' && delivery.tag_requested) {
        return (
            <Badge
                variant="outline"
                title={delivery.tag_error_message ?? 'Dikirim tanpa tag pelapor.'}
                className="text-muted-foreground h-5 shrink-0 whitespace-nowrap px-1.5 py-0 text-[10px] font-medium"
            >
                Tanpa tag
            </Badge>
        );
    }

    return null;
}

function SocialDmDeliveryBadge({ delivery }: { delivery: NonNullable<TicketResponseEntry['social_delivery']> }) {
    const label = socialPlatformLabel(delivery.platform);
    const platform = (
        delivery.platform === 'instagram' || delivery.platform === 'facebook' || delivery.platform === 'youtube' ? delivery.platform : 'instagram'
    ) as SocialPlatform;

    if (delivery.dm_status === 'sent') {
        return (
            <Badge
                variant="outline"
                title={delivery.dm_message_id ? `Message ID: ${delivery.dm_message_id}` : undefined}
                className="h-5 shrink-0 gap-1 whitespace-nowrap border-emerald-500/30 bg-emerald-500/10 px-1.5 py-0 text-[10px] font-medium text-emerald-700 dark:text-emerald-400"
            >
                <SocialPlatformIcon platform={platform} className="size-3" />
                <CheckCircle2 className="size-3" />
                DM terkirim ({label})
            </Badge>
        );
    }

    if (delivery.dm_status === 'failed') {
        return (
            <Badge
                variant="outline"
                className="h-5 shrink-0 gap-1 whitespace-nowrap border-red-500/30 bg-red-500/10 px-1.5 py-0 text-[10px] font-medium text-red-700 dark:text-red-400"
            >
                <SocialPlatformIcon platform={platform} className="size-3" />
                <XCircle className="size-3" />
                DM gagal ({label})
            </Badge>
        );
    }

    return (
        <Badge
            variant="outline"
            className="h-5 shrink-0 gap-1 whitespace-nowrap border-amber-500/30 bg-amber-500/10 px-1.5 py-0 text-[10px] font-medium text-amber-700 dark:text-amber-400"
        >
            <SocialPlatformIcon platform={platform} className="size-3" />
            {delivery.dm_status === 'pending' || delivery.dm_status === 'sending' ? (
                <LoaderCircle className="size-3 animate-spin" />
            ) : (
                <Clock className="size-3" />
            )}
            {delivery.dm_status === 'sending' ? 'Mengirim DM' : 'Menunggu DM'} ({label})
        </Badge>
    );
}

function deliveryStatusLabel(status?: string | null): string {
    switch (status) {
        case 'sent':
            return 'Terkirim';
        case 'failed':
            return 'Gagal';
        case 'stuck':
            return 'Macet';
        case 'sending':
            return 'Sedang dikirim';
        case 'skipped':
            return 'Dilewati';
        case 'pending':
            return 'Menunggu';
        default:
            return 'Tercatat';
    }
}

function readXsrfToken(): string {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);

    return match ? decodeURIComponent(match[1]) : '';
}
