import { LeaveAttachment } from '@/components/molecules/leave-attachment';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Textarea } from '@/components/ui/textarea';
import { type LeaveRequestItem } from '@/types/duty-schedule';
import { Check, X } from 'lucide-react';
import { useState } from 'react';

interface LeaveRequestsTabProps {
    leaveRequests: LeaveRequestItem[];
    processing: boolean;
    onApprove: (id: number, note: string) => void;
    onReject: (id: number, note: string) => void;
}

function statusVariant(status: string): 'default' | 'secondary' | 'destructive' | 'outline' {
    return status === 'approved' ? 'default' : status === 'rejected' ? 'destructive' : status === 'pending' ? 'secondary' : 'outline';
}

function formatDate(value: string): string {
    return new Date(`${value}T00:00:00`).toLocaleDateString('id-ID', { day: '2-digit', month: 'short', year: 'numeric' });
}

export default function LeaveRequestsTab({ leaveRequests, processing, onApprove, onReject }: LeaveRequestsTabProps) {
    const [target, setTarget] = useState<{ leave: LeaveRequestItem; action: 'approve' | 'reject' } | null>(null);
    const [note, setNote] = useState('');

    const pending = leaveRequests.filter((leave) => leave.status === 'pending');
    const history = leaveRequests.filter((leave) => leave.status !== 'pending');

    const open = (leave: LeaveRequestItem, action: 'approve' | 'reject') => {
        setTarget({ leave, action });
        setNote('');
    };

    const submit = () => {
        if (!target) {
            return;
        }

        if (target.action === 'approve') {
            onApprove(target.leave.id, note);
        } else {
            onReject(target.leave.id, note);
        }

        setTarget(null);
        setNote('');
    };

    return (
        <div className="space-y-4">
            <Card>
                <CardHeader className="pb-3">
                    <CardTitle className="text-base">Menunggu Keputusan ({pending.length})</CardTitle>
                </CardHeader>
                <CardContent className="space-y-3">
                    {pending.length === 0 ? (
                        <p className="text-muted-foreground text-sm">Tidak ada pengajuan yang menunggu.</p>
                    ) : (
                        pending.map((leave) => (
                            <div key={leave.id} className="flex flex-col gap-3 rounded-lg border p-3 sm:flex-row sm:items-center sm:justify-between">
                                <div className="space-y-1">
                                    <div className="flex flex-wrap items-center gap-2">
                                        <span className="font-medium">{leave.operator_name}</span>
                                        <Badge variant="secondary">{leave.type_label}</Badge>
                                        <span className="text-muted-foreground text-xs">
                                            {formatDate(leave.start_date)} – {formatDate(leave.end_date)} ({leave.days} hari)
                                        </span>
                                    </div>
                                    <p className="text-muted-foreground max-w-2xl text-sm">{leave.reason}</p>
                                    <LeaveAttachment leave={leave} variant="compact" className="pt-0.5" />
                                </div>
                                <div className="flex gap-2">
                                    <Button size="sm" disabled={processing} onClick={() => open(leave, 'approve')}>
                                        <Check className="mr-1 size-4" /> Setujui
                                    </Button>
                                    <Button size="sm" variant="destructive" disabled={processing} onClick={() => open(leave, 'reject')}>
                                        <X className="mr-1 size-4" /> Tolak
                                    </Button>
                                </div>
                            </div>
                        ))
                    )}
                </CardContent>
            </Card>

            <Card>
                <CardHeader className="pb-3">
                    <CardTitle className="text-base">Riwayat Pengajuan</CardTitle>
                </CardHeader>
                <CardContent className="overflow-x-auto">
                    {history.length === 0 ? (
                        <p className="text-muted-foreground text-sm">Belum ada riwayat.</p>
                    ) : (
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Operator</TableHead>
                                    <TableHead>Jenis</TableHead>
                                    <TableHead>Rentang</TableHead>
                                    <TableHead>Lampiran</TableHead>
                                    <TableHead>Status</TableHead>
                                    <TableHead>Catatan</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {history.map((leave) => (
                                    <TableRow key={leave.id}>
                                        <TableCell className="font-medium">{leave.operator_name}</TableCell>
                                        <TableCell>{leave.type_label}</TableCell>
                                        <TableCell className="whitespace-nowrap">
                                            {formatDate(leave.start_date)} – {formatDate(leave.end_date)}
                                        </TableCell>
                                        <TableCell>
                                            {leave.has_attachment ? (
                                                <LeaveAttachment leave={leave} variant="compact" />
                                            ) : (
                                                <span className="text-muted-foreground text-xs">-</span>
                                            )}
                                        </TableCell>
                                        <TableCell>
                                            <Badge variant={statusVariant(leave.status)}>{leave.status_label}</Badge>
                                        </TableCell>
                                        <TableCell className="max-w-64 text-sm">{leave.review_note ?? '-'}</TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    )}
                </CardContent>
            </Card>

            <Dialog open={target !== null} onOpenChange={(open) => !open && setTarget(null)}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{target?.action === 'approve' ? 'Setujui pengajuan' : 'Tolak pengajuan'}</DialogTitle>
                        <DialogDescription>
                            {target ? `${target.leave.operator_name} — ${target.leave.type_label}, ${formatDate(target.leave.start_date)} – ${formatDate(target.leave.end_date)}.` : ''}
                        </DialogDescription>
                    </DialogHeader>
                    {target?.leave.has_attachment ? (
                        <div className="space-y-1.5">
                            <Label>Lampiran</Label>
                            <LeaveAttachment leave={target.leave} variant="card" />
                        </div>
                    ) : null}
                    <div className="space-y-2">
                        <Label htmlFor="review-note">
                            Catatan {target?.action === 'reject' ? <span className="text-destructive">(wajib)</span> : '(opsional)'}
                        </Label>
                        <Textarea
                            id="review-note"
                            value={note}
                            onChange={(event) => setNote(event.target.value)}
                            placeholder={target?.action === 'reject' ? 'Alasan penolakan…' : 'Catatan tambahan…'}
                            rows={3}
                        />
                    </div>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setTarget(null)}>
                            Batal
                        </Button>
                        <Button
                            variant={target?.action === 'reject' ? 'destructive' : 'default'}
                            disabled={processing || (target?.action === 'reject' && note.trim() === '')}
                            onClick={submit}
                        >
                            {target?.action === 'approve' ? 'Setujui' : 'Tolak'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </div>
    );
}
