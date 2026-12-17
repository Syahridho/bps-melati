import { RekapExpiredSelect } from '@/components/molecules/recap-expired-select';
import { RekapPeriodFilter } from '@/components/molecules/recap-period-filter';
import { RekapStatusSelect } from '@/components/molecules/recap-status-select';
import { RekapPrintActions } from '@/components/organisms/recap/recap-print-actions';
import { RekapTable } from '@/components/organisms/recap/recap-table';
import { useRekapFilters } from '@/hooks/use-rekap-filters';
import AdminPage from '@/layouts/dashboard/page';
import { MonthlyRecapProps } from '@/types/recap';

export default function MonthlyRecapView({
    rows,
    totals,
    year,
    month,
    status = 'all',
    kedaluwarsa = '1',
    years,
    months,
    periodLabel,
}: MonthlyRecapProps) {
    const showExpired = kedaluwarsa !== '0';

    const { rolePrefix, printUrl, excelUrl, exportOpen, setExportOpen, handleParamChange, handlePrint } = useRekapFilters({
        routeKey: 'monthly-recap',
        queryParams: { year, month, status, kedaluwarsa },
        exportPrefix: 'Rekap-Bulanan',
        exportPeriode: periodLabel.replace(/\s+/g, '-'),
    });

    return (
        <AdminPage
            title="Rekap Bulanan"
            description={`Rekapitulasi laporan bulan ${periodLabel} (Status: ${status === 'proses' ? 'Proses' : status === 'selesai' ? 'Selesai' : 'Semua'})`}
            breadcrumbs={[
                { title: 'Rekap', href: route(`${rolePrefix}monthly-recap.index`) },
                { title: 'Bulanan', href: route(`${rolePrefix}monthly-recap.index`) },
            ]}
        >
            <div className="flex flex-col gap-4 pb-10">
                <div className="flex flex-wrap items-center gap-3">
                    <div className="grid w-full grid-cols-1 gap-2 sm:flex sm:w-auto sm:flex-wrap sm:items-center">
                        <RekapPeriodFilter
                            year={year}
                            years={years}
                            onYearChange={(y) => handleParamChange('year', y)}
                            monthOrSemester={month}
                            monthOrSemesters={months}
                            onMonthOrSemesterChange={(m) => handleParamChange('month', m)}
                            secondaryPlaceholder="Pilih bulan"
                            yearTriggerClassName="w-full sm:w-36"
                            secondaryTriggerClassName="w-full sm:w-48"
                        />

                        <RekapStatusSelect value={status} onValueChange={(val) => handleParamChange('status', val)} />

                        <RekapExpiredSelect value={kedaluwarsa} onValueChange={(val) => handleParamChange('kedaluwarsa', val)} />

                        <RekapPrintActions
                            excelUrl={excelUrl}
                            printUrl={printUrl}
                            exportOpen={exportOpen}
                            onExportOpenChange={setExportOpen}
                            onPrint={handlePrint}
                            dialogTitle={`Export PDF — Rekap Bulanan ${periodLabel}`}
                            frameTitle={`Pratinjau rekap ${periodLabel}`}
                        />
                    </div>
                </div>

                <RekapTable rows={rows} totals={totals} periodLabel={periodLabel} showExpired={showExpired} />
            </div>
        </AdminPage>
    );
}
