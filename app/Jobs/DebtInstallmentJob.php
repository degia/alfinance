<?php

namespace App\Jobs;

use App\Enums\DebtMethod;
use App\Models\Debt;
use App\Services\Debt\DebtInstallmentBiller;
use App\Support\Workspace\ActiveWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Membuat tagihan iuran untuk semua utang Metode Tenor yang jatuh tempo.
 *
 * Seperti {@see RecurringTransactionJob}, job ini berjalan tanpa request, jadi
 * tiap utang diproses dengan workspace-nya dikunci sementara. Aman dijalankan
 * ulang: idempotensinya ada di {@see DebtInstallmentBiller}.
 */
class DebtInstallmentJob implements ShouldQueue
{
    use Queueable;

    public function handle(DebtInstallmentBiller $biller): void
    {
        $previousScope = ActiveWorkspace::workspace();

        try {
            Debt::allWorkspaces()
                ->where('method', DebtMethod::Tenor->value)
                ->whereNotNull('account_id')
                ->whereDate('next_bill_on', '<=', CarbonImmutable::today()->toDateString())
                ->with('workspace')
                ->chunkById(100, function ($debts) use ($biller): void {
                    foreach ($debts as $debt) {
                        // Workspace yang dihapus sementara tidak ditagih.
                        if ($debt->workspace === null) {
                            continue;
                        }

                        ActiveWorkspace::set($debt->workspace);

                        // Satu utang yang gagal tidak boleh menahan tagihan
                        // utang lain; tanggalnya belum maju, jadi dicoba lagi
                        // di jalan berikutnya.
                        try {
                            $biller->billDue($debt);
                        } catch (Throwable $exception) {
                            report($exception);
                        }
                    }
                });
        } finally {
            ActiveWorkspace::set($previousScope);
        }
    }
}
