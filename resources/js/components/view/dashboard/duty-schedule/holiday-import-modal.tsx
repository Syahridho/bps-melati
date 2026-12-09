import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Skeleton } from '@/components/ui/skeleton';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Download, FileSpreadsheet, LoaderCircle, Upload, X } from 'lucide-react';
import { useRef, useState } from 'react';
import { toast } from 'sonner';

interface HolidayPreviewRow {
    row_number: number;
    date: string | null;
    date_raw: string;
    name: string;
    type: string | null;
    type_label: string;
    status: 'valid' | 'duplicate' | 'error';
    message: string | null;
}

interface HolidayPreviewSummary {
    total: number;
    valid: number;
    duplicate: number;
    error: number;
}

interface HolidayImportModalProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    holidayTypes: Record<string, string>;
    onImported: () => void;
}

const MAX_FILE_SIZE_BYTES = 2 * 1024 * 1024;
const ALLOWED_EXTENSIONS = ['.xlsx', '.xls', '.csv'];

function formatFileSize(bytes: number): string {
    if (bytes < 1024) {
        return `${bytes} B`;
    }
    if (bytes < 1024 * 1024) {
        return `${(bytes / 1024).toFixed(1)} KB`;
    }

    return `${(bytes / (1024 * 1024)).toFixed(2)} MB`;
}

export function HolidayImportModal({ open, onOpenChange, holidayTypes, onImported }: HolidayImportModalProps) {
    const fileInputRef = useRef<HTMLInputElement | null>(null);

    const [file, setFile] = useState<File | null>(null);
    const [dragOver, setDragOver] = useState(false);
    const [fileError, setFileError] = useState<string | null>(null);
    const [parsing, setParsing] = useState(false);
    const [importing, setImporting] = useState(false);
    const [rows, setRows] = useState<HolidayPreviewRow[]>([]);
    const [summary, setSummary] = useState<HolidayPreviewSummary | null>(null);
    const [duplicateMode, setDuplicateMode] = useState<'skip' | 'overwrite'>('skip');

    const validTypeLabels = Object.values(holidayTypes).join(', ');

    const resetState = () => {
        setFile(null);
        setDragOver(false);
        setFileError(null);
        setParsing(false);
        setImporting(false);
        setRows([]);
        setSummary(null);
        setDuplicateMode('skip');
        if (fileInputRef.current) {
            fileInputRef.current.value = '';
        }
    };

    const handleOpenChange = (nextOpen: boolean) => {
        if (!nextOpen && !importing) {
            resetState();
        }
        onOpenChange(nextOpen);
    };

    const processSelectedFile = async (selected: File) => {
        const lowerName = selected.name.toLowerCase();
        const hasValidExt = ALLOWED_EXTENSIONS.some((ext) => lowerName.endsWith(ext));

        if (!hasValidExt) {
            setFile(null);
            setRows([]);
            setSummary(null);
            setFileError('Format file tidak didukung. Gunakan .xlsx, .xls, atau .csv.');
            return;
        }

        if (selected.size > MAX_FILE_SIZE_BYTES) {
            setFile(null);
            setRows([]);
            setSummary(null);
            setFileError('Ukuran file melebihi batas maksimal 2 MB.');
            return;
        }

        setFile(selected);
        setFileError(null);
        setParsing(true);
        setRows([]);
        setSummary(null);

        try {
            const csrf = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';
            const formData = new FormData();
            formData.append('file', selected);

            const response = await fetch(route('dashboard.admin.holidays.import.preview'), {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrf,
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: formData,
            });

            const data = (await response.json().catch(() => ({}))) as {
                message?: string;
                errors?: Record<string, string[]>;
                rows?: HolidayPreviewRow[];
                summary?: HolidayPreviewSummary;
            };

            if (!response.ok) {
                const msg = data.errors?.file?.[0] ?? data.message ?? 'Gagal memvalidasi file Excel.';
                setFileError(msg);
                return;
            }

            setRows(data.rows ?? []);
            setSummary(data.summary ?? { total: 0, valid: 0, duplicate: 0, error: 0 });
        } catch {
            setFileError('Gagal menghubungi server saat memvalidasi file.');
        } finally {
            setParsing(false);
        }
    };

    const importableRows = rows.filter((row) => row.status === 'valid' || (duplicateMode === 'overwrite' && row.status === 'duplicate'));
    const importableCount = importableRows.length;

    const handleConfirmImport = async () => {
        if (importableCount === 0 || importing) {
            return;
        }

        setImporting(true);
        try {
            const csrf = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';
            const payloadRows = importableRows.map((row) => ({
                date: row.date,
                name: row.name,
                type: row.type,
            }));

            const response = await fetch(route('dashboard.admin.holidays.import'), {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrf,
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify({
                    duplicate_mode: duplicateMode,
                    rows: payloadRows,
                }),
            });

            const data = (await response.json().catch(() => ({}))) as { message?: string };

            if (!response.ok) {
                toast.error(data.message ?? 'Gagal mengimpor hari libur.');
                return;
            }

            toast.success(data.message ?? `${importableCount} hari libur berhasil diimpor.`);
            resetState();
            onOpenChange(false);
            onImported();
        } catch {
            toast.error('Gagal menghubungi server saat mengimpor.');
        } finally {
            setImporting(false);
        }
    };

    return (
        <Dialog open={open} onOpenChange={handleOpenChange}>
            <DialogContent className="flex max-h-[85vh] w-[calc(100vw-2rem)] max-w-3xl flex-col gap-0 overflow-hidden p-0">
                <DialogHeader className="border-b px-6 py-4">
                    <DialogTitle>Import Hari Libur</DialogTitle>
                    <DialogDescription>Masukkan banyak hari libur sekaligus dari file Excel.</DialogDescription>
                </DialogHeader>

                <div className="flex-1 space-y-4 overflow-y-auto px-6 py-4">
                    {/* Langkah 1: Template */}
                    <div className="bg-muted/30 flex flex-col gap-3 rounded-lg border p-3.5 sm:flex-row sm:items-center sm:justify-between">
                        <div className="space-y-1">
                            <p className="text-xs font-medium">1. Template Excel</p>
                            <p className="text-muted-foreground text-xs">Belum punya template? Unduh dulu, isi, lalu unggah di bawah.</p>
                            <p className="text-muted-foreground text-[11px]">
                                Kolom wajib: <code className="text-foreground">tanggal</code> (YYYY-MM-DD / DD/MM/YYYY),{' '}
                                <code className="text-foreground">nama</code>, <code className="text-foreground">jenis</code> ({validTypeLabels}).
                            </p>
                        </div>
                        <Button asChild variant="outline" size="sm" className="shrink-0 gap-1.5">
                            <a href={route('dashboard.admin.holidays.template')} download>
                                <Download className="size-4" />
                                Unduh Template
                            </a>
                        </Button>
                    </div>

                    {/* Langkah 2: Dropzone */}
                    <div className="space-y-2">
                        <p className="text-xs font-medium">2. Unggah File</p>
                        <input
                            ref={fileInputRef}
                            type="file"
                            accept=".xlsx,.xls,.csv"
                            className="sr-only"
                            onChange={(e) => {
                                const selected = e.target.files?.[0];
                                if (selected) {
                                    void processSelectedFile(selected);
                                }
                            }}
                        />
                        <div
                            role="button"
                            tabIndex={0}
                            aria-label="Unggah file Excel hari libur"
                            onClick={() => fileInputRef.current?.click()}
                            onKeyDown={(e) => {
                                if (e.key === 'Enter' || e.key === ' ') {
                                    e.preventDefault();
                                    fileInputRef.current?.click();
                                }
                            }}
                            onDragOver={(e) => {
                                e.preventDefault();
                                setDragOver(true);
                            }}
                            onDragLeave={() => setDragOver(false)}
                            onDrop={(e) => {
                                e.preventDefault();
                                setDragOver(false);
                                const dropped = e.dataTransfer.files?.[0];
                                if (dropped) {
                                    void processSelectedFile(dropped);
                                }
                            }}
                            className={`flex cursor-pointer flex-col items-center justify-center gap-2 rounded-lg border-2 border-dashed p-5 text-center transition-colors focus-visible:ring-2 focus-visible:outline-none ${
                                dragOver
                                    ? 'border-primary bg-primary/5'
                                    : fileError
                                      ? 'border-destructive/60 bg-destructive/5'
                                      : 'border-border hover:border-primary/60 hover:bg-muted/30'
                            }`}
                        >
                            {file ? (
                                <div className="flex w-full items-center justify-between gap-3 text-left">
                                    <div className="flex min-w-0 items-center gap-2.5">
                                        <FileSpreadsheet className="text-primary size-5 shrink-0" />
                                        <div className="min-w-0">
                                            <p className="truncate text-sm font-medium">{file.name}</p>
                                            <p className="text-muted-foreground text-xs">{formatFileSize(file.size)}</p>
                                        </div>
                                    </div>
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="sm"
                                        aria-label="Hapus file terpilih"
                                        onClick={(e) => {
                                            e.stopPropagation();
                                            resetState();
                                        }}
                                        className="shrink-0 gap-1 text-xs"
                                    >
                                        <X className="size-3.5" />
                                        Hapus
                                    </Button>
                                </div>
                            ) : (
                                <>
                                    <Upload className="text-muted-foreground size-6" />
                                    <p className="text-sm font-medium">Seret & lepas file Excel di sini, atau klik untuk memilih</p>
                                    <p className="text-muted-foreground text-xs">Format .xlsx / .xls / .csv, maks 2 MB</p>
                                </>
                            )}
                        </div>
                        {fileError && (
                            <p role="alert" className="text-destructive text-xs">
                                {fileError}
                            </p>
                        )}
                    </div>

                    {/* Langkah 3: Preview & Validasi */}
                    {parsing && (
                        <div className="space-y-2" aria-busy="true">
                            <span className="sr-only">Memvalidasi isi file...</span>
                            <Skeleton className="h-4 w-56" />
                            <Skeleton className="h-32 w-full rounded-md" />
                        </div>
                    )}

                    {!parsing && summary && (
                        <div className="space-y-3">
                            <div className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                                <p className="text-xs font-medium">
                                    3. Preview & Validasi:{' '}
                                    <span className="text-muted-foreground font-normal">
                                        {summary.valid} baris valid, {summary.error} baris error, {summary.duplicate} duplikat
                                    </span>
                                </p>

                                {summary.duplicate > 0 && (
                                    <div className="flex flex-wrap items-center gap-3 text-xs">
                                        <label className="flex cursor-pointer items-center gap-1.5">
                                            <input
                                                type="radio"
                                                name="holiday_duplicate_mode"
                                                checked={duplicateMode === 'skip'}
                                                onChange={() => setDuplicateMode('skip')}
                                            />
                                            <span>Lewati duplikat</span>
                                        </label>
                                        <label className="flex cursor-pointer items-center gap-1.5">
                                            <input
                                                type="radio"
                                                name="holiday_duplicate_mode"
                                                checked={duplicateMode === 'overwrite'}
                                                onChange={() => setDuplicateMode('overwrite')}
                                            />
                                            <span>Timpa data lama</span>
                                        </label>
                                    </div>
                                )}
                            </div>

                            {rows.length === 0 ? (
                                <p className="text-muted-foreground rounded-md border px-3 py-6 text-center text-xs">
                                    File tidak berisi baris data hari libur.
                                </p>
                            ) : (
                                <div className="max-h-[300px] overflow-auto rounded-md border">
                                    <Table>
                                        <TableHeader>
                                            <TableRow>
                                                <TableHead className="w-14">Baris</TableHead>
                                                <TableHead className="whitespace-nowrap">Tanggal</TableHead>
                                                <TableHead>Nama</TableHead>
                                                <TableHead className="whitespace-nowrap">Jenis</TableHead>
                                                <TableHead>Status</TableHead>
                                            </TableRow>
                                        </TableHeader>
                                        <TableBody>
                                            {rows.map((row) => (
                                                <TableRow key={row.row_number} className={row.status === 'error' ? 'bg-destructive/5' : undefined}>
                                                    <TableCell className="text-muted-foreground text-xs tabular-nums">{row.row_number}</TableCell>
                                                    <TableCell className="text-xs whitespace-nowrap tabular-nums">
                                                        {row.date ?? (row.date_raw || '-')}
                                                    </TableCell>
                                                    <TableCell className="text-xs font-medium">{row.name || '-'}</TableCell>
                                                    <TableCell className="text-xs whitespace-nowrap">{row.type_label}</TableCell>
                                                    <TableCell className="text-xs">
                                                        {row.status === 'valid' && <Badge variant="secondary">Valid</Badge>}
                                                        {row.status === 'duplicate' && (
                                                            <div className="space-y-0.5">
                                                                <Badge variant="outline">Duplikat</Badge>
                                                                {row.message && <p className="text-muted-foreground text-[11px]">{row.message}</p>}
                                                            </div>
                                                        )}
                                                        {row.status === 'error' && (
                                                            <div className="space-y-0.5">
                                                                <Badge variant="destructive">Error</Badge>
                                                                {row.message && <p className="text-destructive text-[11px]">{row.message}</p>}
                                                            </div>
                                                        )}
                                                    </TableCell>
                                                </TableRow>
                                            ))}
                                        </TableBody>
                                    </Table>
                                </div>
                            )}
                        </div>
                    )}
                </div>

                <DialogFooter className="border-t px-6 py-3">
                    <Button type="button" variant="outline" onClick={() => handleOpenChange(false)} disabled={importing}>
                        Batal
                    </Button>
                    <Button type="button" onClick={() => void handleConfirmImport()} disabled={parsing || importing || importableCount === 0}>
                        {importing && <LoaderCircle className="mr-1.5 size-4 animate-spin" />}
                        Import {importableCount} Data
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
