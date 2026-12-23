<?php

namespace App\Jobs\Concerns;

use App\Services\Cache\CacheContext;
use App\Services\Cache\WorkspaceCache;
use Closure;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;

/**
 * Perilaku bersama job yang membangun ulang satu tabel agregat per
 * workspace + bulan.
 *
 * Dipakai bersama `ShouldBeUniqueUntilProcessing`, bukan `ShouldBeUnique`:
 * kunci unik dilepas saat job MULAI, jadi transaksi yang tersimpan ketika job
 * sedang berjalan tetap mengantrekan satu hitung ulang lagi. Dengan
 * `ShouldBeUnique` dispatch itu dibuang diam-diam dan angkanya tertinggal
 * sampai ada perubahan berikutnya.
 *
 * @property-read int $workspaceId
 * @property-read string $month
 */
trait RefreshesWorkspaceAggregate
{
    /**
     * Batas percobaan. Hanya terpakai saat job dilepas kembali ke antrean oleh
     * `WithoutOverlapping`; kegagalan hitung sendiri tidak pernah di-retry.
     */
    public int $tries = 30;

    /**
     * Dua eksekusi untuk bulan yang sama harus bergiliran. Kalau berjalan
     * bersamaan, yang membaca data lebih dulu bisa menulis paling akhir dan
     * menimpa angka baru dengan angka lama.
     *
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping($this->uniqueId()))
                ->releaseAfter(1)
                ->expireAfter(60),
        ];
    }

    /**
     * Jalankan perhitungan, lalu buang cache workspace.
     *
     * Cache sudah dihapus saat transaksi disimpan, tetapi request yang masuk
     * sebelum job selesai membaca tabel agregat yang masih lama dan
     * menyimpannya lagi ke cache selama TTL penuh. Karena itu cache dihapus
     * sekali lagi di sini, setelah angka barunya benar-benar tertulis.
     */
    private function refreshAggregate(CacheContext $context, Closure $recompute, string $failureMessage): void
    {
        $cache = app(WorkspaceCache::class);
        $token = $cache->refreshToken($this->workspaceId, $context, $this->month);

        try {
            $recompute();
        } catch (\Throwable $exception) {
            // Kegagalan agregat tidak boleh menggagalkan penulisan transaksi:
            // angkanya dibangun ulang pada eksekusi berikutnya.
            Log::error($failureMessage, [
                'workspace_id' => $this->workspaceId,
                'month' => $this->month,
                'exception' => $exception->getMessage(),
            ]);
        } finally {
            $cache->forgetAll($this->workspaceId);
            $cache->finishRefreshing($this->workspaceId, $context, $this->month, $token);
        }
    }
}
