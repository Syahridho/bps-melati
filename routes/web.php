<?php

use App\Http\Controllers\Admin\DutyScheduleController;
use App\Http\Controllers\Admin\QueueHealthController;
use App\Http\Controllers\Admin\TicketFlagController;
use App\Http\Controllers\Admin\TicketPengawasanController;
use App\Http\Controllers\Admin\TicketResponseController;
use App\Http\Controllers\Admin\YouTubeOAuthController;
use App\Http\Controllers\AndroidDownloadController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\CheckAttachmentDownloadController;
use App\Http\Controllers\CheckTicketController;
use App\Http\Controllers\Dashboard\CompletedReportsController;
use App\Http\Controllers\Dashboard\DashboardController;
use App\Http\Controllers\Dashboard\IncomingReportsController;
use App\Http\Controllers\Dashboard\InputDataController;
use App\Http\Controllers\Dashboard\LeaveRequestController;
use App\Http\Controllers\Dashboard\MyDutyCalendarController;
use App\Http\Controllers\Dashboard\MyDutyScheduleController;
use App\Http\Controllers\Dashboard\MyLeaveHistoryController;
use App\Http\Controllers\Dashboard\MyReportsController;
use App\Http\Controllers\Dashboard\OperatorController;
use App\Http\Controllers\Dashboard\Recap\MonthlyRecapController;
use App\Http\Controllers\Dashboard\Recap\PeriodicRecapController;
use App\Http\Controllers\Dashboard\SocialSyncController;
use App\Http\Controllers\Dashboard\TicketAssignmentController;
use App\Http\Controllers\LeaveRequestAttachmentController;
use App\Http\Controllers\LegalPageController;
use App\Http\Controllers\PushSubscriptionController;
use App\Http\Controllers\Settings\MetaConnectionController;
use App\Http\Controllers\TicketController;
use App\Http\Controllers\Webhooks\InstagramWebhookController;
use App\Http\Controllers\WelcomeController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/webhooks/instagram', [InstagramWebhookController::class, 'verify'])->name('webhooks.instagram.verify');
Route::post('/webhooks/instagram', [InstagramWebhookController::class, 'handle'])->name('webhooks.instagram.handle');
Route::get('/webhooks/facebook', [InstagramWebhookController::class, 'verify'])->name('webhooks.facebook.verify');
Route::post('/webhooks/facebook', [InstagramWebhookController::class, 'handle'])->name('webhooks.facebook.handle');

Route::get('/', WelcomeController::class)->name('home');
Route::get('/privacy-policy', LegalPageController::class)->defaults('slug', 'privacy-policy')->name('legal.privacy');
Route::get('/terms', LegalPageController::class)->defaults('slug', 'terms')->name('legal.terms');
Route::get('/data-deletion', LegalPageController::class)->defaults('slug', 'data-deletion')->name('legal.data-deletion');
Route::get('/unduh/android', AndroidDownloadController::class)->middleware('throttle:30,1')->name('android.download');

Route::post('/tickets', [TicketController::class, 'store'])->middleware('throttle:ticket-store')->name('tickets.store');
Route::get('/check', CheckTicketController::class)->middleware('throttle:ticket-check')->name('tickets.check');
Route::post('/check/{ticketNumber}/reply', [CheckTicketController::class, 'reply'])->middleware('throttle:ticket-reply')->name('tickets.check.reply')->where('ticketNumber', '.*');
Route::post('/check/{ticketNumber}/complete', [CheckTicketController::class, 'complete'])->middleware('throttle:ticket-reply')->name('tickets.check.complete')->where('ticketNumber', '.*');
Route::get('/check/lampiran/{type}/{id}', CheckAttachmentDownloadController::class)->middleware(['signed', 'throttle:30,1'])->whereIn('type', ['ticket', 'response'])->whereNumber('id')->name('check.attachments.download');

Route::middleware(['auth'])->group(function () {
    Route::get('leave-requests/{leaveRequest}/attachment', LeaveRequestAttachmentController::class)
        ->name('leave-requests.attachment');

    Route::post('social/sync/{platform}', [SocialSyncController::class, 'sync'])->name('social.sync');
    Route::get('social/sync-status', [SocialSyncController::class, 'status'])->name('social.sync-status');
    Route::get('dashboard', function (Request $request) {
        return redirect()->to($request->user()->isAdmin() ? '/dashboard/admin' : '/dashboard/operator');
    })->name('dashboard');

    // Notifikasi (database + Reverb broadcast) untuk dashboard — JSON, bukan Inertia.
    // Operator Tim tidak diizinkan mengakses endpoint notifikasi lonceng.
    Route::middleware('role:admin,operator')->prefix('notifications')->name('notifications.')->group(function () {
        Route::get('/', [NotificationController::class, 'index'])->name('index');
        Route::get('/unread-count', [NotificationController::class, 'unreadCount'])->name('unread.count');
        Route::patch('/{id}/read', [NotificationController::class, 'markAsRead'])->name('read');
        Route::patch('/{id}/unread', [NotificationController::class, 'markAsUnread'])->name('unread');
        Route::patch('/read-all', [NotificationController::class, 'markAllAsRead'])->name('read-all');
    });

    // Push subscription (Web Push / VAPID) — JSON, bukan Inertia.
    Route::prefix('push-subscriptions')->name('push-subscriptions.')->group(function () {
        Route::post('/', [PushSubscriptionController::class, 'store'])->name('store');
        Route::delete('/', [PushSubscriptionController::class, 'destroy'])->name('destroy');
        Route::get('/status', [PushSubscriptionController::class, 'status'])->name('status');
    });

    // Push subscribe/unsubscribe per-device (Web Push / VAPID) — JSON, bukan Inertia.
    Route::prefix('push')->name('push.')->group(function () {
        Route::post('/subscribe', [PushSubscriptionController::class, 'subscribe'])->name('subscribe');
        Route::post('/unsubscribe', [PushSubscriptionController::class, 'unsubscribe'])->name('unsubscribe');
    });

    // Push subscribe/unsubscribe per-device (Web Push / VAPID) — JSON, bukan Inertia.
    Route::prefix('push')->name('push.')->group(function () {
        Route::post('/subscribe', [PushSubscriptionController::class, 'subscribe'])->name('subscribe');
        Route::post('/unsubscribe', [PushSubscriptionController::class, 'unsubscribe'])->name('unsubscribe');
    });

    // Push subscribe/unsubscribe per-device (Web Push / VAPID) — JSON, bukan Inertia.
    Route::prefix('push')->name('push.')->group(function () {
        Route::post('/subscribe', [PushSubscriptionController::class, 'subscribe'])->name('subscribe');
        Route::post('/unsubscribe', [PushSubscriptionController::class, 'unsubscribe'])->name('unsubscribe');
    });

    // Push subscribe/unsubscribe per-device (Web Push / VAPID) — JSON, bukan Inertia.
    Route::prefix('push')->name('push.')->group(function () {
        Route::post('/subscribe', [PushSubscriptionController::class, 'subscribe'])->name('subscribe');
        Route::post('/unsubscribe', [PushSubscriptionController::class, 'unsubscribe'])->name('unsubscribe');
    });

    Route::middleware('role:admin')->prefix('dashboard/admin')->name('dashboard.admin.')->group(function () {
        Route::get('/', DashboardController::class)->name('index');
        Route::get('queue-health', QueueHealthController::class)->name('queue-health');
        Route::get('input-data', [InputDataController::class, 'index'])->name('input-data.index');
        Route::post('input-data', [InputDataController::class, 'store'])->name('input-data.store');
        Route::post('input-data/sync/{platform}', [InputDataController::class, 'sync'])->name('input-data.sync');
        Route::get('input-data/sync-status', [InputDataController::class, 'syncStatus'])->name('input-data.sync-status');
        Route::get('input-data/{ticketNumber}', [InputDataController::class, 'show'])->name('input-data.show')->where('ticketNumber', '.*');
        Route::put('input-data/{ticketNumber}', [InputDataController::class, 'update'])->name('input-data.update')->where('ticketNumber', '.*');
        Route::delete('input-data/{ticketNumber}', [InputDataController::class, 'destroy'])->name('input-data.destroy')->where('ticketNumber', '.*');
        Route::patch('input-data/{ticketNumber}/tandai', [InputDataController::class, 'tandai'])->middleware('throttle:60,1')->name('input-data.tandai')->where('ticketNumber', '.*');
        Route::patch('input-data/{ticketNumber}/pengawasan', [TicketPengawasanController::class, 'update'])->name('input-data.pengawasan')->where('ticketNumber', '.*');
        Route::get('incoming-reports', [IncomingReportsController::class, 'index'])->name('incoming-reports.index');
        Route::get('incoming-reports/{ticketNumber}', [IncomingReportsController::class, 'show'])->name('incoming-reports.show')->where('ticketNumber', '.*');
        Route::put('incoming-reports/{ticketNumber}', [IncomingReportsController::class, 'update'])->name('incoming-reports.update')->where('ticketNumber', '.*');
        // Rute assignment harus didaftarkan sebelum catch-all {ticketNumber}.
        Route::post('incoming-reports/{ticket}/assignment', [TicketAssignmentController::class, 'update'])
            ->name('incoming-reports.assignment.update');
        Route::delete('incoming-reports/{ticket}/assignment', [TicketAssignmentController::class, 'destroy'])
            ->name('incoming-reports.assignment.destroy');
        Route::delete('incoming-reports/{ticketNumber}', [IncomingReportsController::class, 'destroy'])->name('incoming-reports.destroy')->where('ticketNumber', '.*');
        Route::post('incoming-reports/{ticket}/responses', [TicketResponseController::class, 'store'])
            ->middleware('throttle:ticket-response')
            ->name('incoming-reports.responses.store');
        Route::post('incoming-reports/{ticket}/responses/{response}/resend', [TicketResponseController::class, 'resend'])
            ->name('incoming-reports.responses.resend');
        Route::post('incoming-reports/{ticket}/responses/{response}/resend-social', [TicketResponseController::class, 'resendSocial'])
            ->name('incoming-reports.responses.resend-social');
        Route::post('incoming-reports/{ticket}/responses/{response}/deliver-internal', [TicketResponseController::class, 'deliverInternal'])
            ->name('incoming-reports.responses.deliver-internal');
        Route::post('incoming-reports/{ticket}/sync-thread', [IncomingReportsController::class, 'syncThread'])
            ->name('incoming-reports.sync-thread');
        Route::patch('incoming-reports/{ticketNumber}/pengawasan', [TicketPengawasanController::class, 'update'])->name('incoming-reports.pengawasan')->where('ticketNumber', '.*');
        Route::patch('incoming-reports/{ticketNumber}/tandai', [TicketFlagController::class, 'update'])->middleware('throttle:60,1')->name('incoming-reports.tandai')->where('ticketNumber', '.*');
        Route::patch('completed-reports/{ticketNumber}/tandai', [TicketFlagController::class, 'update'])->middleware('throttle:60,1')->name('completed-reports.tandai')->where('ticketNumber', '.*');
        Route::get('completed-reports', [CompletedReportsController::class, 'index'])->name('completed-reports.index');
        Route::get('completed-reports/{ticketNumber}', [CompletedReportsController::class, 'show'])->name('completed-reports.show')->where('ticketNumber', '.*');
        Route::get('monthly-recap', MonthlyRecapController::class)->name('monthly-recap.index');
        Route::get('monthly-recap/print', [MonthlyRecapController::class, 'print'])->name('monthly-recap.print');
        Route::get('monthly-recap/excel', [MonthlyRecapController::class, 'excel'])->name('monthly-recap.excel');
        Route::get('periodic-recap', PeriodicRecapController::class)->name('periodic-recap.index');
        Route::get('periodic-recap/print', [PeriodicRecapController::class, 'print'])->name('periodic-recap.print');
        Route::get('periodic-recap/excel', [PeriodicRecapController::class, 'excel'])->name('periodic-recap.excel');
        Route::permanentRedirect('rekap-semesteran', '/dashboard/admin/periodic-recap');
        Route::permanentRedirect('rekap-tahunan', '/dashboard/admin/periodic-recap');
        Route::get('operator-management', [OperatorController::class, 'index'])->name('operator.index');
        Route::post('operator-management', [OperatorController::class, 'store'])->name('operator.store');
        Route::put('operator-management/{operator}', [OperatorController::class, 'update'])->name('operator.update');
        Route::delete('operator-management/{operator}', [OperatorController::class, 'destroy'])->name('operator.destroy');
        Route::post('operator-management/{operator}/force-logout', [OperatorController::class, 'forceLogout'])->name('operator.force-logout');
        Route::get('operator-management/performance', [OperatorController::class, 'performance'])->name('operator.performance');

        // Jadwal Operator (piket mingguan), pengajuan cuti, hari libur, log login.
        Route::get('duty-schedules', [DutyScheduleController::class, 'index'])->name('duty-schedules.index');

        // Integrasi OAuth YouTube (hanya admin).
        Route::get('integrations/youtube/redirect', [YouTubeOAuthController::class, 'redirect'])
            ->name('integrations.youtube.redirect');
        Route::get('integrations/youtube/callback', [YouTubeOAuthController::class, 'callback'])
            ->name('integrations.youtube.callback');
        Route::delete('integrations/youtube', [YouTubeOAuthController::class, 'destroy'])
            ->name('integrations.youtube.destroy');
        Route::post('integrations/meta/test', [MetaConnectionController::class, 'test'])
            ->name('integrations.meta.test');
        Route::post('duty-schedules', [DutyScheduleController::class, 'assign'])->name('duty-schedules.assign');
        Route::post('duty-schedules/copy-week', [DutyScheduleController::class, 'copyWeek'])->name('duty-schedules.copy-week');
        Route::post('duty-schedules/emergency-override', [DutyScheduleController::class, 'emergencyOverride'])->name('duty-schedules.emergency-override');
        Route::delete('duty-schedules/{date}', [DutyScheduleController::class, 'destroy'])
            ->where('date', '\d{4}-\d{2}-\d{2}')
            ->name('duty-schedules.destroy');
        Route::patch('leave-requests/{leaveRequest}/approve', [DutyScheduleController::class, 'approve'])
            ->name('leave-requests.approve');
        Route::patch('leave-requests/{leaveRequest}/reject', [DutyScheduleController::class, 'reject'])
            ->name('leave-requests.reject');
        Route::post('holidays', [DutyScheduleController::class, 'storeHoliday'])->name('holidays.store');
        Route::get('holidays/template', [DutyScheduleController::class, 'downloadHolidayTemplate'])->name('holidays.template');
        Route::post('holidays/import/preview', [DutyScheduleController::class, 'previewHolidayImport'])->name('holidays.import.preview');
        Route::post('holidays/import', [DutyScheduleController::class, 'confirmHolidayImport'])->name('holidays.import');
        Route::put('holidays/{holiday}', [DutyScheduleController::class, 'updateHoliday'])->name('holidays.update');
        Route::delete('holidays/{holiday}', [DutyScheduleController::class, 'destroyHoliday'])->name('holidays.destroy');
    });

    Route::middleware('role:operator,operator_tim')->prefix('dashboard/operator')->name('dashboard.operator.')->group(function () {
        Route::get('/', DashboardController::class)->name('index');
        Route::get('input-data', [InputDataController::class, 'index'])->name('input-data.index');
        Route::post('input-data', [InputDataController::class, 'store'])->name('input-data.store');
        Route::post('input-data/sync/{platform}', [InputDataController::class, 'sync'])->name('input-data.sync');
        Route::get('input-data/sync-status', [InputDataController::class, 'syncStatus'])->name('input-data.sync-status');
        Route::get('input-data/{ticketNumber}', [InputDataController::class, 'show'])->name('input-data.show')->where('ticketNumber', '.*');
        Route::put('input-data/{ticketNumber}', [InputDataController::class, 'update'])->name('input-data.update')->where('ticketNumber', '.*');
        Route::delete('input-data/{ticketNumber}', [InputDataController::class, 'destroy'])->name('input-data.destroy')->where('ticketNumber', '.*');
        Route::patch('input-data/{ticketNumber}/tandai', [InputDataController::class, 'tandai'])->middleware('throttle:60,1')->name('input-data.tandai')->where('ticketNumber', '.*');
        Route::post('incoming-reports/{ticket}/responses', [TicketResponseController::class, 'store'])
            ->middleware('throttle:ticket-response')
            ->name('incoming-reports.responses.store');
        Route::post('incoming-reports/{ticket}/responses/{response}/resend-social', [TicketResponseController::class, 'resendSocial'])
            ->name('incoming-reports.responses.resend-social');
        Route::post('incoming-reports/{ticket}/responses/{response}/deliver-internal', [TicketResponseController::class, 'deliverInternal'])
            ->name('incoming-reports.responses.deliver-internal');
        Route::post('incoming-reports/{ticket}/sync-thread', [IncomingReportsController::class, 'syncThread'])
            ->name('incoming-reports.sync-thread');
    });

    Route::middleware('role:operator')->prefix('dashboard/operator')->name('dashboard.operator.')->group(function () {
        Route::patch('input-data/{ticketNumber}/pengawasan', [TicketPengawasanController::class, 'update'])->name('input-data.pengawasan')->where('ticketNumber', '.*');
        Route::get('incoming-reports', [IncomingReportsController::class, 'index'])->name('incoming-reports.index');
        Route::get('my-reports', [MyReportsController::class, 'index'])->name('my-reports.index');
        Route::get('incoming-reports/{ticketNumber}', [IncomingReportsController::class, 'show'])->name('incoming-reports.show')->where('ticketNumber', '.*');
        Route::put('incoming-reports/{ticketNumber}', [IncomingReportsController::class, 'update'])->name('incoming-reports.update')->where('ticketNumber', '.*');
        Route::delete('incoming-reports/{ticketNumber}', [IncomingReportsController::class, 'destroy'])->name('incoming-reports.destroy')->where('ticketNumber', '.*');
        Route::post('incoming-reports/{ticket}/claim', [TicketAssignmentController::class, 'claim'])
            ->name('incoming-reports.claim');

        // Jadwal piket pribadi dan pengajuan cuti/izin operator.
        Route::get('duty-schedule', [MyDutyScheduleController::class, 'index'])
            ->name('duty-schedule.index');
        Route::get('duty-calendar', MyDutyCalendarController::class)
            ->name('duty-calendar.index');
        // Riwayat pengajuan kini menyatu di "Jadwal Saya". URL lama tetap
        // diarahkan ke sana supaya tautan notifikasi/bookmark tidak 404.
        Route::get('leave-requests', fn () => redirect('/dashboard/operator/duty-schedule#riwayat-pengajuan'))
            ->name('leave-requests.index');
        Route::get('leave-history', [MyLeaveHistoryController::class, 'index'])
            ->name('leave-history.index');
        Route::get('leave-history/{leaveRequest}', [MyLeaveHistoryController::class, 'show'])
            ->name('leave-history.show');
        Route::post('leave-requests', [LeaveRequestController::class, 'store'])
            ->name('leave-requests.store');
        Route::delete('leave-requests/{leaveRequest}', [LeaveRequestController::class, 'cancel'])
            ->name('leave-requests.cancel');
        Route::patch('incoming-reports/{ticketNumber}/pengawasan', [TicketPengawasanController::class, 'update'])->name('incoming-reports.pengawasan')->where('ticketNumber', '.*');
        Route::patch('incoming-reports/{ticketNumber}/tandai', [TicketFlagController::class, 'update'])->middleware('throttle:60,1')->name('incoming-reports.tandai')->where('ticketNumber', '.*');
        Route::patch('completed-reports/{ticketNumber}/tandai', [TicketFlagController::class, 'update'])->middleware('throttle:60,1')->name('completed-reports.tandai')->where('ticketNumber', '.*');
        Route::get('completed-reports', [CompletedReportsController::class, 'index'])->name('completed-reports.index');
        Route::get('completed-reports/{ticketNumber}', [CompletedReportsController::class, 'show'])->name('completed-reports.show')->where('ticketNumber', '.*');
        Route::get('monthly-recap', MonthlyRecapController::class)->name('monthly-recap.index');
        Route::get('monthly-recap/print', [MonthlyRecapController::class, 'print'])->name('monthly-recap.print');
        Route::get('monthly-recap/excel', [MonthlyRecapController::class, 'excel'])->name('monthly-recap.excel');
        Route::get('periodic-recap', PeriodicRecapController::class)->name('periodic-recap.index');
        Route::get('periodic-recap/print', [PeriodicRecapController::class, 'print'])->name('periodic-recap.print');
        Route::get('periodic-recap/excel', [PeriodicRecapController::class, 'excel'])->name('periodic-recap.excel');
        Route::permanentRedirect('rekap-semesteran', '/dashboard/operator/periodic-recap');
        Route::permanentRedirect('rekap-tahunan', '/dashboard/operator/periodic-recap');
    });
});

require __DIR__.'/settings.php';
require __DIR__.'/auth.php';
