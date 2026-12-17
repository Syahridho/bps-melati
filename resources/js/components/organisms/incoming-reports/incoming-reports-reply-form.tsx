import { SocialPlatformIcon, socialPlatformLabel, type SocialPlatform } from '@/components/atoms/social-platform-icon';
import { ConflictBanner } from '@/components/molecules/incoming-reports-conflict-banner';
import { IncomingReportsPresenceBar } from '@/components/molecules/incoming-reports-presence-bar';
import { InputDataAttachmentField as AttachmentField } from '@/components/molecules/input-data-attachment-field';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { ToggleGroup, ToggleGroupItem } from '@/components/ui/toggle-group';
import { type TimelineReplyTarget } from '@/components/organisms/ticket-detail/unified-chat-timeline';
import { useInputDataAttachments as useAttachments } from '@/hooks/use-input-data-attachments';
import { buildFacebookTagPreview, sanitizeFacebookDisplayName } from '@/lib/social-reply-tags';
import { cn } from '@/lib/utils';
import {
    PresenceMember,
    type PrivateReplyEligibilityInfo,
    type ReplyChannelsInfo,
    type ReplyConflict,
    type ReplyDeliveryInfo,
    type Status,
} from '@/types/incoming-reports';
import { useForm } from '@inertiajs/react';
import { AlertTriangle, CornerDownRight, Info, LoaderCircle, Lock, MessageSquare, Send, X } from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';

const DOUBLE_SUBMIT_WINDOW_MS = 1000;

function newIdempotencyKey(): string {
    return window.crypto.randomUUID();
}

interface ReplyFormProps {
    ticketId: number;
    ticketStatus: Status;
    expectedVersion: number;
    hasResponAwal: boolean;
    routePrefix: string;
    open: boolean;
    /** Balasan baru dari petugas lain yang masuk sebelum pengguna menekan Kirim. */
    pendingNotice: string | null;
    conflict: ReplyConflict | null;
    onDismissConflict: () => void;
    onCancel: () => void;
    onSuccess: () => void;
    onPreviewFile: (file: File, files?: File[]) => void;
    onTyping: () => void;
    viewers?: PresenceMember[];
    currentUserId: number;
    typingNames?: string[] | null | undefined;
    socialPlatform?: SocialPlatform | null;
    channelType?: string | null;
    reporterName?: string | null;
    replyDelivery?: ReplyDeliveryInfo;
    privateReply?: PrivateReplyEligibilityInfo | null;
    replyChannels?: ReplyChannelsInfo | null;
    youtubeConnected?: boolean | null;
    /** Bubble Instagram yang dibalas (ID tiket server, bukan username klien). */
    replyToTicketId?: number | null;
    replyToUsername?: string | null;
    replyTarget?: TimelineReplyTarget | null;
    onClearReplyTarget?: () => void;
    forwardedQuote?: { text: string; key: number } | null;
    threadUsernames?: string[];
    maxExtraTags?: number;
}

export function IncomingReportsReplyForm({
    ticketId,
    ticketStatus,
    expectedVersion,
    hasResponAwal,
    routePrefix,
    open,
    pendingNotice,
    conflict,
    onDismissConflict,
    onCancel,
    onSuccess,
    onPreviewFile,
    onTyping,
    viewers = [],
    currentUserId,
    typingNames,
    socialPlatform = null,
    channelType = null,
    reporterName = null,
    replyDelivery,
    privateReply = null,
    replyChannels = null,
    youtubeConnected = null,
    replyToTicketId = null,
    replyToUsername = null,
    replyTarget = null,
    onClearReplyTarget,
    forwardedQuote = null,
    threadUsernames = [],
    maxExtraTags = 3,
}: ReplyFormProps) {
    const defaultType = hasResponAwal || ticketStatus !== 'baru' ? 'respon_substantif' : 'respon_awal';
    const formRef = useRef<HTMLDivElement>(null);
    const textareaRef = useRef<HTMLTextAreaElement>(null);
    const lastSubmitAt = useRef(0);
    /** Kunci sinkron: mencegah klik ganda walau state `processing` belum sempat berubah. */
    const submittingRef = useRef(false);
    const { handleFileSelection, removeFile } = useAttachments();

    const [idempotencyKey, setIdempotencyKey] = useState(newIdempotencyKey);
    /** true saat pengguna harus mengonfirmasi ulang karena ada balasan dari petugas lain. */
    const [confirming, setConfirming] = useState(false);
    /** true saat pengguna harus meninjau pratinjau balasan yang akan tampil publik. */
    const [socialConfirming, setSocialConfirming] = useState(false);

    const deliveryMode = replyDelivery?.mode ?? 'deliver';
    const isInternalMode = deliveryMode === 'internal';
    const isDisabledMode = deliveryMode === 'disabled';
    const isDmTicket = (socialPlatform === 'instagram' || socialPlatform === 'facebook') && channelType === 'dm';
    const allowSocialSend = Boolean(socialPlatform && !isInternalMode && !isDisabledMode);
    const supportsDmChannel = allowSocialSend && (socialPlatform === 'facebook' || socialPlatform === 'instagram');
    const activeTargetUsername = ((replyTarget ? replyTarget.username : replyToUsername) ?? '').replace(/^@+/, '').trim() || null;
    const activeChannels = replyTarget?.replyChannels ?? replyChannels ?? null;
    const isDmTarget = replyTarget?.channelType === 'dm' || activeChannels?.target_type === 'dm' || isDmTicket;

    const commentAvailable = activeChannels ? activeChannels.comment.available : !isDmTicket;
    const commentReason = activeChannels?.comment.reason ?? null;
    const dmAvailable = activeChannels ? activeChannels.dm.available : supportsDmChannel;
    const dmReason = activeChannels ? activeChannels.dm.reason : (privateReply?.reason ?? null);
    const dmInfo = activeChannels?.dm.info ?? null;
    const dmExpiresAt = activeChannels?.dm.expires_at ?? privateReply?.expires_at ?? null;
    const [nowMs, setNowMs] = useState(() => Date.now());
    useEffect(() => {
        if (!dmExpiresAt) {
            return;
        }
        const timer = window.setInterval(() => setNowMs(Date.now()), 30_000);

        return () => window.clearInterval(timer);
    }, [dmExpiresAt]);

    const dmWindowSummary = (() => {
        if (!dmExpiresAt) {
            return null;
        }
        const expMs = new Date(dmExpiresAt).getTime();
        if (Number.isNaN(expMs)) {
            return null;
        }
        const diffMs = expMs - nowMs;
        const wibLabel = new Date(expMs).toLocaleString('id-ID', {
            timeZone: 'Asia/Jakarta',
            day: '2-digit',
            month: 'short',
            year: 'numeric',
            hour: '2-digit',
            minute: '2-digit',
        });

        if (diffMs <= 0) {
            return {
                tone: 'expired' as const,
                text: `Batas balas DM berakhir pada ${wibLabel} WIB (jendela habis, balasan tetap bisa dicoba).`,
            };
        }

        const totalMinutes = Math.max(1, Math.floor(diffMs / 60_000));
        const days = Math.floor(totalMinutes / (60 * 24));
        const hours = Math.floor((totalMinutes % (60 * 24)) / 60);
        const minutes = totalMinutes % 60;
        const countdown =
            days > 0 ? `${days} hari ${hours} jam lagi` : hours > 0 ? `${hours} jam ${minutes} menit lagi` : `${minutes} menit lagi`;

        return {
            tone: diffMs < 4 * 60 * 60 * 1000 ? ('soon' as const) : ('normal' as const),
            text: `DM bisa dibalas sampai ${wibLabel} WIB (${countdown}).`,
        };
    })();
    const dmRemainingLabel = activeChannels ? activeChannels.dm.remaining_label : (privateReply?.remaining_label ?? null);
    const defaultReplyChannel: 'comment' | 'dm' | 'both' =
        activeChannels?.default_channel ?? (isDmTarget ? 'dm' : 'comment');
    const isDevMode = activeChannels?.is_development_mode ?? Boolean(privateReply?.is_development_mode);
    const dmEligible = dmAvailable;
    const dmWarnings = Array.from(
        new Set([
            ...(activeChannels?.dm.warnings ?? []),
            ...((activeChannels?.dm.warnings?.length ?? 0) === 0 && dmReason ? [dmReason] : []),
            ...(isDevMode ? ['DM hanya sampai ke akun yang punya role di app Meta.'] : []),
        ]),
    );

    const cleanFacebookReporterName = socialPlatform === 'facebook' ? sanitizeFacebookDisplayName(reporterName) : null;
    const defaultFacebookTag = socialPlatform === 'facebook' && Boolean(cleanFacebookReporterName);
    const lastAutoMentionRef = useRef<string | null>(null);

    const { data, setData, post, transform, processing, errors, reset, clearErrors } = useForm({
        response_type: defaultType,
        response_message: '',
        response_attachments: [] as File[],
        idempotency_key: idempotencyKey,
        expected_version: expectedVersion,
        send_to_social: allowSocialSend,
        reply_channel: defaultReplyChannel,
        tag_reporter: defaultFacebookTag,
        reply_to_comment_id: replyToTicketId,
        reply_to_id: null as number | null,
        force_internal: false,
        confirm_duplicate: false,
        extra_tags: [] as string[],
    });
    const [extraTags, setExtraTags] = useState<string[]>([]);

    useEffect(() => {
        if (!open) {
            return;
        }

        // Kunci baru setiap kali form dibuka: draft yang gagal terkirim (mis. 409)
        // tidak akan terbawa ke percobaan berikutnya.
        const key = newIdempotencyKey();
        setIdempotencyKey(key);
        setConfirming(false);
        setSocialConfirming(false);
        submittingRef.current = false;

        const shouldAutoMention = socialPlatform === 'instagram' && defaultReplyChannel !== 'dm';
        const initialToken = shouldAutoMention && activeTargetUsername ? `@${activeTargetUsername}` : null;
        lastAutoMentionRef.current = initialToken;
        const initialMention = initialToken ? `${initialToken} ` : '';

        setData({
            response_type: defaultType,
            response_message: forwardedQuote?.text ?? initialMention,
            response_attachments: [],
            idempotency_key: key,
            expected_version: expectedVersion,
            send_to_social: allowSocialSend && (defaultReplyChannel === 'dm' ? dmAvailable : true),
            reply_channel: defaultReplyChannel,
            tag_reporter: defaultFacebookTag,
            reply_to_comment_id: replyTarget?.kind === 'ticket' ? replyTarget.id : replyToTicketId,
            reply_to_id: replyTarget?.kind === 'response' ? replyTarget.id : null,
            force_internal: false,
            confirm_duplicate: false,
            extra_tags: [],
        });
        setExtraTags([]);
        clearErrors();
        onDismissConflict();

        const timer = window.setTimeout(() => {
            formRef.current?.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            textareaRef.current?.focus();
        }, 50);

        return () => window.clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps -- hanya saat form dibuka
    }, [open]);

    // Konflik 409: draft tetap utuh, hanya jenis tanggapan yang disiapkan ulang.
    useEffect(() => {
        if (conflict?.code === 'already_responded' && data.response_type === 'respon_awal') {
            setData('response_type', 'respon_substantif');
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps -- hanya saat konflik berubah
    }, [conflict]);

    // Peringatan "ada balasan baru" sudah tidak relevan: tidak perlu konfirmasi lagi.
    useEffect(() => {
        if (pendingNotice === null) {
            setConfirming(false);
        }
    }, [pendingNotice]);

    useEffect(() => {
        if (!open) {
            return;
        }
        setData('reply_to_comment_id', replyTarget?.kind === 'ticket' ? replyTarget.id : replyToTicketId);
        setData('reply_to_id', replyTarget?.kind === 'response' ? replyTarget.id : null);
        setData('reply_channel', defaultReplyChannel);

        if (socialPlatform === 'instagram') {
            const prevToken = lastAutoMentionRef.current;
            const nextToken = defaultReplyChannel !== 'dm' && activeTargetUsername ? `@${activeTargetUsername}` : null;

            if (nextToken !== prevToken) {
                const current = data.response_message;
                const trimmed = current.trim();

                if (trimmed === '') {
                    setData('response_message', nextToken ? `${nextToken} ` : '');
                } else if (prevToken && (current === prevToken || current.startsWith(`${prevToken} `))) {
                    const rest = current.slice(prevToken.length).replace(/^\s+/, '');
                    if (nextToken) {
                        setData('response_message', rest !== '' ? `${nextToken} ${rest}` : `${nextToken} `);
                    } else {
                        setData('response_message', rest);
                    }
                } else if (/^@[A-Za-z0-9_.]+\s*$/.test(trimmed)) {
                    setData('response_message', nextToken ? `${nextToken} ` : '');
                }

                lastAutoMentionRef.current = nextToken;
            }
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps -- sinkron saat bubble target dipilih atau dibatalkan
    }, [replyToTicketId, replyTarget?.kind, replyTarget?.id, activeTargetUsername]);

    useEffect(() => {
        if (!open || !forwardedQuote) {
            return;
        }
        setData('response_message', forwardedQuote.text);
        textareaRef.current?.focus();
        // eslint-disable-next-line react-hooks/exhaustive-deps -- sinkron saat kutipan diteruskan
    }, [forwardedQuote?.key]);

    const toggleExtraTag = (username: string) => {
        if (extraTags.includes(username)) {
            const next = extraTags.filter((tag) => tag !== username);
            setExtraTags(next);
            setData('extra_tags', next);

            return;
        }

        if (extraTags.length >= maxExtraTags) {
            return;
        }

        const next = [...extraTags, username];
        setExtraTags(next);
        setData('extra_tags', next);
    };

    const handleChange = useCallback(
        (value: string) => {
            setData('response_message', value);
            // Pratinjau publik harus selalu mengikuti teks terbaru.
            setSocialConfirming(false);
            onTyping();
        },
        [setData, onTyping],
    );

    const isPublicReply = Boolean(allowSocialSend && data.send_to_social && data.reply_channel !== 'dm');
    const messageCharCount = data.response_message.length;
    const messageByteCount = new TextEncoder().encode(data.response_message).length;
    const commentParts = messageCharCount > 2200 ? Math.ceil(messageCharCount / 2192) : 1;
    const dmParts = messageByteCount > 1000 ? Math.ceil(messageByteCount / 992) : 1;
    const activeSplitParts = Math.max(
        allowSocialSend && data.send_to_social && data.reply_channel !== 'dm' ? commentParts : 1,
        allowSocialSend && data.send_to_social && (data.reply_channel === 'dm' || data.reply_channel === 'both') ? dmParts : 1,
    );

    if (!open) {
        return null;
    }

    const handleSubmit = () => {
        if (isDisabledMode) {
            return;
        }

        // Guard double click / koneksi lambat: abaikan submit kedua dalam < 1 detik.
        const now = Date.now();
        if (processing || submittingRef.current || now - lastSubmitAt.current < DOUBLE_SUBMIT_WINDOW_MS) {
            return;
        }

        if (data.response_message.trim() === '') {
            return;
        }

        // Ada balasan baru dari petugas lain saat draft ini masih dibuka: minta
        // konfirmasi sekali lagi sebelum benar-benar mengirim, supaya tidak jadi
        // balasan ganda. Draft tidak pernah dihapus di langkah mana pun.
        if (pendingNotice !== null && !confirming) {
            setConfirming(true);
            return;
        }

        // Balasan yang juga tampil di media sosial bersifat publik: tampilkan
        // pratinjau sekali lagi sebelum benar-benar dikirim.
        if (isPublicReply && !socialConfirming && data.response_message.trim() !== '') {
            setSocialConfirming(true);

            return;
        }

        lastSubmitAt.current = now;
        submittingRef.current = true;

        transform((current) => ({
            ...current,
            reply_channel: current.send_to_social ? current.reply_channel : 'comment',
            tag_reporter:
                current.send_to_social && socialPlatform === 'facebook' && current.reply_channel !== 'dm'
                    ? current.tag_reporter
                    : false,
            force_internal: false,
        }));

        post(route(`${routePrefix}.incoming-reports.responses.store`, { ticket: ticketId }), {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: (page) => {
                // Kunci baru supaya percobaan berikutnya tidak tertabrak replay.
                setIdempotencyKey(newIdempotencyKey());
                setSocialConfirming(false);
                reset();
                onDismissConflict();
                onSuccess();
                const flashWarning = (page?.props as { flash?: { warning?: string } } | undefined)?.flash?.warning;
                if (flashWarning) {
                    toast.warning('Balasan tersimpan, DM bermasalah', {
                        description: flashWarning,
                        position: 'bottom-right',
                    });

                    return;
                }
                toast.success(isInternalMode ? 'Catatan internal tersimpan' : 'Tanggapan berhasil dikirim', {
                    description: isInternalMode
                        ? 'Jawaban tersimpan di Riwayat Tanggapan dan tidak dikirim ke pelapor.'
                        : 'Status laporan diperbarui dan notifikasi diantrikan ke pelapor.',
                    position: 'bottom-right',
                });
            },
            onError: (formErrors) => {
                // Sengaja tidak reset(): draft harus tetap utuh saat konflik atau error.
                if (formErrors.conflict && !formErrors.response_message && !formErrors.reply_channel) {
                    setSocialConfirming(false);

                    return;
                }
                const specificError =
                    formErrors.response_message ??
                    formErrors.reply_channel ??
                    formErrors.response_type ??
                    formErrors.response_attachments ??
                    Object.values(formErrors)[0];
                toast.error(isInternalMode ? 'Gagal menyimpan catatan internal' : 'Gagal mengirim tanggapan', {
                    description: typeof specificError === 'string' && specificError !== '' ? specificError : 'Periksa kembali isian Anda.',
                    position: 'bottom-right',
                });
            },
            onFinish: () => {
                submittingRef.current = false;
            },
        });
    };

    const handleSaveInternalNote = () => {
        if (isDisabledMode || processing || submittingRef.current || data.response_message.trim() === '') {
            return;
        }

        const now = Date.now();
        if (now - lastSubmitAt.current < DOUBLE_SUBMIT_WINDOW_MS) {
            return;
        }

        lastSubmitAt.current = now;
        submittingRef.current = true;

        transform((current) => ({
            ...current,
            force_internal: true,
            send_to_social: false,
        }));

        post(route(`${routePrefix}.incoming-reports.responses.store`, { ticket: ticketId }), {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                setIdempotencyKey(newIdempotencyKey());
                setSocialConfirming(false);
                reset();
                onDismissConflict();
                onSuccess();
                toast.success('Catatan internal berhasil disimpan.', { position: 'bottom-right' });
            },
            onError: (formErrors) => {
                const specificError =
                    formErrors.response_message ??
                    formErrors.reply_channel ??
                    formErrors.response_type ??
                    formErrors.response_attachments ??
                    Object.values(formErrors)[0];
                toast.error('Gagal menyimpan catatan internal', {
                    description: typeof specificError === 'string' && specificError !== '' ? specificError : 'Periksa kembali isian Anda.',
                    position: 'bottom-right',
                });
            },
            onFinish: () => {
                submittingRef.current = false;
            },
        });
    };

    const handleCancel = () => {
        reset();
        clearErrors();
        setConfirming(false);
        setSocialConfirming(false);
        onDismissConflict();
        onCancel();
    };

    return (
        <div ref={formRef} className="bg-card animate-in fade-in-0 slide-in-from-top-2 space-y-4 rounded-lg border p-4 duration-200 sm:p-6">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h3 className="font-semibold">{isInternalMode ? 'Tambah Catatan Internal' : 'Balas Laporan'}</h3>
                    <p className="text-muted-foreground text-xs">
                        {isInternalMode
                            ? 'Catatan hanya terlihat oleh petugas di Riwayat Tanggapan.'
                            : 'Tanggapan akan dikirim ke pelapor melalui kanal yang tersedia.'}
                    </p>
                    {replyDelivery?.on_duty_name && (
                        <p className="text-muted-foreground mt-0.5 text-[11px]">
                            Petugas hari ini: <span className="text-foreground font-medium">{replyDelivery.on_duty_name}</span>
                        </p>
                    )}
                </div>
                <IncomingReportsPresenceBar viewers={viewers} currentUserId={currentUserId} typingNames={typingNames} className="min-w-0" />
            </div>

            {isInternalMode && (
                <div
                    role="alert"
                    className="flex items-start gap-2 rounded-lg border border-amber-500/40 bg-amber-500/10 px-3.5 py-2.5 text-xs text-amber-800 select-none dark:text-amber-300"
                >
                    <Lock className="mt-0.5 size-4 shrink-0" />
                    <span>
                        Anda bukan operator bertugas hari ini. Jawaban Anda hanya tersimpan sebagai catatan internal dan tidak dikirim ke pelapor.
                    </span>
                </div>
            )}

            {isDisabledMode && (
                <div role="alert" className="bg-muted text-muted-foreground rounded-lg border px-3.5 py-2.5 text-xs select-none">
                    {replyDelivery?.reason ?? 'Anda tidak memiliki hak untuk mengirim balasan pada laporan ini.'}
                </div>
            )}

            {allowSocialSend && socialPlatform === 'youtube' && youtubeConnected === false && (
                <div
                    role="alert"
                    className="flex items-start gap-2 rounded-lg border border-amber-500/40 bg-amber-500/10 px-3.5 py-2.5 text-xs text-amber-800 dark:text-amber-300"
                >
                    <AlertTriangle className="mt-0.5 size-4 shrink-0" />
                    <span>
                        YouTube belum terhubung, hubungi admin. Tanggapan tetap akan disimpan dan dapat dikirim ulang setelah koneksi YouTube
                        dihubungkan.
                    </span>
                </div>
            )}

            {conflict && (
                <ConflictBanner
                    conflict={conflict}
                    processing={processing}
                    onUseSubstantif={() => {
                        setData('response_type', 'respon_substantif');
                        clearErrors('response_message');
                    }}
                    onCancelDuplicate={() => {
                        onDismissConflict();
                        setSocialConfirming(false);
                    }}
                    onConfirmDuplicate={() => {
                        transform((current) => ({
                            ...current,
                            reply_channel: current.send_to_social ? current.reply_channel : 'comment',
                            tag_reporter:
                                current.send_to_social && socialPlatform === 'facebook' && current.reply_channel !== 'dm'
                                    ? current.tag_reporter
                                    : false,
                            force_internal: false,
                            confirm_duplicate: true,
                        }));
                        post(route(`${routePrefix}.incoming-reports.responses.store`, { ticket: ticketId }), {
                            preserveScroll: true,
                            forceFormData: true,
                            onSuccess: () => {
                                setIdempotencyKey(newIdempotencyKey());
                                setSocialConfirming(false);
                                reset();
                                onDismissConflict();
                                onSuccess();
                                toast.success('Tanggapan berhasil dikirim', {
                                    description: 'Status laporan diperbarui dan notifikasi diantrikan ke pelapor.',
                                    position: 'bottom-right',
                                });
                            },
                            onError: (formErrors) => {
                                const specificError =
                                    formErrors.response_message ??
                                    formErrors.reply_channel ??
                                    formErrors.response_type ??
                                    Object.values(formErrors)[0];
                                toast.error('Gagal mengirim tanggapan', {
                                    description:
                                        typeof specificError === 'string' && specificError !== '' ? specificError : 'Periksa kembali isian Anda.',
                                    position: 'bottom-right',
                                });
                            },
                        });
                    }}
                />
            )}

            {pendingNotice !== null && conflict === null && (
                <div className="rounded-lg border border-blue-500/30 bg-blue-500/10 px-4 py-3 text-sm text-blue-700 dark:text-blue-400">
                    {pendingNotice} Periksa dulu sebelum mengirim. Draft Anda tetap tersimpan.
                </div>
            )}

            <div className="space-y-2">
                <Label>
                    Jenis Tanggapan <span className="text-destructive">*</span>
                </Label>
                <ToggleGroup
                    type="single"
                    value={data.response_type}
                    onValueChange={(val) => {
                        if (val) setData('response_type', val);
                    }}
                    className="flex flex-wrap justify-start gap-2"
                >
                    <ToggleGroupItem value="respon_awal" variant="outline" className="px-3 py-1.5 text-xs font-medium">
                        Respon Awal
                    </ToggleGroupItem>
                    <ToggleGroupItem value="respon_substantif" variant="outline" className="px-3 py-1.5 text-xs font-medium">
                        Respon Substantif
                    </ToggleGroupItem>
                </ToggleGroup>
                {errors.response_type && <p className="text-destructive text-xs">{errors.response_type}</p>}
            </div>

            <div className="space-y-2">
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <Label htmlFor="reply-message">
                        {isInternalMode ? 'Catatan Internal' : 'Pesan Tanggapan'} <span className="text-destructive">*</span>
                    </Label>
                    <span className="text-muted-foreground text-[11px]">Minimal 10 karakter</span>
                </div>

                {replyTarget && (
                    <div className="bg-muted/60 border-primary flex items-start justify-between gap-2 rounded-md border-l-4 px-3 py-2 text-xs">
                        <div className="flex min-w-0 items-start gap-2">
                            <CornerDownRight className="text-primary mt-0.5 size-3.5 shrink-0" />
                            <div className="min-w-0">
                                <div className="text-foreground flex flex-wrap items-center gap-1.5 font-medium">
                                    <span>Membalas {replyTarget.authorLabel}</span>
                                    <Badge
                                        variant="outline"
                                        className={
                                            isDmTarget
                                                ? 'h-4 border-fuchsia-500/40 bg-fuchsia-500/10 px-1.5 py-0 text-[10px] text-fuchsia-700 dark:text-fuchsia-300'
                                                : 'text-muted-foreground h-4 px-1.5 py-0 text-[10px]'
                                        }
                                    >
                                        {isDmTarget ? 'DM' : 'Komentar'}
                                    </Badge>
                                </div>
                                <p className="text-muted-foreground line-clamp-1 break-words">{replyTarget.excerpt}</p>
                            </div>
                        </div>
                        {onClearReplyTarget ? (
                            <Button
                                type="button"
                                size="icon"
                                variant="ghost"
                                className="size-6 shrink-0"
                                aria-label="Batal balas bubble"
                                onClick={onClearReplyTarget}
                            >
                                <X className="size-3.5" />
                            </Button>
                        ) : null}
                    </div>
                )}

                {socialPlatform === 'instagram' && !isInternalMode && data.reply_channel !== 'dm' && activeTargetUsername && (
                    <div className="flex flex-wrap items-center gap-1.5 text-xs">
                        <span className="inline-flex items-center gap-1 rounded-full border border-pink-500/30 bg-pink-500/10 px-2 py-0.5 font-medium text-pink-700 dark:text-pink-300">
                            @{activeTargetUsername}
                        </span>
                        <span className="text-muted-foreground">Tag otomatis ke bubble yang dibalas (boleh dihapus di teks jika perlu).</span>
                    </div>
                )}

                {socialPlatform === 'instagram' && !isInternalMode && data.reply_channel !== 'dm' && threadUsernames.length > 0 && (
                    <div className="flex flex-wrap items-center gap-1.5 text-xs">
                        <span className="text-muted-foreground">Tag tambahan (opsional, maks {maxExtraTags}):</span>
                        {threadUsernames
                            .filter((username) => username !== replyToUsername)
                            .map((username) => (
                                <button
                                    key={username}
                                    type="button"
                                    onClick={() => toggleExtraTag(username)}
                                    className={`rounded-full border px-2 py-0.5 transition-colors ${
                                        extraTags.includes(username)
                                            ? 'bg-pink-500/15 border-pink-500/40 text-pink-700 dark:text-pink-300'
                                            : 'bg-muted/40 text-muted-foreground hover:bg-muted'
                                    }`}
                                >
                                    @{username}
                                </button>
                            ))}
                    </div>
                )}

                {socialPlatform === 'instagram' && !isInternalMode && data.response_message.length > 0 && /(incoming-reports\/|\b[A-Z]{1,3}-\d{4}\/\d{4,6}\/[A-Z0-9]+\b|```|<\/?[a-z][^>]*>)/i.test(data.response_message) && (
                    <p role="alert" className="rounded-md border border-amber-500/40 bg-amber-500/10 px-3 py-2 text-xs text-amber-800 dark:text-amber-300">
                        Teks berisi path/nomor tiket atau markup internal. Hapus sebelum mengirim; server akan menolak balasan publik seperti ini.
                    </p>
                )}
                <Textarea
                    ref={textareaRef}
                    id="reply-message"
                    rows={4}
                    disabled={isDisabledMode || processing}
                    className="w-full min-w-0 text-base sm:text-sm"
                    placeholder={
                        isInternalMode
                            ? 'Tuliskan catatan internal untuk riwayat penanganan laporan...'
                            : 'Tuliskan pesan tanggapan yang akan dikirimkan kepada pelapor...'
                    }
                    value={data.response_message}
                    onChange={(e) => handleChange(e.target.value)}
                    onKeyDown={(e) => {
                        if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') {
                            e.preventDefault();
                            handleSubmit();
                        }
                    }}
                />
                {allowSocialSend && socialPlatform === 'instagram' && (
                    <div className="space-y-1">
                        <div className="text-muted-foreground flex flex-wrap items-center justify-between gap-2 text-[11px]">
                            <span>
                                {data.reply_channel !== 'dm'
                                    ? `${messageCharCount.toLocaleString('id-ID')} / 2.200 karakter komentar`
                                    : `${messageByteCount.toLocaleString('id-ID')} / 1.000 byte DM`}
                                {data.reply_channel === 'both'
                                    ? ` · ${messageByteCount.toLocaleString('id-ID')} / 1.000 byte DM`
                                    : ''}
                            </span>
                        </div>
                        {activeSplitParts > 1 && (
                            <p className="flex items-start gap-1.5 text-[11px] text-amber-700 dark:text-amber-400">
                                <AlertTriangle className="mt-0.5 size-3.5 shrink-0" />
                                <span>
                                    Pesan melebihi batas kanal dan akan dipecah otomatis menjadi {activeSplitParts} bagian berurutan.
                                </span>
                            </p>
                        )}
                    </div>
                )}
                {errors.response_message && (
                    <p role="alert" className="text-destructive text-xs">
                        {errors.response_message}
                    </p>
                )}
            </div>

            <AttachmentField
                id="reply-attachments"
                label="Lampiran (opsional)"
                description="Format: JPG, PNG, PDF. Maksimal 2MB per file, maksimal 3 file."
                files={data.response_attachments}
                error={errors.response_attachments}
                onChange={(files) => setData('response_attachments', handleFileSelection(data.response_attachments, files))}
                onRemove={(file) => setData('response_attachments', removeFile(data.response_attachments, file))}
                onPreview={(file) => onPreviewFile(file, data.response_attachments)}
            />

            {allowSocialSend && socialPlatform && (
                <div className="bg-muted/40 space-y-3 rounded-lg border p-3">
                    <div className="flex items-start gap-3">
                        <Checkbox
                            id="send-to-social"
                            checked={data.send_to_social}
                            onCheckedChange={(checked) => {
                                const next = Boolean(checked);
                                setData('send_to_social', next);

                                if (!next) {
                                    setSocialConfirming(false);
                                    setData('reply_channel', 'comment');
                                }
                            }}
                            className="mt-0.5"
                        />
                        <div className="space-y-1">
                            <Label htmlFor="send-to-social" className="flex cursor-pointer items-center gap-1.5 text-sm font-medium">
                                <SocialPlatformIcon platform={socialPlatform} className="size-4" />
                                <span>Kirim juga sebagai balasan di {socialPlatformLabel(socialPlatform)}</span>
                            </Label>
                            <p className="text-muted-foreground text-xs">
                                {supportsDmChannel && data.reply_channel === 'dm'
                                    ? `Balasan ini akan dikirim sebagai pesan pribadi ke ${activeTargetUsername ? `@${activeTargetUsername}` : 'pelapor'} di ${socialPlatformLabel(socialPlatform)}.`
                                    : supportsDmChannel && data.reply_channel === 'both'
                                      ? `Balasan ini akan dikirim ke komentar publik dan pesan pribadi (DM) di ${socialPlatformLabel(socialPlatform)}.`
                                      : `Balasan ini akan tampil secara publik di bawah komentar asli pada ${socialPlatformLabel(socialPlatform)}.`}
                            </p>
                        </div>
                    </div>

                    {supportsDmChannel && data.send_to_social && (
                        <div className="border-border/70 space-y-2 border-t pt-2.5 pl-7">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <span className="text-foreground flex items-center gap-1.5 text-xs font-medium">
                                    <MessageSquare className="size-3.5" />
                                    Kanal pengiriman
                                </span>
                                {dmRemainingLabel && dmEligible ? (
                                    <span className="text-muted-foreground text-[11px]">{dmRemainingLabel}</span>
                                ) : null}
                            </div>

                            <ToggleGroup
                                type="single"
                                value={data.reply_channel}
                                onValueChange={(value) => {
                                    if (value !== 'comment' && value !== 'dm' && value !== 'both') {
                                        return;
                                    }
                                    if ((value === 'comment' || value === 'both') && !commentAvailable) {
                                        return;
                                    }
                                    setData('reply_channel', value);
                                    setSocialConfirming(false);
                                    clearErrors('reply_channel');
                                }}
                                variant="outline"
                                size="sm"
                                className="justify-start"
                            >
                                {!isDmTicket && (
                                    <ToggleGroupItem value="comment" disabled={!commentAvailable} className="text-xs">
                                        Komentar
                                    </ToggleGroupItem>
                                )}
                                <ToggleGroupItem value="dm" className="text-xs">
                                    DM
                                </ToggleGroupItem>
                                {!isDmTicket && (
                                    <ToggleGroupItem value="both" disabled={!commentAvailable} className="text-xs">
                                        Komentar + DM
                                    </ToggleGroupItem>
                                )}
                            </ToggleGroup>

                            {!commentAvailable && commentReason ? (
                                <p className="text-amber-700 dark:text-amber-400 text-[11px]">{commentReason}</p>
                            ) : null}

                            {dmInfo ? (
                                <p className="text-muted-foreground flex items-start gap-1.5 text-[11px]">
                                    <Info className="mt-0.5 size-3.5 shrink-0" />
                                    <span>{dmInfo}</span>
                                </p>
                            ) : null}

                            {dmWindowSummary ? (
                                <p
                                    className={cn(
                                        'flex items-start gap-1.5 text-[11px]',
                                        dmWindowSummary.tone === 'expired'
                                            ? 'text-red-700 dark:text-red-400'
                                            : dmWindowSummary.tone === 'soon'
                                              ? 'text-amber-700 dark:text-amber-400'
                                              : 'text-muted-foreground',
                                    )}
                                >
                                    <AlertTriangle className="mt-0.5 size-3.5 shrink-0" />
                                    <span>{dmWindowSummary.text}</span>
                                </p>
                            ) : null}

                            {dmWarnings.length > 0 ? (
                                <div className="space-y-1">
                                    {dmWarnings.map((warning) => (
                                        <p
                                            key={warning}
                                            className="flex items-start gap-1.5 text-[11px] text-amber-700 dark:text-amber-400"
                                        >
                                            <AlertTriangle className="mt-0.5 size-3.5 shrink-0" />
                                            <span>{warning}</span>
                                        </p>
                                    ))}
                                </div>
                            ) : null}

                            {errors.reply_channel ? <p className="text-destructive text-xs">{errors.reply_channel}</p> : null}
                        </div>
                    )}

                    {socialPlatform === 'facebook' && data.send_to_social && data.reply_channel !== 'dm' && (
                        <div className="border-border/70 space-y-2 border-t pt-2.5 pl-7">
                            <div className="flex items-start gap-2.5">
                                <Checkbox
                                    id="tag-facebook-reporter"
                                    checked={data.tag_reporter}
                                    disabled={!cleanFacebookReporterName}
                                    onCheckedChange={(checked) => {
                                        setData('tag_reporter', Boolean(checked));
                                        setSocialConfirming(false);
                                    }}
                                    className="mt-0.5"
                                />
                                <div className="space-y-1">
                                    <Label htmlFor="tag-facebook-reporter" className="cursor-pointer text-xs font-medium">
                                        Tag pelapor di balasan
                                        {cleanFacebookReporterName ? (
                                            <span className="ml-1.5 inline-flex items-center rounded-full border border-blue-500/30 bg-blue-500/10 px-2 py-0.5 text-[11px] font-medium text-blue-700 dark:text-blue-300">
                                                @{cleanFacebookReporterName}
                                            </span>
                                        ) : null}
                                    </Label>
                                    <p className="text-muted-foreground text-[11px]">
                                        {cleanFacebookReporterName
                                            ? 'Balasan komentar akan menyebut pelapor (memakai tag akun Facebook jika didukung, atau teks @Nama).'
                                            : 'Meta tidak menyediakan data pelapor (nama/ID) untuk komentar ini.'}
                                    </p>
                                </div>
                            </div>

                            {data.tag_reporter && cleanFacebookReporterName && data.response_message.trim() !== '' && (
                                <div className="bg-background rounded border px-2.5 py-1.5 text-[11px]">
                                    <span className="text-muted-foreground font-medium">Pratinjau komentar: </span>
                                    <span className="text-foreground whitespace-pre-wrap">
                                        {buildFacebookTagPreview(data.response_message, reporterName, data.tag_reporter)}
                                    </span>
                                </div>
                            )}
                        </div>
                    )}
                </div>
            )}

            {socialConfirming && allowSocialSend && socialPlatform && (
                <div className="rounded-lg border border-amber-500/40 bg-amber-500/10 p-3 text-sm">
                    <p className="flex items-center gap-1.5 font-medium text-amber-700 dark:text-amber-400">
                        <AlertTriangle className="size-4 shrink-0" />
                        {supportsDmChannel && data.reply_channel === 'dm'
                            ? `Balasan ini akan dikirim lewat DM ${socialPlatformLabel(socialPlatform)}`
                            : supportsDmChannel && data.reply_channel === 'both'
                              ? `Balasan ini akan dikirim ke komentar publik & DM ${socialPlatformLabel(socialPlatform)}`
                              : `Balasan ini akan tampil publik di ${socialPlatformLabel(socialPlatform)}`}
                    </p>
                    <p className="text-muted-foreground mt-1 text-xs">
                        {supportsDmChannel && data.reply_channel === 'dm'
                            ? 'Periksa kembali isi balasan sebelum dikirim ke kotak masuk pelapor.'
                            : 'Periksa kembali isi balasan. Setelah dikirim, siapa pun dapat membacanya.'}
                    </p>
                    <blockquote className="bg-background mt-2 max-h-32 overflow-y-auto rounded border p-2 text-xs whitespace-pre-wrap">
                        {socialPlatform === 'facebook' && data.reply_channel !== 'dm' && data.tag_reporter
                            ? buildFacebookTagPreview(data.response_message, reporterName, true)
                            : data.response_message}
                    </blockquote>
                    {activeSplitParts > 1 && (
                        <p className="mt-2 flex items-center gap-1.5 text-xs font-medium text-amber-800 dark:text-amber-300">
                            <AlertTriangle className="size-3.5 shrink-0" />
                            <span>Pesan akan dikirim sebanyak {activeSplitParts} bagian.</span>
                        </p>
                    )}
                    {supportsDmChannel && (data.reply_channel === 'dm' || data.reply_channel === 'both') && dmWarnings.length > 0 && (
                        <ul className="mt-2 space-y-1 text-xs text-amber-800 dark:text-amber-300">
                            {dmWarnings.map((warning) => (
                                <li key={warning} className="flex items-start gap-1.5">
                                    <AlertTriangle className="mt-0.5 size-3.5 shrink-0" />
                                    <span>{warning}</span>
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
            )}

            <div className="flex flex-col-reverse gap-2 pt-2 sm:flex-row sm:items-center">
                <Button type="button" variant="outline" className="w-full sm:w-auto" onClick={handleCancel} disabled={processing}>
                    Batal
                </Button>

                {socialConfirming && allowSocialSend && socialPlatform ? (
                    <>
                        <Button
                            type="button"
                            variant="outline"
                            className="w-full sm:w-auto"
                            onClick={() => setSocialConfirming(false)}
                            disabled={processing}
                        >
                            Kembali periksa
                        </Button>
                        <Button type="button" className="w-full sm:w-auto" onClick={handleSubmit} disabled={processing}>
                            {processing ? (
                                <>
                                    <LoaderCircle className="mr-2 size-4 animate-spin" />
                                    Mengirim...
                                </>
                            ) : (
                                <>
                                    <Send className="mr-2 size-4" />
                                    Ya, kirim ke {socialPlatformLabel(socialPlatform)}
                                </>
                            )}
                        </Button>
                    </>
                ) : confirming ? (
                    <>
                        <span className="text-muted-foreground text-xs sm:self-center sm:text-right">
                            Yakin tetap mengirim? Balasan baru sudah masuk dari petugas lain.
                        </span>
                        <Button type="button" className="w-full sm:w-auto" onClick={handleSubmit} disabled={processing}>
                            {processing ? (
                                <>
                                    <LoaderCircle className="mr-2 size-4 animate-spin" />
                                    Mengirim...
                                </>
                            ) : (
                                <>
                                    <Send className="mr-2 size-4" />
                                    Ya, kirim tetap
                                </>
                            )}
                        </Button>
                    </>
                ) : (
                    <>
                        {!isInternalMode && !isDisabledMode && (
                            <Button
                                type="button"
                                variant="secondary"
                                className="w-full sm:w-auto"
                                onClick={handleSaveInternalNote}
                                disabled={processing || data.response_message.trim() === ''}
                            >
                                <Lock className="mr-2 size-4" />
                                Simpan catatan internal
                            </Button>
                        )}
                        <Button
                            type="button"
                            variant={isInternalMode ? 'secondary' : 'default'}
                            className="w-full sm:w-auto"
                            onClick={handleSubmit}
                            disabled={isDisabledMode || processing || data.response_message.trim() === ''}
                        >
                            {processing ? (
                                <>
                                    <LoaderCircle className="mr-2 size-4 animate-spin" />
                                    {isInternalMode ? 'Menyimpan...' : 'Mengirim...'}
                                </>
                            ) : isInternalMode ? (
                                <>
                                    <Lock className="mr-2 size-4" />
                                    Simpan sebagai catatan internal
                                </>
                            ) : (
                                <>
                                    <Send className="mr-2 size-4" />
                                    Kirim ke pelapor
                                </>
                            )}
                        </Button>
                    </>
                )}
            </div>
        </div>
    );
}

export { IncomingReportsReplyForm as ReplyForm };
