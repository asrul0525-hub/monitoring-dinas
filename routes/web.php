<?php

use App\Http\Controllers\AlertSeenController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\InstansiCheckController;
use App\Http\Controllers\InstansiController;
use App\Http\Controllers\LogController;
use App\Http\Controllers\MonitorSettingsController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\ReportExportController;
use Illuminate\Support\Facades\Route;

Route::get('/', DashboardController::class)->middleware(['auth', 'auth.session'])->name('dashboard');

Route::middleware(['auth', 'auth.session'])->group(function () {
    Route::resource('instansi', InstansiController::class)->only([
        'index',
        'store',
        'update',
        'show',
    ]);
    Route::delete('instansi/{instansi}', [InstansiController::class, 'destroy'])
        ->middleware('can:manage-instansi')
        ->name('instansi.destroy');

    Route::post('/instansi/{instansi}/cek', [InstansiCheckController::class, 'checkOne'])
        ->middleware(['can:run-checks', 'throttle:cek-satuan'])
        ->name('instansi.cek');
    Route::post('/cek-semua', [InstansiCheckController::class, 'checkAll'])
        ->middleware(['can:run-checks', 'throttle:cek-semua'])
        ->name('cek.semua');
    Route::post('/notifikasi/dibaca', AlertSeenController::class)->name('notifikasi.dibaca');
    Route::get('/laporan', ReportController::class)->name('laporan.index');
    Route::get('/laporan/export/pdf', [ReportExportController::class, 'pdf'])
        ->middleware('throttle:6,1')
        ->name('laporan.export.pdf');
    Route::get('/laporan/export/excel', [ReportExportController::class, 'excel'])
        ->middleware('throttle:6,1')
        ->name('laporan.export.excel');
    Route::get('/log', LogController::class)->name('log.index');
    Route::get('/pengaturan', [MonitorSettingsController::class, 'index'])->name('pengaturan.index');
    Route::put('/pengaturan/monitor', [MonitorSettingsController::class, 'update'])
        ->middleware('can:manage-instansi')
        ->name('pengaturan.monitor.update');
});

require __DIR__.'/auth.php';
