import { SocialPlatformIcon, socialPlatformLabel, type SocialPlatform } from '@/components/atoms/social-platform-icon';
import { ConflictBanner } from '@/components/molecules/incoming-reports-conflict-banner';
import { IncomingReportsPresenceBar } from '@/components/molecules/incoming-reports-presence-bar';
import { InputDataAttachmentField as AttachmentField } from '@/components/molecules/input-data-attachment-field';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { ToggleGroup, ToggleGroupItem } from '@/components/ui/toggle-group';
import { Tooltip, TooltipContent, TooltipProvider, TooltipTrigger } from '@/components/ui/tooltip';
import { useInputDataAttachments as useAttachments } from '@/hooks/use-input-data-attachments';
import { PresenceMember, type ReplyConflict, type ReplyDeliveryInfo, type Status } from '@/types/incoming-reports';
import { useForm } from '@inertiajs/react';
import { AlertTriangle, LoaderCircle, Lock, Send } from 'lucide-react';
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
    replyDelivery?: ReplyDeliveryInfo;
    youtubeConnected?: boolean | null;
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
    replyDelivery,
    youtubeConnected = null,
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
    const allowSocialSend = Boolean(socialPlatform && !isInternalMode && !isDisabledMode);

    const { data, setData, post, processing, errors, reset, clearErrors } = useForm({
        response_type: defaultType,
        response_message: '',
        response_attachments: [] as File[],
        idempotency_key: idempotencyKey,
        expected_version: expectedVersion,
        send_to_social: allowSocialSend,
    });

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

        setData({
            response_type: defaultType,
            response_message: '',
            response_attachments: [],
            idempotency_key: key,
            expected_version: expectedVersion,
            send_to_social: allowSocialSend,
        });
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

    const handleChange = useCallback(
        (value: string) => {
            setData('response_message', value);
            // Pratinjau publik harus selalu mengikuti teks terbaru.
            setSocialConfirming(false);
            onTyping();
        },
        [setData, onTyping],
    );

    const isPublicReply = Boolean(allowSocialSend && data.send_to_social);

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

        post(route(`${routePrefix}.incoming-reports.responses.store`, { ticket: ticketId }), {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                // Kunci baru supaya percobaan berikutnya tidak tertabrak replay.
                setIdempotencyKey(newIdempotencyKey());
                setSocialConfirming(false);
                reset();
                onDismissConflict();
                onSuccess();
                toast.success(isInternalMode ? 'Catatan internal tersimpan' : 'Tanggapan berhasil dikirim', {
                    description: isInternalMode
                        ? 'Jawaban tersimpan di Riwayat Tanggapan dan tidak dikirim ke pelapor.'
                        : 'Status laporan diperbarui dan notifikasi diantrikan ke pelapor.',
                    position: 'bottom-right',
                });
            },
            onError: (formErrors) => {
                // Sengaja tidak reset(): draft harus tetap utuh saat konflik atau error.
                const specificError =
                    formErrors.response_message ??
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
                    onUseSubstantif={() => {
                        setData('response_type', 'respon_substantif');
                        clearErrors('response_message');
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
                <div className="flex items-center justify-between gap-2">
                    <Label htmlFor="reply-message">
                        {isInternalMode ? 'Catatan Internal' : 'Pesan Tanggapan'} <span className="text-destructive">*</span>
                    </Label>
                    <span className="text-muted-foreground text-[11px]">Minimal 10 karakter</span>
                </div>
                <div className="flex items-end gap-2">
                    <Textarea
                        ref={textareaRef}
                        id="reply-message"
                        rows={4}
                        disabled={isDisabledMode || processing}
                        className="min-w-0 flex-1 text-base sm:text-sm"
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
                    <TooltipProvider>
                        <Tooltip>
                            <TooltipTrigger asChild>
                                <span className="shrink-0">
                                    <Button
                                        type="button"
                                        size="icon"
                                        variant={isInternalMode ? 'secondary' : 'default'}
                                        aria-label={isInternalMode ? 'Simpan sebagai catatan internal' : 'Kirim ke pelapor'}
                                        disabled={isDisabledMode || processing || data.response_message.trim() === ''}
                                        onClick={handleSubmit}
                                        className="size-10"
                                    >
                                        {processing ? (
                                            <LoaderCircle className="size-4 animate-spin" />
                                        ) : isInternalMode ? (
                                            <Lock className="size-4" />
                                        ) : (
                                            <Send className="size-4" />
                                        )}
                                    </Button>
                                </span>
                            </TooltipTrigger>
                            <TooltipContent>
                                <p>
                                    {isDisabledMode
                                        ? 'Anda tidak berhak mengirim balasan'
                                        : isInternalMode
                                          ? 'Simpan sebagai catatan internal'
                                          : 'Kirim ke pelapor'}
                                </p>
                            </TooltipContent>
                        </Tooltip>
                    </TooltipProvider>
                </div>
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
                <div className="bg-muted/40 flex items-start gap-3 rounded-lg border p-3">
                    <Checkbox
                        id="send-to-social"
                        checked={data.send_to_social}
                        onCheckedChange={(checked) => {
                            setData('send_to_social', Boolean(checked));

                            if (!checked) {
                                setSocialConfirming(false);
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
                            Balasan ini akan tampil secara <strong>publik</strong> di bawah komentar asli pada {socialPlatformLabel(socialPlatform)}.
                        </p>
                    </div>
                </div>
            )}

            {socialConfirming && allowSocialSend && socialPlatform && (
                <div className="rounded-lg border border-amber-500/40 bg-amber-500/10 p-3 text-sm">
                    <p className="flex items-center gap-1.5 font-medium text-amber-700 dark:text-amber-400">
                        <AlertTriangle className="size-4 shrink-0" />
                        Balasan ini akan tampil publik di {socialPlatformLabel(socialPlatform)}
                    </p>
                    <p className="text-muted-foreground mt-1 text-xs">Periksa kembali isi balasan. Setelah dikirim, siapa pun dapat membacanya.</p>
                    <blockquote className="bg-background mt-2 max-h-32 overflow-y-auto rounded border p-2 text-xs whitespace-pre-wrap">
                        {data.response_message}
                    </blockquote>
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
                                Kirim Balasan
                            </>
                        )}
                    </Button>
                )}
            </div>
        </div>
    );
}

export { IncomingReportsReplyForm as ReplyForm };
