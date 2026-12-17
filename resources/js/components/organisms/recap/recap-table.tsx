import { Table, TableBody, TableCell, TableFooter, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { REKAP_COLUMNS } from '@/lib/rekap-constants';
import { cn } from '@/lib/utils';
import { type RekapRow, type RekapTableColumn, type RekapTotals } from '@/types/recap';

interface RekapTableProps {
    rows: RekapRow[];
    totals: RekapTotals;
    periodLabel: string;
    showExpired?: boolean;
}

const formatNumber = (value: number | string | null | undefined) => (typeof value === 'number' ? value.toLocaleString('id-ID') : (value ?? 0));

const cleanChannelLabel = (label: string) => label.replace(/^-+\s*/, '');

export function RekapTable({ rows, totals, periodLabel, showExpired = true }: RekapTableProps) {
    const visibleColumns = showExpired ? REKAP_COLUMNS : REKAP_COLUMNS.filter((column) => column.key !== 'kedaluwarsa');
    const totalCols = visibleColumns.length + 1;
    const dataColWidth = showExpired ? 'w-[11.67%]' : 'w-[14%]';

    return (
        <div className="bg-card overflow-x-auto rounded-md border">
            <Table className="w-full min-w-[720px] table-fixed border-collapse text-sm">
                <colgroup>
                    <col className="w-[30%]" />
                    {visibleColumns.map((column) => (
                        <col key={column.key} className={dataColWidth} />
                    ))}
                </colgroup>

                <TableHeader>
                    <TableRow className="hover:bg-transparent">
                        <TableHead
                            colSpan={totalCols}
                            className="dark:bg-muted text-foreground bg-white py-2 text-center text-sm font-medium uppercase"
                        >
                            Rekap Pengaduan BPS Provinsi Riau
                        </TableHead>
                    </TableRow>
                    <TableRow className="hover:bg-transparent">
                        <TableHead
                            colSpan={totalCols}
                            className="text-foreground dark:bg-muted bg-white py-1.5 text-center text-sm font-medium uppercase"
                        >
                            Bulan {periodLabel}
                        </TableHead>
                    </TableRow>
                    <TableRow className="hover:bg-transparent">
                        <TableHead rowSpan={2} className="bg-card text-foreground sticky left-0 z-10 border-r py-2 text-center align-middle text-sm font-medium">
                            Sumber Kanal
                        </TableHead>
                        <TableHead colSpan={2} className="text-foreground border-r py-1.5 text-center text-sm font-medium whitespace-nowrap">
                            Pengaduan
                        </TableHead>
                        <TableHead
                            rowSpan={2}
                            className="text-foreground border-r py-2 text-center align-middle text-sm font-medium whitespace-normal"
                        >
                            Aspirasi
                        </TableHead>
                        <TableHead
                            rowSpan={2}
                            className="text-foreground border-r py-2 text-center align-middle text-sm font-medium whitespace-normal"
                        >
                            Permintaan Informasi
                        </TableHead>
                        <TableHead
                            rowSpan={2}
                            className={cn(
                                'text-foreground py-2 text-center align-middle text-sm font-medium whitespace-nowrap',
                                showExpired && 'border-r',
                            )}
                        >
                            Jumlah
                        </TableHead>
                        {showExpired && (
                            <TableHead rowSpan={2} className="py-2 text-center align-middle text-sm font-medium whitespace-nowrap text-rose-700 dark:text-rose-300">
                                Kedaluwarsa
                            </TableHead>
                        )}
                    </TableRow>
                    <TableRow className="hover:bg-transparent">
                        <TableHead className="text-muted-foreground border-r py-1 text-center text-xs font-normal whitespace-nowrap">PST</TableHead>
                        <TableHead className="text-muted-foreground border-r py-1 text-center text-xs font-normal whitespace-nowrap">
                            NonPST
                        </TableHead>
                    </TableRow>
                </TableHeader>

                <TableBody>
                    {rows.length === 0 ? (
                        <TableRow>
                            <TableCell colSpan={totalCols} className="text-muted-foreground py-10 text-center text-sm">
                                Belum ada data untuk periode ini.
                            </TableCell>
                        </TableRow>
                    ) : (
                        rows.map((row) => <RekapTableRow key={row.channel} row={row} columns={visibleColumns} />)
                    )}
                </TableBody>

                <TableFooter>
                    <TableRow className="bg-muted/50 hover:bg-muted/50">
                        <TableCell className="bg-muted text-foreground sticky left-0 z-10 h-9 border-r py-1.5 pr-4 pl-4 text-sm font-medium uppercase">
                            Total
                        </TableCell>
                        {visibleColumns.map((column) => (
                            <ValueCell key={column.key} isTotal={column.key === 'jumlah'} className="font-medium">
                                {formatNumber(totals[column.key])}
                            </ValueCell>
                        ))}
                    </TableRow>
                </TableFooter>
            </Table>
        </div>
    );
}

function ValueCell({ children, isTotal = false, className }: { children: React.ReactNode; isTotal?: boolean; className?: string }) {
    return (
        <TableCell className={cn('h-9 py-1.5 text-center text-sm whitespace-nowrap tabular-nums', isTotal && 'bg-muted/40 font-medium', className)}>
            {children}
        </TableCell>
    );
}

function RekapTableRow({ row, columns }: { row: RekapRow; columns: RekapTableColumn[] }) {
    const children = row.children ?? [];
    const hasChildren = children.length > 0;

    return (
        <>
            <TableRow className={cn(hasChildren ? 'bg-muted/50 hover:bg-muted/50 font-medium' : 'hover:bg-muted/40')}>
                <TableCell
                    className={cn(
                        'sticky left-0 z-10 min-h-9 border-r py-1.5 pr-4 pl-4 text-left text-sm break-words whitespace-normal',
                        hasChildren ? 'bg-muted font-medium' : 'bg-card font-normal',
                    )}
                >
                    {row.channel}
                </TableCell>

                {hasChildren ? (
                    <TableCell colSpan={columns.length} className="bg-muted/50 h-9 py-1.5" />
                ) : (
                    columns.map((column) => (
                        <ValueCell key={column.key} isTotal={column.key === 'jumlah'}>
                            {formatNumber(row[column.key])}
                        </ValueCell>
                    ))
                )}
            </TableRow>

            {children.map((child) => (
                <TableRow key={`${row.channel}-${child.channel}`} className="hover:bg-muted/40">
                    <TableCell className="text-muted-foreground bg-card sticky left-0 z-10 min-h-9 border-r py-1.5 pr-4 pl-8 text-left text-sm font-normal break-words whitespace-normal">
                        {cleanChannelLabel(child.channel)}
                    </TableCell>
                    {columns.map((column) => (
                        <ValueCell key={column.key} isTotal={column.key === 'jumlah'}>
                            {formatNumber(child[column.key])}
                        </ValueCell>
                    ))}
                </TableRow>
            ))}
        </>
    );
}
