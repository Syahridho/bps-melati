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
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { HolidayImportModal } from '@/components/view/dashboard/duty-schedule/holiday-import-modal';
import { type HolidayItem } from '@/types/duty-schedule';
import { router } from '@inertiajs/react';
import { FileSpreadsheet, Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';

interface HolidaysTabProps {
    holidays: HolidayItem[];
    holidayYear: number;
    holidayTypes: Record<string, string>;
    processing: boolean;
    onCreate: (payload: { date: string; name: string; type: string }) => void;
    onDelete: (id: number) => void;
    onYearChange: (year: number) => void;
}

function formatDate(value: string): string {
    return new Date(`${value}T00:00:00`).toLocaleDateString('id-ID', {
        weekday: 'long',
        day: '2-digit',
        month: 'long',
        year: 'numeric',
    });
}

export default function HolidaysTab({ holidays, holidayYear, holidayTypes, processing, onCreate, onDelete, onYearChange }: HolidaysTabProps) {
    const [date, setDate] = useState('');
    const [name, setName] = useState('');
    const [type, setType] = useState('nasional');
    const [deleteTarget, setDeleteTarget] = useState<HolidayItem | null>(null);
    const [importOpen, setImportOpen] = useState(false);

    const years = [holidayYear - 1, holidayYear, holidayYear + 1];

    const submit = (event: React.FormEvent) => {
        event.preventDefault();
        onCreate({ date, name, type });
        setDate('');
        setName('');
    };

    return (
        <div className="space-y-4">
            <Card>
                <CardHeader className="flex flex-col gap-3 pb-3 sm:flex-row sm:items-start sm:justify-between">
                    <div className="min-w-0 space-y-1">
                        <CardTitle className="text-base">Tambah Hari Libur</CardTitle>
                        <p className="text-muted-foreground text-xs">
                            Isi dari SKB 3 Menteri atau kebijakan cuti bersama instansi. Tanggal yang sudah ada jadwal akan ditandai konflik, bukan
                            dihapus.
                        </p>
                    </div>
                    <Button type="button" variant="outline" size="sm" onClick={() => setImportOpen(true)} className="h-10 w-full shrink-0 gap-1.5 sm:h-8 sm:w-auto">
                        <FileSpreadsheet className="size-4" />
                        Import Excel
                    </Button>
                </CardHeader>
                <CardContent>
                    <form onSubmit={submit} className="grid gap-3 sm:grid-cols-[1fr_2fr_1fr_auto] sm:items-end">
                        <div className="space-y-1.5">
                            <Label htmlFor="holiday-date">Tanggal</Label>
                            <Input id="holiday-date" type="date" value={date} onChange={(event) => setDate(event.target.value)} required />
                        </div>
                        <div className="space-y-1.5">
                            <Label htmlFor="holiday-name">Nama</Label>
                            <Input
                                id="holiday-name"
                                value={name}
                                onChange={(event) => setName(event.target.value)}
                                placeholder="Contoh: Hari Raya Idul Fitri"
                                required
                                maxLength={255}
                            />
                        </div>
                        <div className="space-y-1.5">
                            <Label htmlFor="holiday-type">Jenis</Label>
                            <Select value={type} onValueChange={setType}>
                                <SelectTrigger id="holiday-type">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {Object.entries(holidayTypes).map(([value, label]) => (
                                        <SelectItem key={value} value={value}>
                                            {label}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>
                        <Button type="submit" disabled={processing || date === '' || name.trim() === ''}>
                            <Plus className="mr-1 size-4" /> Tambah
                        </Button>
                    </form>
                </CardContent>
            </Card>

            <Card>
                <CardHeader className="flex-row items-center justify-between gap-2 pb-3">
                    <CardTitle className="text-base">Daftar Hari Libur {holidayYear}</CardTitle>
                    <Select value={String(holidayYear)} onValueChange={(value) => onYearChange(Number(value))}>
                        <SelectTrigger className="h-8 w-28">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            {years.map((year) => (
                                <SelectItem key={year} value={String(year)}>
                                    {year}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                </CardHeader>
                <CardContent className="overflow-x-auto">
                    {holidays.length === 0 ? (
                        <p className="text-muted-foreground text-sm">Belum ada hari libur pada tahun ini. Tambahkan lewat formulir di atas.</p>
                    ) : (
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Tanggal</TableHead>
                                    <TableHead>Nama</TableHead>
                                    <TableHead>Jenis</TableHead>
                                    <TableHead className="text-right">Aksi</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {holidays.map((holiday) => (
                                    <TableRow key={holiday.id}>
                                        <TableCell className="whitespace-nowrap">{formatDate(holiday.date)}</TableCell>
                                        <TableCell className="font-medium">{holiday.name}</TableCell>
                                        <TableCell>
                                            <Badge variant={holiday.type === 'kustom' ? 'outline' : 'secondary'}>{holiday.type_label}</Badge>
                                        </TableCell>
                                        <TableCell className="text-right">
                                            <Button
                                                size="icon"
                                                variant="ghost"
                                                disabled={processing}
                                                onClick={() => setDeleteTarget(holiday)}
                                                aria-label={`Hapus ${holiday.name}`}
                                            >
                                                <Trash2 className="size-4" />
                                            </Button>
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    )}
                </CardContent>
            </Card>

            <AlertDialog open={deleteTarget !== null} onOpenChange={(open) => !open && setDeleteTarget(null)}>
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle>Hapus hari libur?</AlertDialogTitle>
                        <AlertDialogDescription>
                            {deleteTarget ? `${deleteTarget.name} (${formatDate(deleteTarget.date)}) akan dihapus.` : ''}
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel>Batal</AlertDialogCancel>
                        <AlertDialogAction
                            onClick={() => {
                                if (deleteTarget) {
                                    onDelete(deleteTarget.id);
                                }
                                setDeleteTarget(null);
                            }}
                        >
                            Hapus
                        </AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>

            <HolidayImportModal
                open={importOpen}
                onOpenChange={setImportOpen}
                holidayTypes={holidayTypes}
                onImported={() => router.reload({ only: ['holidays', 'week'] })}
            />
        </div>
    );
}
