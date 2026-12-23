<?php

namespace App\Jobs;

use App\Jobs\Concerns\RefreshesWorkspaceAggregate;
use App\Services\Cache\CacheContext;
use App\Services\Dashboard\DashboardAggregator;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Membangun ulang `dashboard_snapshots` untuk satu workspace + bulan
 * (ARCHITECTURE.md §2.2, §2.3 butir 3).
 *
 * Dipanggil dari listener `ScheduleAggregateRecompute` setiap kali transaksi,
 * anggaran, akun, atau pembayaran utang berubah. Request tidak pernah menunggu
 * proses ini: listener hanya menghapus cache, angka susulan datang dari
 * antrean.
 *
 * Idempoten — hasil akhirnya turunan penuh dari transaksi bulan itu, jadi aman
 * dijalankan berulang. Karena itu unik per workspace + bulan: impor 500
 * transaksi hanya memicu satu agregasi.
 *
 * Job berjalan tanpa request, jadi tidak ada `ActiveWorkspace` dari middleware;
 * workspace datang dari argumen dan query di {@see DashboardAggregator} sudah
 * eksplisit `workspace_id`.
 */
class RecomputeDashboardSnapshotJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;
    use RefreshesWorkspaceAggregate;

    private const UNIQUE_FOR_SECONDS = 300;

    public function __construct(
        public readonly int $workspaceId,
        public readonly string $month,
    ) {}

    public function handle(DashboardAggregator $aggregator): void
    {
        $this->refreshAggregate(
            CacheContext::Dashboard,
            fn () => $aggregator->recomputeForMonth($this->workspaceId, $this->month),
            'Gagal membangun ulang snapshot dashboard.',
        );

        // Skor kesehatan dihitung DARI snapshot ini, jadi baru diantrekan
        // setelah snapshot tertulis. Kalau keduanya diantrekan bersamaan,
        // worker lain bisa menghitung skor dari snapshot yang masih lama.
        RecomputeFinancialHealthJob::dispatch($this->workspaceId, $this->month);
    }

    public function uniqueId(): string
    {
        return $this->workspaceId.':'.$this->month;
    }

    public function uniqueFor(): int
    {
        return self::UNIQUE_FOR_SECONDS;
    }
}
