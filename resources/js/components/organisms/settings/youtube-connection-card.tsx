import { SocialPlatformIcon } from '@/components/atoms/social-platform-icon';
import {
    AlertDialog,
    AlertDialogAction,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { type YouTubeConnectionSummary } from '@/types/settings';
import { router } from '@inertiajs/react';
import { AlertTriangle, CheckCircle2, ExternalLink, Info, Link2, Unlink, XCircle } from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';

interface YouTubeConnectionCardProps {
    connection?: YouTubeConnectionSummary | null;
    oauthError?: string;
}

function formatDateTime(iso: string | null | undefined): string {
    if (!iso) {
        return '-';
    }
    const date = new Date(iso);
    if (Number.isNaN(date.getTime())) {
        return '-';
    }
    return date.toLocaleString('id-ID', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    });
}

export function YouTubeConnectionCard({ connection, oauthError }: YouTubeConnectionCardProps) {
    const [confirmDisconnect, setConfirmDisconnect] = useState(false);
    const [disconnecting, setDisconnecting] = useState(false);

    const status = connection?.status ?? 'disconnected';
    const isConnected = status === 'connected';
    const needsReauth = status === 'needs_reauth';
    const oauthConfigured = connection?.oauth_configured ?? false;

    const handleDisconnect = () => {
        if (disconnecting) {
            return;
        }
        setDisconnecting(true);
        router.delete(route('dashboard.admin.integrations.youtube.destroy'), {
            preserveScroll: true,
            onSuccess: () => {
                toast.success('Koneksi YouTube telah diputuskan.');
                setConfirmDisconnect(false);
            },
            onError: () => {
                toast.error('Gagal memutuskan koneksi YouTube.');
            },
            onFinish: () => setDisconnecting(false),
        });
    };

    return (
        <>
            <Card>
                <CardHeader>
                    <div className="flex flex-wrap items-start justify-between gap-3">
                        <div className="space-y-1">
                            <CardTitle className="flex items-center gap-2 text-base">
                                <SocialPlatformIcon platform="youtube" className="size-4 text-red-600 dark:text-red-400" />
                                <span>Koneksi YouTube (Balas Komentar)</span>
                            </CardTitle>
                            <CardDescription>
                                Hubungkan akun pemilik channel YouTube melalui OAuth 2.0 agar operator dapat membalas komentar langsung dari Melati.
                            </CardDescription>
                        </div>
                        {isConnected ? (
                            <Badge
                                variant="outline"
                                className="gap-1 border-emerald-500/30 bg-emerald-500/10 text-emerald-700 dark:text-emerald-400"
                            >
                                <CheckCircle2 className="size-3.5" />
                                Terhubung
                            </Badge>
                        ) : needsReauth ? (
                            <Badge
                                variant="outline"
                                className="gap-1 border-amber-500/40 bg-amber-500/10 text-amber-800 dark:text-amber-300"
                            >
                                <AlertTriangle className="size-3.5" />
                                Perlu dihubungkan ulang
                            </Badge>
                        ) : (
                            <Badge variant="outline" className="text-muted-foreground gap-1">
                                <XCircle className="size-3.5" />
                                Belum terhubung
                            </Badge>
                        )}
                    </div>
                </CardHeader>

                <CardContent className="space-y-4">
                    {oauthError ? (
                        <div
                            role="alert"
                            className="flex items-start gap-2 rounded-md border border-red-500/30 bg-red-500/10 px-3 py-2 text-xs text-red-700 dark:text-red-400"
                        >
                            <XCircle className="mt-0.5 size-4 shrink-0" />
                            <span>{oauthError}</span>
                        </div>
                    ) : null}

                    {!oauthConfigured ? (
                        <div
                            role="alert"
                            className="flex items-start gap-2 rounded-md border border-amber-500/30 bg-amber-500/10 px-3 py-2 text-xs text-amber-800 dark:text-amber-300"
                        >
                            <AlertTriangle className="mt-0.5 size-4 shrink-0" />
                            <span>
                                Kredensial OAuth YouTube (<code>YOUTUBE_OAUTH_CLIENT_ID</code>, <code>YOUTUBE_OAUTH_CLIENT_SECRET</code>,{' '}
                                <code>YOUTUBE_OAUTH_REDIRECT_URI</code>) belum dikonfigurasi di file <code>.env</code>.
                            </span>
                        </div>
                    ) : null}

                    {needsReauth ? (
                        <div
                            role="alert"
                            className="flex items-start gap-2 rounded-md border border-amber-500/30 bg-amber-500/10 px-3 py-2 text-xs text-amber-800 dark:text-amber-300"
                        >
                            <AlertTriangle className="mt-0.5 size-4 shrink-0" />
                            <span>{connection?.last_error || 'Token akses YouTube telah dicabut atau kedaluwarsa. Hubungkan ulang sekarang.'}</span>
                        </div>
                    ) : null}

                    {connection?.channel_mismatch ? (
                        <div
                            role="alert"
                            className="flex items-start gap-2 rounded-md border border-red-500/30 bg-red-500/10 px-3 py-2 text-xs text-red-700 dark:text-red-400"
                        >
                            <AlertTriangle className="mt-0.5 size-4 shrink-0" />
                            <span>
                                Peringatan: ID channel yang terhubung (<code>{connection.external_channel_id}</code>) tidak sama dengan{' '}
                                <code>YOUTUBE_CHANNEL_ID</code> di <code>.env</code> (<code>{connection.configured_channel_id}</code>).
                            </span>
                        </div>
                    ) : null}

                    {(isConnected || needsReauth) && connection ? (
                        <dl className="bg-muted/40 grid grid-cols-1 gap-3 rounded-lg border p-3 text-xs sm:grid-cols-2">
                            <div>
                                <dt className="text-muted-foreground">Nama Channel</dt>
                                <dd className="text-foreground mt-0.5 font-medium">{connection.channel_title || '-'}</dd>
                            </div>
                            <div>
                                <dt className="text-muted-foreground">ID Channel</dt>
                                <dd className="text-foreground mt-0.5 font-mono text-[11px]">{connection.external_channel_id || '-'}</dd>
                            </div>
                            <div>
                                <dt className="text-muted-foreground">Terhubung Sejak</dt>
                                <dd className="text-foreground mt-0.5">{formatDateTime(connection.connected_at)}</dd>
                            </div>
                            <div>
                                <dt className="text-muted-foreground">Dihubungkan Oleh</dt>
                                <dd className="text-foreground mt-0.5">{connection.connected_by_name || '-'}</dd>
                            </div>
                        </dl>
                    ) : null}

                    {connection?.app_testing ? (
                        <p className="text-muted-foreground flex items-start gap-1.5 text-xs">
                            <Info className="mt-0.5 size-3.5 shrink-0" />
                            <span>Aplikasi masih berstatus Testing di Google, koneksi dapat berakhir sekitar 7 hari dan perlu dihubungkan ulang.</span>
                        </p>
                    ) : null}

                    <div className="flex flex-wrap items-center justify-end gap-2">
                        {isConnected || needsReauth ? (
                            <>
                                <Button asChild type="button" size="sm" variant={needsReauth ? 'default' : 'outline'}>
                                    <a href={route('dashboard.admin.integrations.youtube.redirect')}>
                                        <Link2 className="mr-1.5 size-3.5" />
                                        Hubungkan ulang
                                        <ExternalLink className="ml-1 size-3 opacity-70" />
                                    </a>
                                </Button>
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="destructive"
                                    onClick={() => setConfirmDisconnect(true)}
                                    disabled={disconnecting}
                                >
                                    <Unlink className="mr-1.5 size-3.5" />
                                    Putuskan
                                </Button>
                            </>
                        ) : oauthConfigured ? (
                            <Button asChild type="button" size="sm">
                                <a href={route('dashboard.admin.integrations.youtube.redirect')}>
                                    <Link2 className="mr-1.5 size-3.5" />
                                    Hubungkan YouTube
                                    <ExternalLink className="ml-1 size-3 opacity-70" />
                                </a>
                            </Button>
                        ) : (
                            <Button type="button" size="sm" disabled>
                                <Link2 className="mr-1.5 size-3.5" />
                                Hubungkan YouTube
                            </Button>
                        )}
                    </div>
                </CardContent>
            </Card>

            <AlertDialog open={confirmDisconnect} onOpenChange={setConfirmDisconnect}>
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle>Putuskan koneksi YouTube?</AlertDialogTitle>
                        <AlertDialogDescription>
                            Token akses YouTube akan dihapus dari database. Operator tidak akan dapat mengirim balasan komentar ke YouTube sampai
                            koneksi dihubungkan kembali.
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel disabled={disconnecting}>Batal</AlertDialogCancel>
                        <AlertDialogAction
                            onClick={handleDisconnect}
                            disabled={disconnecting}
                            className="bg-destructive text-destructive-foreground hover:bg-destructive/90"
                        >
                            {disconnecting ? 'Memutuskan...' : 'Ya, putuskan'}
                        </AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>
        </>
    );
}
