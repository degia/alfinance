<?php

namespace App\Jobs;

use App\Jobs\Concerns\RefreshesWorkspaceAggregate;
use App\Services\Cache\CacheContext;
use App\Services\FinancialHealth\FinancialHealthService;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Menghitung ulang skor kesehatan finansial satu workspace + bulan
 * (PRD.md §3.9, ARCHITECTURE.md §2.1 butir 4).
 *
 * Berjalan di antrean, tidak sinkron di request: user menyimpan transaksi lalu
 * skornya menyusul lewat `ScheduleAggregateRecompute`.
 *
 * Idempoten — skor dihitung ulang dari agregat bulanan dan ditulis dengan
 * upsert, jadi menjalankan berkali-kali untuk workspace + bulan yang sama
 * berakhir pada baris yang sama. Unik per workspace + bulan supaya banyak
 * transaksi beruntun hanya memicu satu perhitungan.
 */
class RecomputeFinancialHealthJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;
    use RefreshesWorkspaceAggregate;

    private const UNIQUE_FOR_SECONDS = 300;

    public function __construct(
        public readonly int $workspaceId,
        public readonly string $month,
    ) {}

    public function handle(FinancialHealthService $health): void
    {
        $this->refreshAggregate(
            CacheContext::FinancialHealth,
            fn () => $health->recompute($this->workspaceId, $this->month),
            'Gagal menghitung ulang skor kesehatan finansial.',
        );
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
