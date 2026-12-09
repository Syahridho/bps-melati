<?php

namespace App\Services;

use App\Enums\HolidayType;
use App\Models\Holiday;
use App\Support\DutyCache;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class HolidayExcelService
{
    public function __construct(
        private readonly DutyScheduleService $dutySchedules,
    ) {}

    public function generateTemplate(): Spreadsheet
    {
        $spreadsheet = new Spreadsheet;

        // Sheet 1: Hari Libur
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Hari Libur');

        $headers = ['tanggal', 'nama', 'jenis'];
        foreach ($headers as $colIndex => $header) {
            $cell = chr(65 + $colIndex).'1';
            $sheet->setCellValue($cell, $header);
        }

        $sheet->getStyle('A1:C1')->getFont()->setBold(true);
        $sheet->getStyle('A1:C1')->getFill()
            ->setFillType(Fill::FILL_SOLID)
            ->getStartColor()->setARGB('FFF3F4F6');

        $examples = [
            ['2026-01-01', '[CONTOH - boleh dihapus] Tahun Baru 2026', HolidayType::Nasional->label()],
            ['2026-03-19', '[CONTOH - boleh dihapus] Cuti Bersama Idul Fitri', HolidayType::CutiBersama->label()],
            ['2026-08-17', '[CONTOH - boleh dihapus] Hari Kemerdekaan RI', HolidayType::Nasional->label()],
        ];

        foreach ($examples as $idx => $row) {
            $rowNumber = $idx + 2;
            $sheet->setCellValueExplicit("A{$rowNumber}", $row[0], DataType::TYPE_STRING);
            $sheet->setCellValue("B{$rowNumber}", $row[1]);
            $sheet->setCellValue("C{$rowNumber}", $row[2]);
        }

        $sheet->getStyle('A2:A200')->getNumberFormat()->setFormatCode('@');
        $sheet->getColumnDimension('A')->setWidth(16);
        $sheet->getColumnDimension('B')->setWidth(44);
        $sheet->getColumnDimension('C')->setWidth(22);

        $typeLabels = implode(',', array_values(HolidayType::options()));
        for ($r = 2; $r <= 200; $r++) {
            $validation = $sheet->getCell("C{$r}")->getDataValidation();
            $validation->setType(DataValidation::TYPE_LIST);
            $validation->setErrorStyle(DataValidation::STYLE_STOP);
            $validation->setAllowBlank(false);
            $validation->setShowDropDown(true);
            $validation->setShowInputMessage(true);
            $validation->setPromptTitle('Jenis Hari Libur');
            $validation->setPrompt('Pilih salah satu jenis yang tersedia.');
            $validation->setErrorTitle('Jenis Tidak Valid');
            $validation->setError('Silakan pilih jenis dari daftar dropdown.');
            $validation->setFormula1("\"{$typeLabels}\"");
        }

        // Sheet 2: Petunjuk
        $guide = $spreadsheet->createSheet();
        $guide->setTitle('Petunjuk');
        $guide->fromArray([
            ['Petunjuk Pengisian Template Import Hari Libur'],
            [''],
            ['Kolom', 'Keterangan', 'Contoh'],
            ['tanggal', 'Wajib diisi. Format YYYY-MM-DD atau DD/MM/YYYY.', '2026-01-01'],
            ['nama', 'Wajib diisi. Nama hari libur maksimal 255 karakter.', 'Tahun Baru 2026'],
            ['jenis', 'Wajib diisi. Pilih dari daftar jenis yang valid (boleh nama label atau kode).', implode(', ', array_values(HolidayType::options()))],
            [''],
            ['Daftar Jenis Valid (Label / Kode):'],
            ...array_map(
                static fn (HolidayType $t): array => [$t->label(), $t->value],
                HolidayType::cases(),
            ),
            [''],
            ['Aturan Duplikat:'],
            ['1. Tanggal yang muncul lebih dari sekali di dalam file akan ditandai error saat preview.'],
            ['2. Tanggal yang sudah ada di database ditandai Duplikat; saat konfirmasi Anda bisa memilih Lewati atau Timpa.'],
            ['3. Baris contoh pada sheet Hari Libur (baris 2-4) boleh dihapus atau diganti sebelum diunggah.'],
        ]);

        $guide->getStyle('A1')->getFont()->setBold(true);
        $guide->getStyle('A3:C3')->getFont()->setBold(true);
        $guide->getStyle('A8')->getFont()->setBold(true);
        $guide->getStyle('A13')->getFont()->setBold(true);
        $guide->getColumnDimension('A')->setWidth(24);
        $guide->getColumnDimension('B')->setWidth(56);
        $guide->getColumnDimension('C')->setWidth(46);

        $spreadsheet->setActiveSheetIndex(0);

        return $spreadsheet;
    }

    public function writeTemplateToString(Spreadsheet $spreadsheet): string
    {
        $writer = new Xlsx($spreadsheet);
        ob_start();
        $writer->save('php://output');

        return (string) ob_get_clean();
    }

    /**
     * @return array{
     *     rows: list<array<string, mixed>>,
     *     summary: array{total: int, valid: int, duplicate: int, error: int}
     * }
     */
    public function parseAndValidate(UploadedFile $file): array
    {
        $reader = IOFactory::createReaderForFile($file->getRealPath());
        $reader->setReadDataOnly(true);
        $spreadsheet = $reader->load($file->getRealPath());

        $sheet = $spreadsheet->getSheetByName('Hari Libur') ?? $spreadsheet->getActiveSheet();
        $rawRows = $sheet->toArray(null, false, false, false);

        if ($rawRows === []) {
            return [
                'rows' => [],
                'summary' => ['total' => 0, 'valid' => 0, 'duplicate' => 0, 'error' => 0],
            ];
        }

        // Cek header baris 1 (harus memuat tanggal, nama, jenis)
        $headerRow = array_map(
            static fn (mixed $v): string => mb_strtolower(trim((string) $v)),
            $rawRows[0] ?? [],
        );

        $hasExpectedHeader = ($headerRow[0] ?? '') === 'tanggal'
            && ($headerRow[1] ?? '') === 'nama'
            && ($headerRow[2] ?? '') === 'jenis';

        $startIndex = $hasExpectedHeader ? 1 : 0;

        $parsed = [];
        $seenDates = [];

        for ($i = $startIndex; $i < count($rawRows); $i++) {
            $row = $rawRows[$i];
            $rawDate = $row[0] ?? null;
            $rawName = trim((string) ($row[1] ?? ''));
            $rawType = trim((string) ($row[2] ?? ''));

            if (($rawDate === null || trim((string) $rawDate) === '') && $rawName === '' && $rawType === '') {
                continue;
            }

            $rowNumber = $i + 1;
            $errors = [];

            $normalizedDate = $this->parseDate($rawDate);
            if ($normalizedDate === null) {
                $errors[] = 'Format tanggal salah';
            }

            if ($rawName === '') {
                $errors[] = 'Nama kosong';
            } elseif (mb_strlen($rawName) > 255) {
                $errors[] = 'Nama maksimal 255 karakter';
            }

            $resolvedType = $this->resolveType($rawType);
            if ($resolvedType === null) {
                $errors[] = 'Jenis tidak dikenal';
            }

            if ($normalizedDate !== null) {
                if (isset($seenDates[$normalizedDate])) {
                    $errors[] = "Duplikat dalam file (baris {$seenDates[$normalizedDate]})";
                } else {
                    $seenDates[$normalizedDate] = $rowNumber;
                }
            }

            $parsed[] = [
                'row_number' => $rowNumber,
                'date' => $normalizedDate,
                'date_raw' => is_scalar($rawDate) ? (string) $rawDate : '',
                'name' => $rawName,
                'type' => $resolvedType?->value,
                'type_label' => $resolvedType?->label() ?? ($rawType !== '' ? $rawType : '-'),
                'status' => $errors !== [] ? 'error' : 'valid',
                'message' => $errors !== [] ? implode('; ', $errors) : null,
            ];
        }

        $candidateDates = array_values(array_unique(array_filter(
            array_map(static fn (array $r): ?string => $r['status'] === 'valid' ? $r['date'] : null, $parsed)
        )));

        $existingDates = [];
        if ($candidateDates !== []) {
            $existingDates = Holiday::query()
                ->whereIn('date', $candidateDates)
                ->get(['date'])
                ->mapWithKeys(static fn (Holiday $h): array => [$h->date->toDateString() => true])
                ->all();
        }

        $validCount = 0;
        $duplicateCount = 0;
        $errorCount = 0;

        foreach ($parsed as &$item) {
            if ($item['status'] === 'error') {
                $errorCount++;

                continue;
            }

            if ($item['date'] !== null && isset($existingDates[$item['date']])) {
                $item['status'] = 'duplicate';
                $item['message'] = 'Tanggal sudah terdaftar di database';
                $duplicateCount++;
            } else {
                $validCount++;
            }
        }
        unset($item);

        return [
            'rows' => $parsed,
            'summary' => [
                'total' => count($parsed),
                'valid' => $validCount,
                'duplicate' => $duplicateCount,
                'error' => $errorCount,
            ],
        ];
    }

    /**
     * @param  list<array{date: string, name: string, type: string}>  $rows
     * @return array{imported: int, overwritten: int, skipped: int, conflicts: int, years: list<int>, dates: list<string>}
     */
    public function importRows(array $rows, string $duplicateMode, int $actorId): array
    {
        $duplicateMode = $duplicateMode === 'overwrite' ? 'overwrite' : 'skip';

        // Deduplikasi berdasarkan tanggal (ambil yang pertama jika ada duplikat di payload).
        $uniqueRows = [];
        foreach ($rows as $row) {
            $date = trim((string) ($row['date'] ?? ''));
            $name = trim((string) ($row['name'] ?? ''));
            $type = HolidayType::tryFrom(trim((string) ($row['type'] ?? '')));

            if ($date === '' || $name === '' || mb_strlen($name) > 255 || $type === null) {
                continue;
            }
            if (! isset($uniqueRows[$date])) {
                $uniqueRows[$date] = [
                    'date' => $date,
                    'name' => $name,
                    'type' => $type->value,
                ];
            }
        }

        if ($uniqueRows === []) {
            return [
                'imported' => 0,
                'overwritten' => 0,
                'skipped' => 0,
                'conflicts' => 0,
                'years' => [],
                'dates' => [],
            ];
        }

        $result = DB::transaction(function () use ($uniqueRows, $duplicateMode, $actorId): array {
            $dates = array_keys($uniqueRows);
            $existingByDate = Holiday::query()
                ->whereIn('date', $dates)
                ->get()
                ->keyBy(static fn (Holiday $h): string => $h->date->toDateString());

            $imported = 0;
            $overwritten = 0;
            $skipped = 0;
            $conflicts = 0;
            $affectedYears = [];
            $affectedDates = [];

            foreach ($uniqueRows as $date => $item) {
                /** @var Holiday|null $existing */
                $existing = $existingByDate->get($date);

                if ($existing !== null) {
                    if ($duplicateMode === 'skip') {
                        $skipped++;

                        continue;
                    }

                    $existing->update([
                        'name' => $item['name'],
                        'type' => $item['type'],
                    ]);
                    $conflicts += $this->dutySchedules->markConflictsForHoliday($existing);
                    $imported++;
                    $overwritten++;
                    $affectedYears[(int) $existing->date->format('Y')] = true;
                    $affectedDates[] = $date;

                    continue;
                }

                $holiday = Holiday::create([
                    'date' => $date,
                    'name' => $item['name'],
                    'type' => $item['type'],
                    'created_by' => $actorId,
                ]);
                $conflicts += $this->dutySchedules->markConflictsForHoliday($holiday);
                $imported++;
                $affectedYears[(int) $holiday->date->format('Y')] = true;
                $affectedDates[] = $date;
            }

            return [
                'imported' => $imported,
                'overwritten' => $overwritten,
                'skipped' => $skipped,
                'conflicts' => $conflicts,
                'years' => array_keys($affectedYears),
                'dates' => $affectedDates,
            ];
        });

        foreach ($result['years'] as $year) {
            DutyCache::forgetHolidayYear((int) $year);
        }

        return $result;
    }

    private function parseDate(mixed $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        if (is_int($raw) || is_float($raw) || (is_string($raw) && is_numeric(trim($raw)) && (float) $raw > 20000)) {
            try {
                $dt = ExcelDate::excelToDateTimeObject((float) $raw);

                return Carbon::instance($dt)->toDateString();
            } catch (\Throwable) {
                return null;
            }
        }

        $value = trim((string) $raw);
        if ($value === '') {
            return null;
        }

        foreach (['Y-m-d', 'd/m/Y'] as $format) {
            $parsed = \DateTimeImmutable::createFromFormat("!{$format}", $value);
            if ($parsed !== false && $parsed->format($format) === $value) {
                return $parsed->format('Y-m-d');
            }
        }

        return null;
    }

    private function resolveType(string $raw): ?HolidayType
    {
        $normalized = mb_strtolower(trim($raw));
        if ($normalized === '') {
            return null;
        }

        foreach (HolidayType::cases() as $case) {
            if ($normalized === mb_strtolower($case->value) || $normalized === mb_strtolower($case->label())) {
                return $case;
            }
        }

        return null;
    }
}
