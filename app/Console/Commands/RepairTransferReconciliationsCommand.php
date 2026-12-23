<?php

namespace App\Console\Commands;

use App\Models\Reconciliation;
use App\Models\Workspace;
use App\Services\Reconciliation\ReconciliationService;
use App\Support\Money;
use App\Support\Workspace\ActiveWorkspace;
use Illuminate\Console\Command;

/**
 * Menghapus penyesuaian rekonsiliasi palsu akibat transfer yang dulu hanya
 * bisa dicocokkan di satu akun.
 *
 * Tanpa `--apply` hanya melaporkan. Sesi diperbaiki hanya kalau transfer yang
 * terlewat menjelaskan SELURUH penyesuaiannya; selain itu selisihnya mungkin
 * asli dan harus diperiksa user sendiri.
 */
class RepairTransferReconciliationsCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'reconciliations:repair-transfers {--apply : Terapkan perbaikan, bukan hanya laporan}';

    /**
     * @var string
     */
    protected $description = 'Ganti penyesuaian rekonsiliasi palsu dengan transfer yang terlewat';

    public function handle(ReconciliationService $service): int
    {
        $apply = (bool) $this->option('apply');
        $found = 0;

        foreach (Workspace::query()->orderBy('id')->get() as $workspace) {
            ActiveWorkspace::set($workspace);

            try {
                $sessions = Reconciliation::query()
                    ->completed()
                    ->whereNotNull('adjustment_transaction_id')
                    ->with('account', 'adjustmentTransaction')
                    ->orderBy('id')
                    ->get();

                foreach ($sessions as $session) {
                    $missed = $service->missedTransfers($session);

                    if ($missed->isEmpty()) {
                        continue;
                    }

                    $found++;
                    $before = $session->account?->cached_balance;
                    $label = sprintf(
                        'Sesi #%d (%s): penyesuaian %s, %d transfer terlewat',
                        $session->id,
                        $session->account?->name,
                        Money::format($session->adjustmentTransaction?->amount),
                        $missed->count(),
                    );

                    if (! $service->explainsAdjustment($session, $missed)) {
                        $this->components->warn($label.' — jumlahnya tidak sama, periksa manual.');

                        continue;
                    }

                    if (! $apply) {
                        $this->components->info($label.' — bisa diperbaiki.');

                        continue;
                    }

                    $service->replaceAdjustmentWithTransfers($session, $missed);

                    $this->components->info(sprintf(
                        '%s — diperbaiki, saldo %s menjadi %s.',
                        $label,
                        Money::format($before),
                        Money::format($session->account?->fresh()?->cached_balance),
                    ));
                }
            } finally {
                ActiveWorkspace::forget();
            }
        }

        if ($found === 0) {
            $this->components->info('Tidak ada penyesuaian yang perlu diperbaiki.');
        } elseif (! $apply) {
            $this->components->info('Belum ada yang diubah. Jalankan dengan --apply untuk memperbaiki.');
        }

        return self::SUCCESS;
    }
}
