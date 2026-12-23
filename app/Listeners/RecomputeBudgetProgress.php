<?php

namespace App\Listeners;

use App\Events\TransactionDeleted;
use App\Events\TransactionSaved;
use App\Jobs\RecomputeBudgetProgressJob;
use App\Services\Budgets\BudgetService;
use App\Services\Cache\CacheContext;
use App\Services\Cache\WorkspaceCache;

/**
 * Setiap transaksi yang tersimpan atau terhapus membuat progress anggaran
 * dihitung ulang lewat antrean (ARCHITECTURE.md §2.3).
 *
 * Listener ini sengaja tipis: ia hanya menerjemahkan event transaksi
 * (workspace + bulan) menjadi job agregat. Semua perhitungan nominal tetap
 * di {@see BudgetService} supaya tidak ada dua
 * implementasi aturan yang bisa berbeda.
 *
 * Event dikirim setelah commit, jadi job tidak mungkin membaca transaksi yang
 * sebenarnya sudah dibatalkan.
 */
class RecomputeBudgetProgress
{
    public function __construct(private readonly WorkspaceCache $cache) {}

    public function handleSaved(TransactionSaved $event): void
    {
        // Bisa lebih dari satu bulan: tanggal transaksi yang dikoreksi ke bulan
        // lain membuat progress anggaran bulan lamanya ikut basi.
        foreach ($event->months() as $month) {
            $this->queueFor($event->workspaceId(), $month);
        }
    }

    public function handleDeleted(TransactionDeleted $event): void
    {
        $this->queueFor($event->workspaceId(), $event->month());
    }

    private function queueFor(int $workspaceId, string $month): void
    {
        $this->cache->markRefreshing($workspaceId, CacheContext::DashboardBreakdown, $month);

        RecomputeBudgetProgressJob::dispatch($workspaceId, $month);
    }
}
