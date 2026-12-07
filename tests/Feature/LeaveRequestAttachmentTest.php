<?php

use App\Enums\LeaveStatus;
use App\Enums\LeaveType;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\LeaveRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

use function Pest\Laravel\actingAs;

uses(RefreshDatabase::class);

function makeLeaveWithPdf(User $operator, bool $putFileOnDisk = true): LeaveRequest
{
    $path = 'leave-attachments/test-surat-'.$operator->id.'-'.uniqid().'.pdf';
    if ($putFileOnDisk) {
        Storage::disk('local')->put($path, "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF");
    }

    return LeaveRequest::create([
        'user_id' => $operator->id,
        'type' => LeaveType::Sakit,
        'start_date' => '2026-12-08',
        'end_date' => '2026-12-09',
        'reason' => 'Sakit demam berdarah, lampiran surat dokter.',
        'attachment_path' => $path,
        'status' => LeaveStatus::Pending,
    ]);
}

test('admin can preview inline and download leave attachment with safe headers and audit log', function () {
    Storage::fake('local');

    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $operator = User::factory()->create(['role' => UserRole::Operator]);
    $leave = makeLeaveWithPdf($operator);

    // Inline preview
    $preview = actingAs($admin)
        ->get(route('leave-requests.attachment', $leave))
        ->assertOk();

    expect($preview->headers->get('Content-Type'))->toBe('application/pdf')
        ->and($preview->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($preview->headers->get('Cache-Control'))->toContain('private')
        ->and($preview->headers->get('Content-Disposition'))->toStartWith('inline; filename="lampiran-sakit-2026-12-08.pdf"');

    // Download
    $download = actingAs($admin)
        ->get(route('leave-requests.attachment', ['leaveRequest' => $leave, 'download' => 1]))
        ->assertOk();

    expect($download->headers->get('Content-Disposition'))->toStartWith('attachment; filename="lampiran-sakit-2026-12-08.pdf"');

    expect(AuditLog::where('event_type', 'leave_request.attachment_accessed')->count())->toBe(2);
});

test('owner operator can access attachment, other operator is forbidden, guest is redirected', function () {
    Storage::fake('local');

    $owner = User::factory()->create(['role' => UserRole::Operator]);
    $other = User::factory()->create(['role' => UserRole::Operator]);
    $leave = makeLeaveWithPdf($owner);

    // Guest
    $this->get(route('leave-requests.attachment', $leave))
        ->assertRedirect(route('login'));

    // Other operator
    actingAs($other)
        ->get(route('leave-requests.attachment', $leave))
        ->assertForbidden();

    // Owner operator
    actingAs($owner)
        ->get(route('leave-requests.attachment', $leave))
        ->assertOk();
});

test('returns 404 when leave has no attachment or file is missing on disk without 500', function () {
    Storage::fake('local');

    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $operator = User::factory()->create(['role' => UserRole::Operator]);

    $withoutAttachment = LeaveRequest::create([
        'user_id' => $operator->id,
        'type' => LeaveType::Cuti,
        'start_date' => '2026-12-10',
        'end_date' => '2026-12-10',
        'reason' => 'Cuti keluarga.',
        'status' => LeaveStatus::Pending,
    ]);

    actingAs($admin)
        ->get(route('leave-requests.attachment', $withoutAttachment))
        ->assertNotFound();

    $missingFile = makeLeaveWithPdf($operator, putFileOnDisk: false);

    actingAs($admin)
        ->get(route('leave-requests.attachment', $missingFile))
        ->assertNotFound();

    // Inertia props report attachment_missing without throwing 500 or leaking path
    $withoutAttachment->delete();

    actingAs($admin)
        ->get(route('dashboard.admin.duty-schedules.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('leaveRequests.0.has_attachment', true)
            ->where('leaveRequests.0.attachment_missing', true)
            ->missing('leaveRequests.0.attachment_path')
        );
});

test('inertia props expose attachment metadata without internal disk path and store uses private disk', function () {
    Storage::fake('local');
    Storage::fake('public');

    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $operator = User::factory()->create(['role' => UserRole::Operator, 'is_active' => true]);

    // Upload invalid file type rejected
    actingAs($operator)
        ->post(route('dashboard.operator.leave-requests.store'), [
            'type' => 'sakit',
            'start_date' => '2026-12-08',
            'end_date' => '2026-12-08',
            'reason' => 'Sakit butuh istirahat.',
            'attachment' => UploadedFile::fake()->create('script.txt', 10, 'text/plain'),
        ])
        ->assertSessionHasErrors('attachment');

    // Upload valid PDF stored in private disk (local), NOT public
    $pdf = UploadedFile::fake()->createWithContent(
        'surat-dokter.pdf',
        "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF"
    );

    actingAs($operator)
        ->post(route('dashboard.operator.leave-requests.store'), [
            'type' => 'sakit',
            'start_date' => '2026-12-08',
            'end_date' => '2026-12-08',
            'reason' => 'Sakit demam perlu surat dokter.',
            'attachment' => $pdf,
        ])
        ->assertRedirect();

    $leave = LeaveRequest::firstOrFail();
    expect(Storage::disk('local')->exists($leave->attachment_path))->toBeTrue()
        ->and(Storage::disk('public')->exists($leave->attachment_path))->toBeFalse();

    actingAs($admin)
        ->get(route('dashboard.admin.duty-schedules.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('leaveRequests.0.has_attachment', true)
            ->where('leaveRequests.0.attachment_missing', false)
            ->where('leaveRequests.0.attachment_mime', 'application/pdf')
            ->where('leaveRequests.0.attachment_name', 'lampiran-sakit-2026-12-08.pdf')
            ->missing('leaveRequests.0.attachment_path')
        );
});
