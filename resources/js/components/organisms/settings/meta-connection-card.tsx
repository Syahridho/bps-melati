import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { type MetaConnectionSummary } from '@/types/settings';
import { router } from '@inertiajs/react';
import { CheckCircle2, LoaderCircle, RefreshCw, ShieldAlert } from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';

function statusLabel(status: string): string {
    return (
        {
            valid: 'Valid',
            expiring: 'Akan kedaluwarsa',
            invalid: 'Tidak valid',
            unchecked: 'Belum diperiksa',
            missing: 'Belum dikonfigurasi',
        }[status] ?? status
    );
}

export function MetaConnectionCard({ connection }: { connection?: MetaConnectionSummary | null }) {
    const [processing, setProcessing] = useState(false);
    const status = connection?.token_status ?? 'missing';
    const healthy = status === 'valid' || status === 'expiring';

    const testConnection = () => {
        if (processing) {
            return;
        }

        setProcessing(true);
        router.post(
            route('dashboard.admin.integrations.meta.test'),
            {},
            {
                preserveScroll: true,
                onSuccess: () => toast.success('Pemeriksaan token Meta selesai.'),
                onError: () => toast.error('Gagal memeriksa token Meta.'),
                onFinish: () => setProcessing(false),
            },
        );
    };

    return (
        <Card>
            <CardHeader className="flex flex-row items-start justify-between gap-3 space-y-0">
                <div>
                    <CardTitle>Token Meta (Facebook & Instagram)</CardTitle>
                    <CardDescription>Status token, Page Access Token Facebook, dan izin balasan komentar.</CardDescription>
                </div>
                <Badge variant="outline" className={healthy ? 'border-emerald-500/30 text-emerald-700 dark:text-emerald-400' : 'border-amber-500/40 text-amber-700 dark:text-amber-300'}>
                    {healthy ? <CheckCircle2 className="mr-1 size-3" /> : <ShieldAlert className="mr-1 size-3" />}
                    {statusLabel(status)}
                </Badge>
            </CardHeader>
            <CardContent className="space-y-3 text-sm">
                <dl className="grid gap-2 sm:grid-cols-2">
                    <div>
                        <dt className="text-muted-foreground text-xs">Token</dt>
                        <dd className="font-mono">{connection?.configured ? `••••${connection.token_last_four ?? ''}` : 'Belum diisi di .env'}</dd>
                    </div>
                    <div>
                        <dt className="text-muted-foreground text-xs">Jenis</dt>
                        <dd>{connection?.token_type ?? '-'}</dd>
                    </div>
                    <div>
                        <dt className="text-muted-foreground text-xs">Kedaluwarsa</dt>
                        <dd>{connection?.never_expires ? 'Tidak kedaluwarsa' : connection?.expires_at ? new Date(connection.expires_at).toLocaleString('id-ID') : '-'}</dd>
                    </div>
                    <div>
                        <dt className="text-muted-foreground text-xs">Terakhir diperiksa</dt>
                        <dd>{connection?.last_checked_at ? new Date(connection.last_checked_at).toLocaleString('id-ID') : 'Belum pernah'}</dd>
                    </div>
                </dl>

                <div>
                    <p className="text-muted-foreground text-xs">Izin</p>
                    <p className="break-words">{connection?.scopes?.length ? connection.scopes.join(', ') : '-'}</p>
                </div>

                {connection?.app_credentials_warning && (
                    <p role="alert" className="rounded-md border border-amber-500/40 bg-amber-500/10 px-3 py-2 text-xs text-amber-800 dark:text-amber-300">
                        {connection.app_credentials_warning}
                    </p>
                )}

                {connection?.facebook && (
                    <div className="space-y-2 rounded-md border p-3 text-xs">
                        <div className="flex items-center justify-between gap-2">
                            <span className="font-semibold">Facebook Page ({connection.facebook.page_id ?? '-'})</span>
                            <Badge
                                variant="outline"
                                className={
                                    connection.facebook.ok
                                        ? 'border-emerald-500/30 text-emerald-700 dark:text-emerald-400'
                                        : 'border-destructive/40 text-destructive'
                                }
                            >
                                {connection.facebook.ok ? 'Siap membalas' : 'Perlu perbaikan'}
                            </Badge>
                        </div>
                        <p className="text-muted-foreground">{connection.facebook.message}</p>
                        <div className="flex flex-wrap gap-1.5">
                            {connection.facebook.required_permissions.map((perm) => (
                                <Badge
                                    key={perm.scope}
                                    variant="outline"
                                    className={
                                        perm.granted
                                            ? 'border-emerald-500/30 bg-emerald-500/10 text-[10px] text-emerald-700 dark:text-emerald-300'
                                            : 'border-destructive/40 bg-destructive/10 text-destructive text-[10px]'
                                    }
                                >
                                    {perm.scope}: {perm.granted ? 'Terpenuhi' : 'Kurang'}
                                </Badge>
                            ))}
                        </div>
                        {connection.facebook.missing_permissions.length > 0 && (
                            <p className="text-muted-foreground">
                                Tambahkan izin yang kurang di Meta App Dashboard lalu hubungkan ulang token.
                            </p>
                        )}
                    </div>
                )}

                {connection?.instagram && (
                    <div className="space-y-1 rounded-md border p-3 text-xs">
                        <div className="flex items-center justify-between gap-2">
                            <span className="font-semibold">
                                Instagram ({connection.instagram.ig_username ? `@${connection.instagram.ig_username}` : (connection.instagram.ig_user_id ?? '-')})
                            </span>
                            <Badge
                                variant="outline"
                                className={
                                    connection.instagram.ok
                                        ? 'border-emerald-500/30 text-emerald-700 dark:text-emerald-400'
                                        : 'border-amber-500/40 text-amber-700 dark:text-amber-300'
                                }
                            >
                                {connection.instagram.ok ? 'Aktif' : 'Perlu izin'}
                            </Badge>
                        </div>
                        <p className="text-muted-foreground">{connection.instagram.message}</p>
                    </div>
                )}

                {connection?.dm && (
                    <div className="space-y-1.5 rounded-md border p-3 text-xs">
                        <div className="flex items-center justify-between gap-2">
                            <span className="font-semibold">Izin DM (Private Reply)</span>
                            <Badge
                                variant="outline"
                                className={
                                    connection.dm.facebook_messaging_granted && connection.dm.instagram_messaging_granted
                                        ? 'border-emerald-500/30 text-emerald-700 dark:text-emerald-400'
                                        : 'border-amber-500/40 text-amber-700 dark:text-amber-300'
                                }
                            >
                                {connection.dm.facebook_messaging_granted && connection.dm.instagram_messaging_granted
                                    ? 'Siap'
                                    : 'Sebagian / Kurang'}
                            </Badge>
                        </div>
                        <div className="flex flex-wrap gap-1.5">
                            <Badge
                                variant="outline"
                                className={
                                    connection.dm.facebook_messaging_granted
                                        ? 'border-emerald-500/30 text-emerald-700 dark:text-emerald-400'
                                        : 'border-amber-500/40 text-amber-700 dark:text-amber-300'
                                }
                            >
                                Facebook ({connection.dm.facebook_required_scope}):{' '}
                                {connection.dm.facebook_messaging_granted ? 'Terpenuhi' : 'Kurang'}
                            </Badge>
                            <Badge
                                variant="outline"
                                className={
                                    connection.dm.instagram_messaging_granted
                                        ? 'border-emerald-500/30 text-emerald-700 dark:text-emerald-400'
                                        : 'border-amber-500/40 text-amber-700 dark:text-amber-300'
                                }
                            >
                                Instagram ({connection.dm.instagram_granted_scope ?? connection.dm.instagram_accepted_scopes.join(' / ')}):{' '}
                                {connection.dm.instagram_messaging_granted ? 'Terpenuhi' : 'Kurang'}
                            </Badge>
                        </div>
                        {(!connection.dm.facebook_messaging_granted || !connection.dm.instagram_messaging_granted) && (
                            <p className="text-amber-700 dark:text-amber-400">
                                Opsi DM dinonaktifkan untuk platform yang izinnya belum terpenuhi.
                            </p>
                        )}
                        {connection.is_development_mode && (
                            <p className="text-muted-foreground">Mode pengembangan: DM hanya sampai ke akun ber-peran di app.</p>
                        )}
                    </div>
                )}

                {connection?.last_error && (
                    <p role="alert" className="rounded-md border border-amber-500/40 bg-amber-500/10 px-3 py-2 text-xs text-amber-800 dark:text-amber-300">
                        {connection.last_error}
                        {connection.last_error_code ? ` (kode ${connection.last_error_code})` : ''}
                    </p>
                )}

                <Button type="button" variant="outline" size="sm" className="gap-2" onClick={testConnection} disabled={processing}>
                    {processing ? <LoaderCircle className="size-4 animate-spin" /> : <RefreshCw className="size-4" />}
                    Uji koneksi
                </Button>
            </CardContent>
        </Card>
    );
}
