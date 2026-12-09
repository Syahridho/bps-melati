<?php

use App\Enums\DutyStatus;
use App\Enums\HolidayType;
use App\Models\AuditLog;
use App\Models\DutySchedule;
use App\Models\Holiday;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

uses(RefreshDatabase::class);

function makeHolidaySpreadsheetFile(array $rows, string $filename = 'libur.xlsx'): UploadedFile
{
    $spreadsheet = new Spreadsheet;
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->setTitle('Hari Libur');
    $sheet->fromArray($rows);

    $tmpPath = tempnam(sys_get_temp_dir(), 'hld_').'.xlsx';
    (new Xlsx($spreadsheet))->save($tmpPath);

    return new UploadedFile($tmpPath, $filename, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
}

test('non-admin cannot access holiday template, preview, or import endpoints', function () {
    $operator = User::factory()->create(['role' => 'operator']);
    $file = makeHolidaySpreadsheetFile([['tanggal', 'nama', 'jenis']]);

    $this->actingAs($operator)->get(route('dashboard.admin.holidays.template'))->assertForbidden();
    $this->actingAs($operator)->postJson(route('dashboard.admin.holidays.import.preview'), ['file' => $file])->assertForbidden();
    $this->actingAs($operator)->postJson(route('dashboard.admin.holidays.import'), [
        'duplicate_mode' => 'skip',
        'rows' => [['date' => '2026-01-01', 'name' => 'Tahun Baru', 'type' => 'nasional']],
    ])->assertForbidden();
});

test('admin can download valid two-sheet holiday excel template', function () {
    $admin = User::factory()->create(['role' => 'admin']);

    $response = $this->actingAs($admin)->get(route('dashboard.admin.holidays.template'));

    $response->assertOk()
        ->assertHeader('Content-Disposition', 'attachment; filename="template-import-hari-libur.xlsx"');

    $tmp = tempnam(sys_get_temp_dir(), 'tpl_').'.xlsx';
    file_put_contents($tmp, $response->getContent());

    $loaded = IOFactory::load($tmp);
    expect($loaded->getSheetByName('Hari Libur'))->not->toBeNull()
        ->and($loaded->getSheetByName('Petunjuk'))->not->toBeNull()
        ->and($loaded->getSheetByName('Hari Libur')->getCell('A1')->getValue())->toBe('tanggal')
        ->and($loaded->getSheetByName('Hari Libur')->getCell('B1')->getValue())->toBe('nama')
        ->and($loaded->getSheetByName('Hari Libur')->getCell('C1')->getValue())->toBe('jenis');

    @unlink($tmp);
});

test('preview validates file format, date formats, types, in-file duplicates, and database duplicates', function () {
    $admin = User::factory()->create(['role' => 'admin']);

    Holiday::create([
        'date' => '2026-01-01',
        'name' => 'Tahun Baru Lama',
        'type' => HolidayType::Nasional->value,
        'created_by' => $admin->id,
    ]);

    // Tolak format salah
    $badFile = UploadedFile::fake()->create('libur.pdf', 10, 'application/pdf');
    $this->actingAs($admin)
        ->postJson(route('dashboard.admin.holidays.import.preview'), ['file' => $badFile])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['file']);

    // Campuran valid (YYYY-MM-DD & DD/MM/YYYY, label & kode), duplikat DB, dan error
    $file = makeHolidaySpreadsheetFile([
        ['tanggal', 'nama', 'jenis'],
        ['2026-01-01', 'Tahun Baru 2026', 'Libur Nasional'],
        ['17/08/2026', 'Hari Kemerdekaan RI', 'nasional'],
        ['2026-03-19', 'Cuti Bersama Lebaran', 'cuti bersama'],
        ['2026-03-19', 'Duplikat Dalam File', 'Libur Nasional'],
        ['bukan-tanggal', 'Tanggal Salah', 'Libur Nasional'],
        ['2026-05-01', '', 'Libur Nasional'],
        ['2026-06-01', 'Jenis Salah', 'Hari Kejepit'],
    ]);

    $this->actingAs($admin)
        ->postJson(route('dashboard.admin.holidays.import.preview'), ['file' => $file])
        ->assertOk()
        ->assertJsonPath('summary.total', 7)
        ->assertJsonPath('summary.valid', 2)
        ->assertJsonPath('summary.duplicate', 1)
        ->assertJsonPath('summary.error', 4)
        ->assertJsonPath('rows.0.status', 'duplicate')
        ->assertJsonPath('rows.1.status', 'valid')
        ->assertJsonPath('rows.1.date', '2026-08-17')
        ->assertJsonPath('rows.2.status', 'valid')
        ->assertJsonPath('rows.2.type', 'cuti_bersama')
        ->assertJsonPath('rows.3.status', 'error')
        ->assertJsonPath('rows.4.status', 'error')
        ->assertJsonPath('rows.5.status', 'error')
        ->assertJsonPath('rows.6.status', 'error');
});

test('confirm import supports skip and overwrite duplicate modes, marks conflicts, and records audit log', function () {
    $admin = User::factory()->create(['role' => 'admin']);
    $operator = User::factory()->create(['role' => 'operator']);

    Holiday::create([
        'date' => '2026-01-01',
        'name' => 'Tahun Baru Lama',
        'type' => HolidayType::Nasional->value,
        'created_by' => $admin->id,
    ]);

    DutySchedule::create([
        'date' => '2026-08-17',
        'user_id' => $operator->id,
        'assigned_by' => $admin->id,
    ]);

    // Mode skip: 2026-01-01 dilewati, 2026-08-17 ditambahkan + tandai konflik
    $this->actingAs($admin)
        ->postJson(route('dashboard.admin.holidays.import'), [
            'duplicate_mode' => 'skip',
            'rows' => [
                ['date' => '2026-01-01', 'name' => 'Tahun Baru Baru', 'type' => 'nasional'],
                ['date' => '2026-08-17', 'name' => 'HUT RI', 'type' => 'nasional'],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('imported', 1)
        ->assertJsonPath('skipped', 1)
        ->assertJsonPath('conflicts', 1);

    expect(Holiday::whereDate('date', '2026-01-01')->first()?->name)->toBe('Tahun Baru Lama')
        ->and(Holiday::whereDate('date', '2026-08-17')->first()?->name)->toBe('HUT RI')
        ->and(DutySchedule::whereDate('date', '2026-08-17')->first()?->status)->toBe(DutyStatus::Conflict)
        ->and(AuditLog::where('event_type', 'holiday.imported')->exists())->toBeTrue();

    // Mode overwrite: 2026-01-01 ditimpa
    $this->actingAs($admin)
        ->postJson(route('dashboard.admin.holidays.import'), [
            'duplicate_mode' => 'overwrite',
            'rows' => [
                ['date' => '2026-01-01', 'name' => 'Tahun Baru Diperbarui', 'type' => 'cuti_bersama'],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('imported', 1)
        ->assertJsonPath('overwritten', 1)
        ->assertJsonPath('skipped', 0);

    $updated = Holiday::whereDate('date', '2026-01-01')->first();
    expect($updated?->name)->toBe('Tahun Baru Diperbarui')
        ->and($updated?->type)->toBe(HolidayType::CutiBersama);
});
