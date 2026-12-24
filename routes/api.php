<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\AdminBankController;
use App\Http\Controllers\Api\V1\AdminDashboardController;
use App\Http\Controllers\Api\V1\AdminPlanningController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\SyncController;
use App\Http\Controllers\Api\V1\VaController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Cash Bank Desktop REST API v1
|--------------------------------------------------------------------------
| Non-destructive stateless Bearer token API for Cash Bank Desktop (Rust/Tauri v2).
| Routing Safety Rules enforced: static routes before dynamic, explicit constraints.
*/

Route::prefix('v1')->name('api.v1.')->group(function () {
    // Public health & auth
    Route::get('/health', [AuthController::class, 'health'])->name('health');
    Route::post('/auth/login', [AuthController::class, 'login'])->name('auth.login');
    Route::post('/auth/2fa/verify', [AuthController::class, 'verify2fa'])->name('auth.2fa.verify');

    // Authenticated (any valid Cash Bank desktop token)
    Route::middleware(['cashbank.token'])->group(function () {
        Route::get('/auth/me', [AuthController::class, 'me'])->name('auth.me');
        Route::post('/auth/logout', [AuthController::class, 'logout'])->name('auth.logout');
    });

    // Strict Admin Role Gate — Local-First SQLite Sync API
    Route::middleware(['cashbank.token:admin'])->prefix('admin/sync')->name('admin.sync.')->group(function () {
        Route::get('/master', [SyncController::class, 'master'])->name('master');
        Route::get('/stream/{table}', [SyncController::class, 'stream'])
            ->whereIn('table', ['bank_masuk', 'bank_keluars', 'cashflows', 'spp'])
            ->name('stream');
        Route::get('/active-ids/{table}', [SyncController::class, 'activeIds'])
            ->whereIn('table', ['bank_masuk', 'bank_keluars', 'cashflows', 'spp'])
            ->name('active-ids');
    });

    // Strict Admin Role Gate — Phase 1: All 5 Dashboard Menus
    Route::middleware(['cashbank.token:admin'])->prefix('admin/dashboard')->name('admin.dashboard.')->group(function () {
        Route::get('/pembayaran', [AdminDashboardController::class, 'pembayaran'])->name('pembayaran');
        Route::get('/pd-pvd', [AdminDashboardController::class, 'pdPvd'])->name('pd-pvd');
        Route::get('/modal-kerja', [AdminDashboardController::class, 'modalKerja'])->name('modal-kerja');
        Route::get('/modal-kerja-sap', [AdminDashboardController::class, 'modalKerjaSap'])->name('modal-kerja-sap');
        Route::get('/bank', [AdminDashboardController::class, 'bank'])->name('bank');

        // Static routes BEFORE parameterized routes
        Route::post('/bank/import-sap', [AdminDashboardController::class, 'importSap'])->name('bank.import-sap');
        Route::post('/bank/fix-selisih', [AdminDashboardController::class, 'fixSelisih'])->name('bank.fix-selisih');
        Route::patch('/bank/va/{id}/sap', [AdminDashboardController::class, 'updateVaSap'])
            ->whereNumber('id')
            ->name('bank.va.update-sap');
    });

    // Strict Admin Role Gate — Phase 2: All 10 Remaining Planning, Payment & Bank Transaction Modules
    Route::middleware(['cashbank.token:admin'])->prefix('admin')->name('admin.')->group(function () {
        // Daftar SPP (read-only cross-DB Agenda Online)
        Route::get('/spp', [AdminPlanningController::class, 'spp'])->name('spp');

        // Permintaan
        Route::post('/permintaan/save-batch', [AdminPlanningController::class, 'permintaanSaveBatch'])->name('permintaan.save-batch');
        Route::post('/permintaan/import', [AdminPlanningController::class, 'permintaanImport'])->name('permintaan.import');

        // Dropping
        Route::post('/dropping/save-batch', [AdminPlanningController::class, 'droppingSaveBatch'])->name('dropping.save-batch');
        Route::post('/dropping/import', [AdminPlanningController::class, 'droppingImport'])->name('dropping.import');

        // Penerimaan (static before dynamic!)
        Route::post('/penerima', [AdminPlanningController::class, 'penerimaStore'])->name('penerima.store');
        Route::post('/penerima/import', [AdminPlanningController::class, 'penerimaImport'])->name('penerima.import');
        Route::post('/penerima/rencana/save-batch', [AdminPlanningController::class, 'penerimaRencanaSaveBatch'])->name('penerima.rencana.save-batch');
        Route::delete('/penerima/bulk', [AdminPlanningController::class, 'penerimaBulkDestroy'])->name('penerima.bulk-destroy');
        Route::put('/penerima/{id}', [AdminPlanningController::class, 'penerimaUpdate'])->whereNumber('id')->name('penerima.update');
        Route::delete('/penerima/{id}', [AdminPlanningController::class, 'penerimaDestroy'])->whereNumber('id')->name('penerima.destroy');

        // Input Bank Masuk (static before dynamic!)
        Route::post('/bank-masuk', [AdminBankController::class, 'bankMasukStore'])->name('bank-masuk.store');
        Route::delete('/bank-masuk/bulk', [AdminBankController::class, 'bankMasukBulkDestroy'])->name('bank-masuk.bulk-destroy');
        Route::put('/bank-masuk/{id}', [AdminBankController::class, 'bankMasukUpdate'])->whereNumber('id')->name('bank-masuk.update');
        Route::delete('/bank-masuk/{id}', [AdminBankController::class, 'bankMasukDestroy'])->whereNumber('id')->name('bank-masuk.destroy');

        // Input Bank Keluar (static before dynamic!)
        Route::post('/bank-keluar', [AdminBankController::class, 'bankKeluarStore'])->name('bank-keluar.store');
        Route::post('/bank-keluar/preview-agenda', [AdminBankController::class, 'bankKeluarPreviewAgenda'])->name('bank-keluar.preview-agenda');
        Route::post('/bank-keluar/confirm-agenda', [AdminBankController::class, 'bankKeluarConfirmAgenda'])->name('bank-keluar.confirm-agenda');
        Route::delete('/bank-keluar/bulk', [AdminBankController::class, 'bankKeluarBulkDestroy'])->name('bank-keluar.bulk-destroy');
        Route::put('/bank-keluar/{id}', [AdminBankController::class, 'bankKeluarUpdate'])->whereNumber('id')->name('bank-keluar.update');
        Route::delete('/bank-keluar/{id}', [AdminBankController::class, 'bankKeluarDestroy'])->whereNumber('id')->name('bank-keluar.destroy');

        // Daftar VA CRUD
        Route::post('/va-accounts', [AdminBankController::class, 'vaStore'])->name('va-accounts.store');
        Route::put('/va-accounts/{id}', [AdminBankController::class, 'vaUpdate'])->whereNumber('id')->name('va-accounts.update');
        Route::delete('/va-accounts/{id}', [AdminBankController::class, 'vaDestroy'])->whereNumber('id')->name('va-accounts.destroy');

        // Google Sheets Sync
        Route::get('/sync-sheets/status', [AdminBankController::class, 'syncSheetsStatus'])->name('sync-sheets.status');
        Route::post('/sync-sheets/run', [AdminBankController::class, 'syncSheetsRun'])->name('sync-sheets.run');
    });

    // Strict Virtual Account Role Gate — VA Dashboard, Cash Flow & Scoped Local-First Sync
    Route::middleware(['cashbank.token:va'])->prefix('va')->name('va.')->group(function () {
        Route::get('/dashboard', [VaController::class, 'dashboard'])->name('dashboard');
        Route::get('/cashflow', [VaController::class, 'cashflow'])->name('cashflow');
        Route::get('/cashflow/rincian', [VaController::class, 'cashflowRincian'])->name('cashflow.rincian');

        Route::prefix('sync')->name('sync.')->group(function () {
            Route::get('/master', [VaController::class, 'syncMaster'])->name('master');
            Route::get('/stream/{table}', [VaController::class, 'syncStream'])
                ->whereIn('table', ['bank_masuk', 'bank_keluars', 'cashflows'])
                ->name('stream');
            Route::get('/active-ids/{table}', [VaController::class, 'syncActiveIds'])
                ->whereIn('table', ['bank_masuk', 'bank_keluars', 'cashflows'])
                ->name('active-ids');
        });
    });
});
