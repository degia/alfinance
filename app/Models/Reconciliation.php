<?php

namespace App\Models;

use App\Enums\ReconciliationStatus;
use App\Services\Reconciliation\ReconciliationService;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Database\Factories\ReconciliationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Satu sesi rekonsiliasi: mencocokkan catatan sebuah akun dengan rekening
 * koran sampai `statement_date`.
 *
 * Alur hidupnya: sesi dibuat dengan saldo akhir menurut bank → user
 * mencentang transaksi yang muncul di rekening koran → sisa selisih ditutup
 * (opsional) oleh satu transaksi penyesuaian → sesi dikunci.
 *
 * Model ini sengaja tidak menghitung apa pun yang menyentuh saldo. Semua
 * mutasi (centang, tutup, buka kembali) lewat {@see ReconciliationService}
 * supaya `accounts.cached_balance` tetap punya satu jalur tulis.
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $account_id
 * @property ReconciliationStatus $status
 * @property CarbonImmutable $statement_date
 * @property string $opening_balance
 * @property string $statement_balance
 * @property string|null $cleared_total
 * @property string|null $difference
 * @property int|null $adjustment_transaction_id
 * @property string|null $notes
 * @property CarbonImmutable|null $completed_at
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Fillable([
    'account_id',
    'statement_date',
    'statement_balance',
    'notes',
])]
class Reconciliation extends WorkspaceScopedModel
{
    /** @use HasFactory<ReconciliationFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ReconciliationStatus::class,
            'statement_date' => 'date',
            'opening_balance' => 'decimal:2',
            'statement_balance' => 'decimal:2',
            'cleared_total' => 'decimal:2',
            'difference' => 'decimal:2',
            'completed_at' => 'datetime',
            'account_id' => 'integer',
            'adjustment_transaction_id' => 'integer',
            'created_by' => 'integer',
            'updated_by' => 'integer',
        ];
    }

    /**
     * Sama seperti {@see Transaction::booted()}: status default harus di-set
     * di model, bukan hanya di default kolom, supaya instance yang belum
     * tersimpan pun sudah punya status yang benar.
     *
     * `parent::booted()` wajib dipanggil — di sanalah global scope workspace
     * dan pengisi otomatis `workspace_id` didaftarkan.
     */
    protected static function booted(): void
    {
        parent::booted();

        static::creating(function (self $reconciliation): void {
            $reconciliation->status ??= ReconciliationStatus::InProgress;
        });
    }

    /*
     |--------------------------------------------------------------------------
     | Relasi
     |--------------------------------------------------------------------------
     */

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * Transaksi yang dicentang di sesi ini sebagai akun sumber. Transfer masuk
     * tidak ikut; daftar lengkapnya ada di `ReconciliationService`.
     *
     * @return HasMany<Transaction, $this>
     */
    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    /**
     * Transaksi "Penyesuaian rekonsiliasi" yang dibuat untuk menutup selisih.
     *
     * @return BelongsTo<Transaction, $this>
     */
    public function adjustmentTransaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'adjustment_transaction_id');
    }

    /*
     |--------------------------------------------------------------------------
     | Scope
     |--------------------------------------------------------------------------
     */

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeInProgress(Builder $query): Builder
    {
        return $query->where('status', ReconciliationStatus::InProgress->value);
    }

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeCompleted(Builder $query): Builder
    {
        return $query->where('status', ReconciliationStatus::Completed->value);
    }

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeForAccount(Builder $query, int $accountId): Builder
    {
        return $query->where('account_id', $accountId);
    }

    /*
     |--------------------------------------------------------------------------
     | Status
     |--------------------------------------------------------------------------
     */

    public function isInProgress(): bool
    {
        return $this->status === ReconciliationStatus::InProgress;
    }

    public function isCompleted(): bool
    {
        return $this->status === ReconciliationStatus::Completed;
    }

    /**
     * Saldo yang seharusnya tercatat bila seluruh transaksi tercentang benar:
     * titik awal yang disepakati + dampak transaksi yang dicocokkan.
     */
    public function reconciledBalance(string|int|null $clearedTotal): string
    {
        return Money::add($this->opening_balance, $clearedTotal);
    }

    /**
     * Selisih antara saldo menurut bank dan saldo hasil rekonsiliasi.
     *
     * Positif berarti bank mencatat lebih banyak uang daripada aplikasi —
     * ada pemasukan yang belum tercatat. Negatif sebaliknya.
     */
    public function differenceAgainst(string|int|null $clearedTotal): string
    {
        return Money::subtract(
            $this->statement_balance,
            $this->reconciledBalance($clearedTotal),
        );
    }
}
