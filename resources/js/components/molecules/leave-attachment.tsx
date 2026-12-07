import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Skeleton } from '@/components/ui/skeleton';
import { formatFileSize } from '@/lib/incoming-reports-utils';
import { cn } from '@/lib/utils';
import { type LeaveRequestItem } from '@/types/duty-schedule';
import { AlertCircle, Download, ExternalLink, Eye, FileText, ImageIcon, Paperclip, ZoomIn, ZoomOut } from 'lucide-react';
import { useEffect, useState } from 'react';

interface LeaveAttachmentProps {
    leave: Pick<
        LeaveRequestItem,
        | 'has_attachment'
        | 'attachment_url'
        | 'attachment_download_url'
        | 'attachment_name'
        | 'attachment_mime'
        | 'attachment_size'
        | 'attachment_missing'
    >;
    variant?: 'compact' | 'card';
    stopPropagation?: boolean;
    className?: string;
}

export function LeaveAttachment({ leave, variant = 'compact', stopPropagation = false, className }: LeaveAttachmentProps) {
    const [previewOpen, setPreviewOpen] = useState(false);
    const [loading, setLoading] = useState(true);
    const [loadError, setLoadError] = useState(false);
    const [imageZoomed, setImageZoomed] = useState(false);
    const [isMobile, setIsMobile] = useState(false);

    useEffect(() => {
        const mediaQuery = window.matchMedia('(max-width: 639px)');
        const updateIsMobile = () => setIsMobile(mediaQuery.matches);
        updateIsMobile();
        mediaQuery.addEventListener('change', updateIsMobile);
        return () => mediaQuery.removeEventListener('change', updateIsMobile);
    }, []);

    if (!leave.has_attachment) {
        return null;
    }

    const name = leave.attachment_name || 'Lampiran';
    const isPdf = leave.attachment_mime === 'application/pdf' || name.toLowerCase().endsWith('.pdf');
    const isImage = (leave.attachment_mime ?? '').startsWith('image/') || /\.(jpe?g|png)$/i.test(name);
    const sizeText = typeof leave.attachment_size === 'number' && leave.attachment_size > 0 ? formatFileSize(leave.attachment_size) : null;
    const downloadUrl = leave.attachment_download_url || (leave.attachment_url ? `${leave.attachment_url}?download=1` : null);
    const pdfViewerUrl = leave.attachment_url ? `${leave.attachment_url.split('#')[0]}#toolbar=0&navpanes=0&view=FitH` : '';

    const stop = (event: React.MouseEvent) => {
        if (stopPropagation) {
            event.stopPropagation();
        }
    };

    if (leave.attachment_missing || !leave.attachment_url) {
        return (
            <span
                onClick={stop}
                className={cn(
                    'inline-flex items-center gap-1.5 rounded-md border border-amber-500/30 bg-amber-500/10 px-2 py-1 text-xs text-amber-700 dark:text-amber-400',
                    className,
                )}
            >
                <AlertCircle className="size-3.5 shrink-0" />
                <span>File tidak ditemukan</span>
            </span>
        );
    }

    const Icon = isPdf ? FileText : isImage ? ImageIcon : Paperclip;
    const iconColor = isPdf ? 'text-red-500' : isImage ? 'text-blue-500' : 'text-muted-foreground';

    const openPreview = (event: React.MouseEvent) => {
        stop(event);
        setLoading(!(isPdf && isMobile));
        setLoadError(false);
        setImageZoomed(false);
        setPreviewOpen(true);
    };

    return (
        <>
            {variant === 'card' ? (
                <div
                    onClick={stop}
                    className={cn('bg-muted/40 flex flex-wrap items-center justify-between gap-2 rounded-md border px-3 py-2', className)}
                >
                    <div className="flex min-w-0 items-center gap-2">
                        <Icon className={cn('size-4 shrink-0', iconColor)} />
                        <div className="min-w-0">
                            <p className="truncate text-xs font-medium">{name}</p>
                            {sizeText ? <p className="text-muted-foreground text-[11px]">{sizeText}</p> : null}
                        </div>
                    </div>
                    <div className="flex items-center gap-1.5">
                        <Button type="button" size="sm" variant="outline" className="h-7 px-2 text-xs" onClick={openPreview} aria-label={`Lihat ${name}`}>
                            <Eye className="mr-1 size-3.5" />
                            Lihat
                        </Button>
                        {downloadUrl ? (
                            <Button asChild size="sm" variant="outline" className="h-7 px-2 text-xs">
                                <a href={downloadUrl} download={name} onClick={stop} aria-label={`Unduh ${name}`}>
                                    <Download className="mr-1 size-3.5" />
                                    Unduh
                                </a>
                            </Button>
                        ) : null}
                    </div>
                </div>
            ) : (
                <div onClick={stop} className={cn('inline-flex flex-wrap items-center gap-1.5', className)}>
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        className="h-7 gap-1.5 px-2 text-xs"
                        onClick={openPreview}
                        aria-label={`Lihat ${name}`}
                    >
                        <Icon className={cn('size-3.5 shrink-0', iconColor)} />
                        <span className="max-w-[140px] truncate">{name}</span>
                        {sizeText ? <span className="text-muted-foreground text-[10px]">({sizeText})</span> : null}
                        <Eye className="size-3 shrink-0" />
                    </Button>
                    {downloadUrl ? (
                        <Button asChild size="sm" variant="ghost" className="h-7 w-7 p-0" title={`Unduh ${name}`}>
                            <a href={downloadUrl} download={name} onClick={stop} aria-label={`Unduh ${name}`}>
                                <Download className="size-3.5" />
                            </a>
                        </Button>
                    ) : null}
                </div>
            )}

            <Dialog open={previewOpen} onOpenChange={setPreviewOpen}>
                <DialogContent
                    className="flex h-[90vh] max-h-[90vh] w-[95vw] max-w-5xl flex-col gap-0 overflow-hidden p-0 sm:w-full"
                    onClick={stop}
                >
                    <DialogHeader className="shrink-0 border-b px-4 py-3 pr-12 text-left sm:px-6 sm:py-4">
                        <div className="flex items-center justify-between gap-3">
                            <div className="min-w-0 flex-1">
                                <DialogTitle className="flex items-center gap-2 text-base">
                                    <Icon className={cn('size-4 shrink-0', iconColor)} />
                                    <span className="truncate">{name}</span>
                                </DialogTitle>
                                <DialogDescription className="mt-0.5">
                                    {sizeText ? `Ukuran file: ${sizeText}` : 'Pratinjau lampiran pengajuan cuti/izin'}
                                </DialogDescription>
                            </div>
                            {isImage && !loadError && !loading ? (
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    className="h-8 shrink-0 gap-1.5 text-xs"
                                    onClick={() => setImageZoomed((prev) => !prev)}
                                >
                                    {imageZoomed ? (
                                        <>
                                            <ZoomOut className="size-3.5" />
                                            <span>Pas layar</span>
                                        </>
                                    ) : (
                                        <>
                                            <ZoomIn className="size-3.5" />
                                            <span>Ukuran asli</span>
                                        </>
                                    )}
                                </Button>
                            ) : null}
                        </div>
                    </DialogHeader>

                    <div
                        className={cn(
                            'bg-muted/60 dark:bg-muted/40 relative min-h-0 flex-1',
                            isImage ? 'overflow-auto p-3 sm:p-4' : 'overflow-hidden p-2 sm:p-3',
                        )}
                    >
                        {loading && !loadError && !(isPdf && isMobile) ? (
                            <div className="absolute inset-2 flex flex-col gap-3 sm:inset-4" aria-label="Memuat pratinjau">
                                <Skeleton className="h-full w-full rounded-md" />
                            </div>
                        ) : null}

                        {loadError ? (
                            <div className="text-muted-foreground flex h-full flex-col items-center justify-center gap-3 p-4 text-center text-sm">
                                <AlertCircle className="text-destructive size-8" />
                                <div className="space-y-1">
                                    <p className="text-foreground font-medium">File tidak dapat ditampilkan</p>
                                    <p className="text-xs">Silakan unduh file untuk membukanya di perangkat Anda.</p>
                                </div>
                                {downloadUrl ? (
                                    <Button asChild type="button" size="sm" variant="outline">
                                        <a href={downloadUrl} download={name}>
                                            <Download className="mr-1.5 size-4" />
                                            Unduh
                                        </a>
                                    </Button>
                                ) : null}
                            </div>
                        ) : isImage ? (
                            <div
                                className={cn(
                                    'flex items-center justify-center',
                                    imageZoomed ? 'min-h-full min-w-full' : 'h-full w-full',
                                )}
                            >
                                <img
                                    src={leave.attachment_url}
                                    alt={name}
                                    onLoad={() => setLoading(false)}
                                    onError={() => {
                                        setLoading(false);
                                        setLoadError(true);
                                    }}
                                    className={cn(
                                        'bg-background rounded-md border shadow-xs',
                                        imageZoomed ? 'h-auto w-auto max-w-none' : 'max-h-full max-w-full object-contain',
                                        loading && 'hidden',
                                    )}
                                />
                            </div>
                        ) : isPdf && isMobile ? (
                            <div className="flex h-full flex-col items-center justify-center gap-4 p-6 text-center">
                                <div className="bg-background flex size-14 items-center justify-center rounded-full border shadow-xs">
                                    <FileText className="size-7 text-red-500" />
                                </div>
                                <div className="max-w-xs space-y-1">
                                    <p className="truncate text-sm font-medium">{name}</p>
                                    {sizeText ? <p className="text-muted-foreground text-xs">{sizeText}</p> : null}
                                    <p className="text-muted-foreground pt-1 text-xs">
                                        Pratinjau PDF di layar ponsel mungkin tidak didukung secara langsung oleh browser.
                                    </p>
                                </div>
                                <div className="flex w-full max-w-xs flex-col gap-2">
                                    <Button asChild type="button" variant="outline" className="w-full">
                                        <a href={leave.attachment_url} target="_blank" rel="noopener noreferrer">
                                            <ExternalLink className="mr-1.5 size-4" />
                                            Buka
                                        </a>
                                    </Button>
                                    {downloadUrl ? (
                                        <Button asChild type="button" className="w-full">
                                            <a href={downloadUrl} download={name}>
                                                <Download className="mr-1.5 size-4" />
                                                Unduh
                                            </a>
                                        </Button>
                                    ) : null}
                                </div>
                            </div>
                        ) : (
                            <iframe
                                src={pdfViewerUrl}
                                title={name}
                                onLoad={() => setLoading(false)}
                                onError={() => {
                                    setLoading(false);
                                    setLoadError(true);
                                }}
                                className={cn('bg-background h-full w-full rounded-md border', loading && 'hidden')}
                            />
                        )}
                    </div>

                    <DialogFooter className="bg-background shrink-0 flex-col-reverse gap-2 border-t px-4 py-3 sm:flex-row sm:justify-end sm:px-6">
                        {isPdf ? (
                            <Button asChild type="button" variant="outline" className="w-full sm:w-auto">
                                <a href={leave.attachment_url} target="_blank" rel="noopener noreferrer">
                                    <ExternalLink className="mr-1.5 size-4" />
                                    Buka di tab baru
                                </a>
                            </Button>
                        ) : null}
                        {downloadUrl ? (
                            <Button asChild type="button" className="w-full sm:w-auto">
                                <a href={downloadUrl} download={name}>
                                    <Download className="mr-1.5 size-4" />
                                    Unduh
                                </a>
                            </Button>
                        ) : null}
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}
