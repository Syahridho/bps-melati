<?php

use App\Http\Controllers\Dashboard\NotificationController;
use App\Http\Controllers\Dashboard\SettingController;
use App\Http\Controllers\Settings\AndroidController;
use App\Http\Controllers\Settings\ApiController;
use App\Http\Controllers\Settings\AssignmentModeController;
use App\Http\Controllers\Settings\AuditFlagController;
use App\Http\Controllers\Settings\AuditLogController;
use App\Http\Controllers\Settings\ChannelController;
use App\Http\Controllers\Settings\CommentClassifierController;
use App\Http\Controllers\Settings\ProfileAvatarController;
use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\ProfilePasswordController;
use App\Http\Controllers\Settings\RedistributeUnassignedReportsController;
use App\Http\Controllers\Settings\ReviewController;
use App\Http\Controllers\Settings\SensorController;
use App\Http\Controllers\Settings\SummaryWeeklyController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::middleware('auth')->group(function () {
    Route::get('settings', function (Request $request) {
        return redirect()->to($request->user()->isAdmin() ? '/settings/assignment' : '/settings/profile');
    });

    Route::get('settings/profile', [ProfileController::class, 'show'])->name('settings.profile');
    Route::put('settings/profile/password', [ProfilePasswordController::class, 'update'])->name('settings.profile.password.update');
    Route::post('settings/profile/avatar', [ProfileAvatarController::class, 'store'])
        ->middleware('throttle:10,1')
        ->name('settings.profile.avatar.store');
    Route::delete('settings/profile/avatar', [ProfileAvatarController::class, 'destroy'])
        ->name('settings.profile.avatar.destroy');
});

Route::middleware(['auth', 'role:admin,operator'])->group(function () {
    Route::get('settings/notification', [NotificationController::class, 'index'])->name('settings.notification');
});

Route::middleware(['auth', 'role:admin'])->group(function () {

    Route::get('settings/application', function () {
        return redirect()->route('settings.assignment');
    });

    // Pengaturan Penugasan
    Route::get('settings/assignment', [SettingController::class, 'assignment'])->name('settings.assignment');
    Route::post('settings/assignment-mode', [AssignmentModeController::class, 'update'])
        ->name('settings.assignment-mode');

    // Bagi laporan lama yang belum punya PIC ke operator terpilih.
    Route::post('settings/assignment/redistribute', [RedistributeUnassignedReportsController::class, 'store'])
        ->name('settings.assignment.redistribute');
    Route::get('settings/assignment/redistribute/status', [RedistributeUnassignedReportsController::class, 'status'])
        ->name('settings.assignment.redistribute.status');

    // Pengaturan Auto Close & Kadar Pengawasan
    Route::get('settings/auto-close', [SettingController::class, 'autoClose'])->name('settings.auto-close');
    Route::post('settings/auto-close', [SettingController::class, 'updateAutoClose'])->name('settings.auto-close.update');

    // Pengaturan Laporan & Tanda Tangan
    Route::get('settings/recap', [SettingController::class, 'recap'])->name('settings.recap');
    Route::post('settings/recap', [SettingController::class, 'updateRecap'])->name('settings.recap.update');

    Route::get('settings/api', [ApiController::class, 'index'])->name('settings.api');
    Route::resource('settings/sumber-kanal', ChannelController::class)
        ->parameters(['sumber-kanal' => 'channel'])
        ->only(['index', 'store', 'update', 'destroy'])
        ->names(['index' => 'settings.sumber-kanal.index', 'store' => 'settings.sumber-kanal.store', 'update' => 'settings.sumber-kanal.update', 'destroy' => 'settings.sumber-kanal.destroy']);
    Route::get('settings/sensors', [SensorController::class, 'index'])->name('settings.sensors.index');
    Route::post('settings/sensors', [SensorController::class, 'store'])->name('settings.sensors.store');

    // Klasifikasi Komentar
    Route::get('settings/comment-classifier', [CommentClassifierController::class, 'index'])->name('settings.comment-classifier.index');
    Route::post('settings/comment-classifier', [CommentClassifierController::class, 'update'])->name('settings.comment-classifier.update')
        ->middleware('throttle:30,1');
    Route::post('settings/comment-classifier/reset', [CommentClassifierController::class, 'reset'])->name('settings.comment-classifier.reset')
        ->middleware('throttle:30,1');
    Route::post('settings/comment-classifier/test', [CommentClassifierController::class, 'test'])->name('settings.comment-classifier.test')
        ->middleware('throttle:30,1');
    Route::post('settings/comment-classifier/import', [CommentClassifierController::class, 'import'])->name('settings.comment-classifier.import')
        ->middleware('throttle:30,1');
    Route::get('settings/comment-classifier/import/status', [CommentClassifierController::class, 'importStatus'])->name('settings.comment-classifier.import-status');
    Route::get('settings/comment-classifier/import/summary', [CommentClassifierController::class, 'importSummary'])->name('settings.comment-classifier.import-summary');
    Route::get('settings/comment-classifier/import/history', [CommentClassifierController::class, 'importHistory'])->name('settings.comment-classifier.import-history');
    Route::post('settings/comment-classifier/import/{run}/cancel', [CommentClassifierController::class, 'cancelImport'])
        ->name('settings.comment-classifier.import-cancel')
        ->middleware('throttle:30,1');
    Route::post('settings/comment-classifier/import/{run}/resume', [CommentClassifierController::class, 'resumeImport'])
        ->name('settings.comment-classifier.import-resume')
        ->middleware('throttle:30,1');
    // Alias nama rute
    Route::get('settings/comment-classification', [CommentClassifierController::class, 'index'])->name('settings.comment-classification.index');
    Route::post('settings/comment-classification', [CommentClassifierController::class, 'update'])->name('settings.comment-classification.update')->middleware('throttle:30,1');
    Route::post('settings/comment-classification/reset', [CommentClassifierController::class, 'reset'])->name('settings.comment-classification.reset')->middleware('throttle:30,1');
    Route::post('settings/comment-classification/test', [CommentClassifierController::class, 'test'])->name('settings.comment-classification.test')->middleware('throttle:30,1');

    // Pengaturan Aplikasi Android
    Route::get('settings/android', [AndroidController::class, 'index'])->name('settings.android');
    Route::post('settings/android', [AndroidController::class, 'store'])->name('settings.android.store');
    Route::delete('settings/android/{androidRelease}', [AndroidController::class, 'destroy'])->name('settings.android.destroy');
    Route::post('settings/sensors/bulk', [SensorController::class, 'bulkStore'])->name('settings.sensors.bulk');
    Route::put('settings/sensors/{censoredWord}', [SensorController::class, 'update'])->name('settings.sensors.update');
    Route::patch('settings/sensors/{censoredWord}/toggle', [SensorController::class, 'toggle'])->name('settings.sensors.toggle');
    Route::delete('settings/sensors/{censoredWord}', [SensorController::class, 'destroy'])->name('settings.sensors.destroy');
    Route::patch('settings/notification/dashboard-live', [NotificationController::class, 'updateDashboardLive'])->name('settings.notification.dashboard-live');
    Route::patch('settings/notification/rating', [NotificationController::class, 'updateRating'])->name('settings.notification.rating')->middleware('throttle:30,1');
});

Route::middleware(['auth', 'role:admin'])->group(function () {
    // Audit Log routes
    Route::get('audit-log', [AuditLogController::class, 'index'])->name('audit-log.index');
    Route::get('audit-log/flags/summary', [AuditLogController::class, 'flagsSummary'])->name('audit-log.flags-summary');
    Route::get('audit-log/flags', [AuditFlagController::class, 'index'])->name('audit-flag.index');
    Route::get('audit-log/flags/{type}', [AuditFlagController::class, 'byType'])->name('audit-flag.by-type');
    Route::patch('audit-flags/{flag}', [AuditFlagController::class, 'updateStatus'])->name('audit-flag.update');
    Route::post('audit-log/export', [AuditLogController::class, 'exportCsv'])->name('audit-log.export');

    // Peninjauan admin
    Route::get('audit-flags/review', [ReviewController::class, 'index'])->name('review.index');
    Route::patch('audit-flags/{flag}/review', [ReviewController::class, 'updateStatus'])->name('review.update');
    Route::post('audit-flags/{flag}/review', [ReviewController::class, 'addNote'])->name('review.add-note');

    // Ringkasan mingguan
    Route::get('audit-log/summary-weekly', [SummaryWeeklyController::class, 'index'])->name('audit-log.summary-weekly');
    Route::post('audit-log/summary-weekly', [SummaryWeeklyController::class, 'generate'])->name('audit-log.summary-weekly.generate');
});
