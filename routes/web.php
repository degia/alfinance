<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\AccountImageController;
use App\Http\Controllers\BackupController;
use App\Http\Controllers\BudgetController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DebtController;
use App\Http\Controllers\ExportController;
use App\Http\Controllers\HitunganController;
use App\Http\Controllers\NetWorthController;
use App\Http\Controllers\ReconciliationController;
use App\Http\Controllers\RecurringRuleController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\Settings\SidebarPreferenceController;
use App\Http\Controllers\TagController;
use App\Http\Controllers\TransactionController;
use App\Http\Controllers\WorkspaceController;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

/*
|--------------------------------------------------------------------------
| Root
|--------------------------------------------------------------------------
| Tidak ada landing page lagi: tamu langsung diarahkan ke form login,
| sedangkan user yang sudah masuk diarahkan ke dashboard.
*/
Route::get('/', function () {
    return Auth::check()
        ? redirect()->route('dashboard')
        : redirect()->route('login');
})->name('home');

/*
|--------------------------------------------------------------------------
| Workspace (multi-tenant)
|--------------------------------------------------------------------------
| Rute ini berada DI LUAR middleware `workspace.selected` supaya user tetap
| bisa memilih / membuat workspace ketika belum ada workspace aktif.
*/
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('workspaces', [WorkspaceController::class, 'index'])->name('workspaces.index');
    Route::post('workspaces', [WorkspaceController::class, 'store'])->name('workspaces.store');
    Route::post('workspaces/{workspace}/switch', [WorkspaceController::class, 'switch'])->name('workspaces.switch');
    Route::delete('workspaces/{workspace}/leave', [WorkspaceController::class, 'leave'])->name('workspaces.leave');

    // Penghapusan dibuat dua langkah: `destroy` memindahkan ke Sampah (bisa
    // dibatalkan lewat `restore`), `force` baru membuang datanya permanen.
    // `restore`/`force` memakai `withTrashed()` karena targetnya justru baris
    // yang sudah tersaring keluar oleh scope soft delete.
    Route::delete('workspaces/{workspace}', [WorkspaceController::class, 'destroy'])->name('workspaces.destroy');
    Route::post('workspaces/{workspace}/restore', [WorkspaceController::class, 'restore'])
        ->withTrashed()
        ->name('workspaces.restore');
    Route::delete('workspaces/{workspace}/force', [WorkspaceController::class, 'forceDestroy'])
        ->withTrashed()
        ->name('workspaces.forceDestroy');

    // Preferensi UI ringan (tidak melalui Inertia, dipanggil dengan debounce).
    Route::post('settings/sidebar', SidebarPreferenceController::class)->name('settings.sidebar');
});

Route::middleware(['auth', 'verified', 'workspace.selected'])->group(function () {
    /*
    |----------------------------------------------------------------------
    | Dashboard (Fase 5)
    |----------------------------------------------------------------------
    | Halaman ini dibaca dari cache + `dashboard_snapshots`, jadi tidak ada
    | agregasi `transactions` di jalur request (ARCHITECTURE.md §2.1).
    | Query `month`/`trend` hanya memilih potongan mana yang ditampilkan.
    */
    Route::get('dashboard', [DashboardController::class, 'index'])->name('dashboard');

    /*
    |----------------------------------------------------------------------
    | Laporan (Fase 5)
    |----------------------------------------------------------------------
    | Satu halaman ber-tab: Cash Flow Statement, Budget vs Actual, Expense
    | Breakdown. Rentang tanggal masuk ke cache key, jadi ganti filter tidak
    | memicu recompute manual.
    */
    Route::get('reports', [ReportController::class, 'index'])->name('reports.index');

    /*
    |----------------------------------------------------------------------
    | Ekspor & Backup (Fase 7)
    |----------------------------------------------------------------------
    | Satu halaman menampilkan riwayat ekspor (PDF/Excel via antrean) dan
    | backup JSON. Semua proses berat dipindah ke job; route ini hanya
    | membuat permintaan, men-download berkas siap pakai, dan (untuk backup)
    | menjalankan preview dry-run lalu restore setelah konfirmasi. Rate
    | limiter `exports`/`backups`/`backups.restore` dibatasi per user
    | (AppServiceProvider).
    */
    Route::get('exports', [ExportController::class, 'index'])->name('exports.index');
    Route::post('exports', [ExportController::class, 'store'])->middleware('throttle:exports')->name('exports.store');
    Route::get('exports/{export_job}/download', [ExportController::class, 'download'])->name('exports.download');

    Route::post('backups', [BackupController::class, 'store'])->middleware('throttle:backups')->name('backups.store');
    Route::post('backups/import', [BackupController::class, 'importBackup'])->middleware('throttle:backups')->name('backups.importBackup');
    Route::post('backups/{backup}/preview', [BackupController::class, 'preview'])->middleware('throttle:backups')->name('backups.preview');
    Route::post('backups/{backup}/restore', [BackupController::class, 'restore'])->middleware('throttle:backups.restore')->name('backups.restore');
    Route::get('backups/{backup}/download', [BackupController::class, 'download'])->name('backups.download');

    /*
    |----------------------------------------------------------------------
    | Master data (Fase 2)
    |----------------------------------------------------------------------
    | Semua data di-scope ke workspace aktif, jadi route wajib memakai
    | middleware `workspace.selected` — tanpa itu tidak ada konteks tenant.
    */
    Route::get('accounts', [AccountController::class, 'index'])->name('accounts.index');
    Route::post('accounts', [AccountController::class, 'store'])->name('accounts.store');
    Route::put('accounts/{account}', [AccountController::class, 'update'])->name('accounts.update');
    Route::post('accounts/{account}/archive', [AccountController::class, 'archive'])->name('accounts.archive');
    Route::post('accounts/{account}/restore', [AccountController::class, 'restore'])->name('accounts.restore');
    Route::get('accounts/{account}/images/{kind}', [AccountImageController::class, 'show'])
        ->whereIn('kind', ['logo', 'background'])
        ->name('accounts.images.show');
    // Dibatasi karena server ini yang membuka situs yang ditempel user.
    Route::post('accounts/fetch-logo', [AccountImageController::class, 'fetchLogo'])
        ->middleware('throttle:20,1')
        ->name('accounts.fetch-logo');

    Route::get('categories', [CategoryController::class, 'index'])->name('categories.index');
    Route::post('categories', [CategoryController::class, 'store'])->name('categories.store');
    Route::put('categories/{category}', [CategoryController::class, 'update'])->name('categories.update');
    Route::delete('categories/{category}', [CategoryController::class, 'destroy'])->name('categories.destroy');

    Route::get('tags', [TagController::class, 'index'])->name('tags.index');
    Route::post('tags', [TagController::class, 'store'])->name('tags.store');
    Route::put('tags/{tag}', [TagController::class, 'update'])->name('tags.update');
    Route::delete('tags/{tag}', [TagController::class, 'destroy'])->name('tags.destroy');

    /*
    |----------------------------------------------------------------------
    | Transaksi (Fase 3)
    |----------------------------------------------------------------------
    | `store`/`update`/`destroy` menyentuh `accounts.cached_balance`, jadi
    | keduanya hanya lewat TransactionManager (DB transaction) dan butuh
    | ability `editData` — viewer melihat daftar, tapi tidak bisa menulis.
    */
    Route::get('transactions', [TransactionController::class, 'index'])->name('transactions.index');
    Route::get('transactions/create', [TransactionController::class, 'create'])->name('transactions.create');
    Route::post('transactions', [TransactionController::class, 'store'])->name('transactions.store');
    Route::get('transactions/{transaction}/edit', [TransactionController::class, 'edit'])->name('transactions.edit');
    Route::put('transactions/{transaction}', [TransactionController::class, 'update'])->name('transactions.update');
    Route::delete('transactions/{transaction}', [TransactionController::class, 'destroy'])->name('transactions.destroy');

    // Instance transaksi berulang yang menunggu konfirmasi.
    Route::post('transactions/{transaction}/confirm', [TransactionController::class, 'confirm'])->name('transactions.confirm');
    Route::post('transactions/{transaction}/discard', [TransactionController::class, 'discard'])->name('transactions.discard');

    // Lampiran bukti: unduh lewat controller supaya tenant scope ikut berlaku.
    Route::get('attachments/{attachment}', [TransactionController::class, 'download'])->name('transactions.attachments.download');

    /*
    |----------------------------------------------------------------------
    | Rekonsiliasi
    |----------------------------------------------------------------------
    | Mencocokkan catatan sebuah akun dengan rekening korannya. `mark`
    | hanya menandai baris (tidak menyentuh saldo), sedangkan `complete`
    | boleh membuat satu transaksi "Penyesuaian rekonsiliasi" — dan karena
    | itu menyentuh `accounts.cached_balance`, jalannya lewat
    | TransactionManager seperti modul lain.
    |
    | Sesi yang selesai mengunci transaksi di dalamnya. `reopen` adalah
    | satu-satunya jalur yang boleh melepas kunci itu, jadi ia POST (punya
    | efek samping: penyesuaiannya ikut ditarik dan saldo kembali).
    | `destroy` hanya untuk sesi yang masih berjalan.
    */
    Route::get('reconciliations', [ReconciliationController::class, 'index'])->name('reconciliations.index');
    Route::post('reconciliations', [ReconciliationController::class, 'store'])->name('reconciliations.store');
    Route::get('reconciliations/{reconciliation}', [ReconciliationController::class, 'show'])->name('reconciliations.show');
    Route::post('reconciliations/{reconciliation}/mark', [ReconciliationController::class, 'mark'])->name('reconciliations.mark');
    Route::post('reconciliations/{reconciliation}/complete', [ReconciliationController::class, 'complete'])->name('reconciliations.complete');
    Route::post('reconciliations/{reconciliation}/reopen', [ReconciliationController::class, 'reopen'])->name('reconciliations.reopen');
    Route::delete('reconciliations/{reconciliation}', [ReconciliationController::class, 'destroy'])->name('reconciliations.destroy');

    /*
    |----------------------------------------------------------------------
    | Transaksi berulang (Fase 3)
    |----------------------------------------------------------------------
    | Rule tidak pernah dihapus: nonaktif berarti `is_active = false` supaya
    | histori instance tetap punya induk yang jelas.
    */
    Route::get('recurring-rules', [RecurringRuleController::class, 'index'])->name('recurring-rules.index');
    Route::post('recurring-rules', [RecurringRuleController::class, 'store'])->name('recurring-rules.store');
    Route::put('recurring-rules/{recurring_rule}', [RecurringRuleController::class, 'update'])->name('recurring-rules.update');
    Route::post('recurring-rules/{recurring_rule}/toggle', [RecurringRuleController::class, 'toggle'])->name('recurring-rules.toggle');

    /*
    |----------------------------------------------------------------------
    | Anggaran (Fase 4)
    |----------------------------------------------------------------------
    | Limit per kategori per bulan. Halaman ini membaca
    | `budget_progress_cache`, jadi `store`/`update`/`destroy` hanya menulis
    | limit + cache lewat BudgetService (DB transaction) dan butuh ability
    | `editData`.
    |
    | `show` adalah "cursor view": ringkasan limit + transaksi mentah yang
    | memotongnya, dimuat bertahap lewat cursor pagination (ARCHITECTURE.md
    | §2.1 butir 5). Cukup `view`, jadi Viewer pun boleh membuka detail.
    */
    Route::get('budgets', [BudgetController::class, 'index'])->name('budgets.index');
    Route::get('budgets/{budget}', [BudgetController::class, 'show'])->name('budgets.show');
    Route::post('budgets', [BudgetController::class, 'store'])->name('budgets.store');
    Route::put('budgets/{budget}', [BudgetController::class, 'update'])->name('budgets.update');
    Route::delete('budgets/{budget}', [BudgetController::class, 'destroy'])->name('budgets.destroy');

    /*
    |----------------------------------------------------------------------
    | Net worth (Fase 4)
    |----------------------------------------------------------------------
    | Item aset/kewajiban manual. Tren diambil dari `net_worth_snapshots`
    | (ditulis job terjadwal), bukan dari agregasi transaksi per request.
    */
    Route::get('net-worth', [NetWorthController::class, 'index'])->name('net-worth.index');
    Route::post('net-worth/items', [NetWorthController::class, 'store'])->name('net-worth.store');
    Route::put('net-worth/items/{net_worth_item}', [NetWorthController::class, 'update'])->name('net-worth.update');
    Route::delete('net-worth/items/{net_worth_item}', [NetWorthController::class, 'destroy'])->name('net-worth.destroy');

    /*
    |----------------------------------------------------------------------
    | Hitungan (kalkulator anggaran bulanan)
    |----------------------------------------------------------------------
    | Perhitungan (saldo aktual, limit harian, total rencana) dijalankan di
    | browser. Yang disimpan ke database hanya input rencananya — satu baris
    | per workspace — supaya bisa dibuka kembali; `balance` selalu dihitung
    | ulang dari total saldo akun saat halaman dimuat.
    */
    Route::get('hitungan', [HitunganController::class, 'index'])->name('hitungan.index');
    Route::post('hitungan', [HitunganController::class, 'save'])->name('hitungan.save');

    /*
    |----------------------------------------------------------------------
    | Utang & piutang (Fase 4)
    |----------------------------------------------------------------------
    | Utang yang sudah punya riwayat pembayaran tidak bisa dihapus; status
    | `settled` yang menutupnya. `payments` boleh membuat expense/income di
    | modul Transaksi lewat TransactionManager.
    */
    Route::get('debts', [DebtController::class, 'index'])->name('debts.index');
    Route::get('debts/create', [DebtController::class, 'create'])->name('debts.create');
    Route::post('debts', [DebtController::class, 'store'])->name('debts.store');
    Route::get('debts/{debt}', [DebtController::class, 'show'])->name('debts.show');
    Route::get('debts/{debt}/edit', [DebtController::class, 'edit'])->name('debts.edit');
    Route::put('debts/{debt}', [DebtController::class, 'update'])->name('debts.update');
    Route::post('debts/{debt}/payments', [DebtController::class, 'recordPayment'])->name('debts.payments.store');
    Route::delete('debts/{debt}', [DebtController::class, 'destroy'])->name('debts.destroy');
});

/*
|--------------------------------------------------------------------------
| Pratinjau halaman error (khusus local)
|--------------------------------------------------------------------------
| `bootstrap/app.php` mematikan halaman error kustom saat APP_ENV=local
| supaya Ignition tetap tampil untuk debugging. Rute ini membiarkan kita
| melihat tampilan `errors/Show.vue` untuk kode status mana pun tanpa
| mengubah APP_DEBUG.
*/
if (app()->environment('local')) {
    Route::get('debug/errors/{status}', fn (int $status) => Inertia::render('errors/Show', ['status' => $status])
        ->toResponse(request())
        ->setStatusCode($status))
        ->whereNumber('status')
        ->name('debug.errors.show');
}

require __DIR__.'/admin.php';
require __DIR__.'/settings.php';
