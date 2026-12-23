<?php

namespace App\Services\Debt;

use App\Enums\DebtMethod;
use App\Enums\TransactionStatus;
use App\Enums\TransactionType;
use App\Models\Debt;
use App\Models\DebtPayment;
use App\Models\Transaction;
use App\Services\Transactions\TransactionManager;
use App\Support\Money;
use App\Support\MonthlyDay;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Membuat tagihan iuran bulanan untuk utang/piutang Metode Tenor.
 *
 * Tagihan adalah transaksi `pending` yang menunjuk utangnya lewat
 * `transactions.bill_debt_id`. Saldo akun dan sisa utang baru berubah saat user
 * mengonfirmasi ({@see TransactionManager::confirm()}).
 *
 * Idempoten: `debts.next_bill_on` dimajukan di DB transaction yang sama dengan
 * pembuatan tagihannya, di bawah row lock.
 */
class DebtInstallmentBiller
{
    public function __construct(private readonly TransactionManager $transactions) {}

    /**
     * Buat semua tagihan yang sudah jatuh tempo, termasuk bulan yang terlewat
     * selama scheduler mati.
     *
     * @return int jumlah tagihan yang dibuat
     */
    public function billDue(Debt $debt, ?CarbonImmutable $today = null): int
    {
        $today ??= CarbonImmutable::today();
        $created = 0;

        while (($billed = $this->billNext((int) $debt->id, $today)) !== null) {
            $created += $billed ? 1 : 0;
        }

        return $created;
    }

    /**
     * Tagihan yang masih menunggu konfirmasi, paling lama lebih dulu.
     *
     * @return Collection<int, Transaction>
     */
    public function pendingBills(Debt $debt): Collection
    {
        return $this->pendingQuery($debt)
            ->orderBy('occurred_at')
            ->orderBy('id')
            ->get();
    }

    /**
     * Proses satu tanggal tagihan.
     *
     * @return bool|null true = tagihan dibuat, false = tanggalnya dilewati,
     *                   null = tidak ada lagi yang jatuh tempo
     */
    private function billNext(int $debtId, CarbonImmutable $today): ?bool
    {
        return DB::transaction(function () use ($debtId, $today): ?bool {
            $debt = Debt::allWorkspaces()->whereKey($debtId)->lockForUpdate()->first();

            if ($debt === null
                || $debt->method !== DebtMethod::Tenor
                || $debt->bill_day === null
                || $debt->next_bill_on === null
                || $debt->next_bill_on->greaterThan($today)
                // Tanpa akun transaksinya tidak bisa dibuat. Tanggalnya tidak
                // dimajukan supaya tagihannya menyusul setelah akun dipilih.
                || $debt->account_id === null) {
                return null;
            }

            $date = $debt->next_bill_on;
            $amount = $this->alreadyHandled($debt, $date) ? null : $this->nextAmount($debt);

            $debt->last_billed_on = $date;
            $debt->next_bill_on = MonthlyDay::monthsAfter($date, 1, $debt->bill_day);
            $debt->save();

            if ($amount === null) {
                return false;
            }

            $this->createBill($debt, $date, $amount);

            return true;
        });
    }

    /**
     * Tanggal ini sudah punya tagihan atau pembayaran — mis. user sudah
     * mencatat cicilannya sendiri, atau backup lama baru saja di-restore.
     */
    private function alreadyHandled(Debt $debt, CarbonImmutable $date): bool
    {
        return $this->pendingQuery($debt)->whereDate('occurred_at', $date->toDateString())->exists()
            || DebtPayment::allWorkspaces()
                ->where('workspace_id', $debt->workspace_id)
                ->where('debt_id', $debt->id)
                ->whereDate('paid_at', $date->toDateString())
                ->exists();
    }

    /**
     * Nominal tagihan berikutnya, dibatasi sisa yang belum ditagih. Null kalau
     * utangnya lunas atau sisanya sudah tercakup tagihan yang menunggu.
     */
    private function nextAmount(Debt $debt): ?string
    {
        $installment = Money::toCents($debt->installmentAmount() ?? '0.00');
        $outstanding = Money::toCents($debt->remaining)
            - Money::toCents((string) $this->pendingQuery($debt)->sum('amount'));

        if ($installment <= 0 || $outstanding <= 0) {
            return null;
        }

        $amount = min($installment, $outstanding);
        $leftover = $outstanding - $amount;

        // Sisa pembulatan (paling banyak satu rupiah per cicilan) digabung ke
        // tagihan terakhir, bukan ditagih sendiri sebulan kemudian.
        if ($leftover < $amount && $leftover < 100 * ($debt->term_count ?? 0)) {
            $amount = $outstanding;
        }

        return Money::fromCents($amount);
    }

    private function createBill(Debt $debt, CarbonImmutable $date, string $amount): void
    {
        $transaction = $this->transactions->create([
            'account_id' => $debt->account_id,
            'type' => $debt->isPayable() ? TransactionType::Expense : TransactionType::Income,
            'amount' => $amount,
            'occurred_at' => $date,
            'note' => sprintf('Iuran %s - %s', $debt->isPayable() ? 'utang' : 'piutang', $debt->counterparty),
            'status' => TransactionStatus::Pending,
        ]);

        $transaction->bill_debt_id = (int) $debt->id;
        $transaction->save();
    }

    /**
     * @return Builder<Transaction>
     */
    private function pendingQuery(Debt $debt): Builder
    {
        return Transaction::allWorkspaces()
            ->where('workspace_id', $debt->workspace_id)
            ->where('bill_debt_id', $debt->id)
            ->pending();
    }
}
