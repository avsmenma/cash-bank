<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\AdminDashboardController;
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
            ->whereIn('table', ['bank_masuk', 'bank_keluars', 'cashflows'])
            ->name('stream');
        Route::get('/active-ids/{table}', [SyncController::class, 'activeIds'])
            ->whereIn('table', ['bank_masuk', 'bank_keluars', 'cashflows'])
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
