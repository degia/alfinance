<?php

namespace App\Services\Reconciliation;

use App\Enums\CategoryIcon;
use App\Enums\ReconciliationStatus;
use App\Enums\TransactionType;
use App\Models\Account;
use App\Models\Category;
use App\Models\Reconciliation;
use App\Models\Transaction;
use App\Services\Transactions\TransactionManager;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Satu-satunya pintu tulis untuk rekonsiliasi.
 *
 * Rekonsiliasi menjawab satu pertanyaan: "apakah saldo yang dicatat aplikasi
 * sama dengan saldo menurut bank?". Caranya mencentang transaksi yang benar
 * muncul di rekening koran, lalu membandingkan:
 *
 *     saldo_menurut_bank  vs  saldo_awal_sesi + dampak_transaksi_tercentang
 *
 * Sisa selisihnya ditutup oleh satu transaksi "Penyesuaian rekonsiliasi" yang
 * dibuat lewat {@see TransactionManager} — bukan dengan menulis
 * `accounts.cached_balance` langsung. Aturan di ARCHITECTURE.md §2.1 butir 2
 * tetap berlaku di sini: saldo hanya bergerak karena ada transaksi, dan setiap
 * pergerakan meninggalkan jejak yang bisa dilihat user di daftar transaksi.
 *
 * Menutup sesi mengunci transaksi di dalamnya (`reconciled_at` terisi). Itu
 * yang membuat hasil rekonsiliasi bertahan: tanpa kunci, nominal sebuah
 * transaksi bisa diubah besok dan sesi yang sudah ditutup langsung berbohong.
 *
 * Sebuah transfer muncul di rekening koran kedua akunnya, jadi tiap sisinya
 * dicocokkan sendiri-sendiri. Klaim di satu akun tidak boleh menyembunyikannya
 * dari akun satunya: selisihnya akan tertutup oleh penyesuaian palsu.
 */
class ReconciliationService
{
    /**
     * Kategori untuk transaksi penyesuaian, dibuat otomatis saat pertama kali
     * dipakai supaya user tidak wajib menyiapkan master data lebih dulu.
     */
    public const ADJUSTMENT_CATEGORY_NAME = 'Penyesuaian Rekonsiliasi';

    /**
     * Ungu — warna aksen aplikasi, supaya penyesuaian mudah dibedakan dari
     * pengeluaran biasa di donut chart laporan.
     */
    private const ADJUSTMENT_CATEGORY_COLOR = '#7c3aed';

    /**
     * Kolom penanda untuk tiap sisi sebuah transaksi.
     */
    private const SIDES = [
        ['account' => 'account_id', 'session' => 'reconciliation_id', 'locked_at' => 'reconciled_at'],
        ['account' => 'transfer_to_account_id', 'session' => 'transfer_reconciliation_id', 'locked_at' => 'transfer_reconciled_at'],
    ];

    public function __construct(
        private readonly TransactionManager $transactions,
    ) {}

    /**
     * Mulai sesi baru untuk sebuah akun.
     *
     * `opening_balance` diambil dari saldo akhir sesi terakhir yang sudah
     * selesai, atau `initial_balance` akun bila ini sesi pertama. Nilainya
     * dibekukan di baris sesi: koreksi saldo awal akun setelah ini tidak boleh
     * mengubah hasil rekonsiliasi yang sudah berjalan.
     */
    public function start(
        Account $account,
        string $statementDate,
        string $statementBalance,
        ?string $notes = null,
        ?int $actorId = null,
    ): Reconciliation {
        abort_if(
            $this->inProgressFor($account) !== null,
            422,
            'Akun ini masih punya sesi rekonsiliasi yang berjalan.',
        );

        $reconciliation = new Reconciliation([
            'account_id' => $account->id,
            'statement_date' => $statementDate,
            'statement_balance' => $statementBalance,
            'notes' => $notes,
        ]);

        $reconciliation->workspace_id = $account->workspace_id;
        $reconciliation->opening_balance = $this->openingBalanceFor($account);
        $reconciliation->created_by = $actorId;
        $reconciliation->updated_by = $actorId;
        $reconciliation->save();

        return $reconciliation;
    }

    /**
     * Sesi yang masih berjalan untuk sebuah akun, kalau ada.
     *
     * Hanya boleh ada satu: dua sesi berjalan pada akun yang sama akan
     * memperebutkan transaksi yang belum diklaim dan menghasilkan dua saldo
     * awal yang saling bertentangan.
     */
    public function inProgressFor(Account $account): ?Reconciliation
    {
        return Reconciliation::query()
            ->forAccount((int) $account->id)
            ->inProgress()
            ->first();
    }

    /**
     * Baris yang tampil di lembar kerja sebuah sesi.
     *
     * Isinya dua kelompok sekaligus:
     * - transaksi yang sudah dicentang di sesi ini, dan
     * - kandidat: transaksi posted pada akun tersebut, sampai tanggal
     *   rekening koran, yang belum diklaim sesi mana pun.
     *
     * Transaksi lama yang belum pernah dicocokkan ikut muncul walau tanggalnya
     * jauh sebelum periode ini — itu justru inti rekonsiliasi: cek yang belum
     * cair bulan lalu harus tetap terlihat sampai benar-benar muncul di bank.
     *
     * Instance `pending` sengaja tidak ikut: belum menyentuh saldo, jadi tidak
     * ada yang bisa dicocokkan.
     *
     * @return Collection<int, Transaction>
     */
    public function worksheet(Reconciliation $reconciliation): Collection
    {
        return $this->candidateQuery($reconciliation)
            ->with([
                'account:id,workspace_id,name,type',
                'transferToAccount:id,workspace_id,name,type',
                'category:id,workspace_id,parent_id,name,color',
            ])
            ->orderBy('occurred_at')
            ->orderBy('id')
            ->get();
    }

    /**
     * Centang (atau lepas) sejumlah transaksi pada sesi berjalan.
     *
     * Pencocokan hanya boleh menyentuh baris yang memang kandidat sesi ini,
     * jadi filternya memakai query yang sama dengan lembar kerjanya. Id yang
     * tidak lolos filter diabaikan diam-diam — itu berarti transaksi milik
     * akun lain, sudah diklaim sesi lain, atau di luar tanggal rekening koran.
     *
     * @param  array<int, int>  $transactionIds
     * @return int jumlah baris yang benar-benar berubah
     */
    public function mark(Reconciliation $reconciliation, array $transactionIds, bool $matched): int
    {
        abort_unless(
            $reconciliation->status->isEditable(),
            422,
            'Sesi rekonsiliasi yang sudah selesai tidak bisa diubah. Buka kembali dulu.',
        );

        if ($transactionIds === []) {
            return 0;
        }

        // Mencentang hanya berlaku untuk baris yang belum diklaim; melepas
        // hanya untuk baris yang memang milik sesi ini.
        $accountId = (int) $reconciliation->account_id;
        $from = $matched ? null : (int) $reconciliation->id;
        $to = $matched ? (int) $reconciliation->id : null;
        $changed = 0;

        foreach (self::SIDES as $side) {
            $changed += $this->candidateQuery($reconciliation)
                ->whereIn('id', $transactionIds)
                ->where($side['account'], $accountId)
                ->where($side['session'], $from)
                ->update([$side['session'] => $to]);
        }

        return $changed;
    }

    /**
     * Angka ringkasan sebuah sesi, dihitung dari baris lembar kerjanya.
     *
     * Baris sengaja diterima sebagai parameter, bukan di-query ulang: halaman
     * lembar kerja sudah memuatnya untuk tabel, jadi ringkasan tidak perlu
     * memicu query kedua atas data yang sama.
     *
     * @param  Collection<int, Transaction>  $rows
     * @return array{
     *     opening_balance: string,
     *     cleared_total: string,
     *     reconciled_balance: string,
     *     statement_balance: string,
     *     difference: string,
     *     matched_count: int,
     *     unmatched_count: int,
     *     is_balanced: bool
     * }
     */
    public function summarize(Reconciliation $reconciliation, Collection $rows): array
    {
        $accountId = (int) $reconciliation->account_id;
        $clearedCents = 0;
        $matched = 0;

        foreach ($rows as $row) {
            if ($row->reconciliationIdOn($accountId) !== (int) $reconciliation->id) {
                continue;
            }

            $clearedCents += $row->balanceDeltaFor($accountId);
            $matched++;
        }

        $clearedTotal = Money::fromCents($clearedCents);
        $difference = $reconciliation->differenceAgainst($clearedTotal);

        return [
            'opening_balance' => $reconciliation->opening_balance,
            'cleared_total' => $clearedTotal,
            'reconciled_balance' => $reconciliation->reconciledBalance($clearedTotal),
            'statement_balance' => $reconciliation->statement_balance,
            'difference' => $difference,
            'matched_count' => $matched,
            'unmatched_count' => $rows->count() - $matched,
            'is_balanced' => Money::toCents($difference) === 0,
        ];
    }

    /**
     * Tutup sesi.
     *
     * Sesi yang selesai HARUS punya selisih nol — itu yang membuat
     * `statement_balance`-nya sah dipakai sebagai saldo awal sesi berikutnya.
     * Kalau masih ada selisih, pemanggil wajib meminta transaksi penyesuaian
     * (`$createAdjustment`); kalau tidak, penutupan ditolak supaya user
     * memperbaiki transaksinya dulu.
     */
    public function complete(
        Reconciliation $reconciliation,
        bool $createAdjustment = false,
        ?int $adjustmentCategoryId = null,
        ?int $actorId = null,
    ): Reconciliation {
        abort_unless(
            $reconciliation->status->isEditable(),
            422,
            'Sesi rekonsiliasi ini sudah selesai.',
        );

        $difference = $reconciliation->differenceAgainst($this->clearedTotal($reconciliation));

        abort_if(
            Money::toCents($difference) !== 0 && ! $createAdjustment,
            422,
            'Masih ada selisih. Cocokkan sisa transaksinya, atau buat transaksi penyesuaian.',
        );

        return DB::transaction(function () use ($reconciliation, $difference, $adjustmentCategoryId, $actorId): Reconciliation {
            $clearedCents = Money::toCents(
                Money::subtract($reconciliation->statement_balance, $reconciliation->opening_balance),
            );

            if (Money::toCents($difference) !== 0) {
                $this->createAdjustment($reconciliation, $difference, $adjustmentCategoryId, $actorId);
            }

            // Setelah penyesuaian, total yang tercocokkan menurut definisi
            // sama dengan `statement_balance - opening_balance`: itulah arti
            // selisih nol. Dihitung dari dua angka yang sudah dibekukan,
            // bukan dijumlahkan ulang dari baris transaksi.
            $reconciliation->cleared_total = Money::fromCents($clearedCents);
            $reconciliation->difference = Money::fromCents(0);
            $reconciliation->status = ReconciliationStatus::Completed;
            $reconciliation->completed_at = now();
            $reconciliation->updated_by = $actorId;
            $reconciliation->save();

            $this->lockTransactions($reconciliation);

            return $reconciliation;
        });
    }

    /**
     * Buka kembali sesi yang sudah ditutup.
     *
     * Transaksi di dalamnya dilepas dari kunci (tetap tercentang, supaya user
     * tidak perlu mencocokkan ulang dari nol) dan transaksi penyesuaiannya
     * dihapus — kalau dibiarkan, membuat penyesuaian kedua di penutupan
     * berikutnya akan menghitung selisih yang sama dua kali.
     */
    public function reopen(Reconciliation $reconciliation, ?int $actorId = null): Reconciliation
    {
        abort_unless(
            $reconciliation->isCompleted(),
            422,
            'Hanya sesi yang sudah selesai yang bisa dibuka kembali.',
        );

        return DB::transaction(function () use ($reconciliation, $actorId): Reconciliation {
            $this->unlockTransactions($reconciliation);
            $this->removeAdjustment($reconciliation);

            $reconciliation->status = ReconciliationStatus::InProgress;
            $reconciliation->cleared_total = null;
            $reconciliation->difference = null;
            $reconciliation->completed_at = null;
            $reconciliation->updated_by = $actorId;
            $reconciliation->save();

            return $reconciliation;
        });
    }

    /**
     * Transfer yang seharusnya bisa dicentang di sesi ini tetapi dulu
     * tersembunyi karena sudah diklaim sesi akun pasangannya.
     *
     * @return Collection<int, Transaction>
     */
    public function missedTransfers(Reconciliation $reconciliation): Collection
    {
        return $this->candidateQuery($reconciliation)
            ->claimedOnAccount((int) $reconciliation->account_id, null)
            ->whereNotNull('transfer_to_account_id')
            // Transfer yang dicatat setelah sesi ditutup tidak pernah terlewat.
            ->where('created_at', '<=', $reconciliation->completed_at)
            ->where(fn (Builder $query) => $query
                ->whereNotNull('reconciled_at')
                ->orWhereNotNull('transfer_reconciled_at'))
            ->get();
    }

    /**
     * @param  Collection<int, Transaction>  $missed
     */
    public function explainsAdjustment(Reconciliation $reconciliation, Collection $missed): bool
    {
        $accountId = (int) $reconciliation->account_id;
        $adjustment = $reconciliation->adjustmentTransaction;

        return $adjustment !== null
            && $missed->sum(fn (Transaction $row): int => $row->balanceDeltaFor($accountId))
                === $adjustment->balanceDeltaFor($accountId);
    }

    /**
     * Tutup ulang sesi dengan transfer yang terlewat, tanpa penyesuaiannya.
     *
     * Saldo menurut bank tidak berubah, jadi sesi-sesi setelahnya tetap sah.
     *
     * @param  Collection<int, Transaction>  $missed
     */
    public function replaceAdjustmentWithTransfers(Reconciliation $reconciliation, Collection $missed): void
    {
        DB::transaction(function () use ($reconciliation, $missed): void {
            $completedAt = $reconciliation->completed_at;
            $actorId = $reconciliation->updated_by;

            $this->reopen($reconciliation, $actorId);
            $this->mark($reconciliation, $missed->modelKeys(), true);
            // Menolak dengan sendirinya kalau masih ada selisih.
            $this->complete($reconciliation, actorId: $actorId);

            $reconciliation->completed_at = $completedAt;
            $reconciliation->save();
        });
    }

    /**
     * Batalkan sesi yang masih berjalan.
     *
     * Transaksinya dilepas dulu supaya tidak ada baris yang menunjuk sesi yang
     * sudah tidak ada. Saldo tidak tersentuh sama sekali: sesi berjalan memang
     * belum pernah membuat transaksi apa pun.
     */
    public function discard(Reconciliation $reconciliation): void
    {
        abort_unless(
            $reconciliation->status->isEditable(),
            422,
            'Sesi yang sudah selesai tidak bisa dibatalkan. Buka kembali dulu.',
        );

        DB::transaction(function () use ($reconciliation): void {
            $this->updateLines($reconciliation, 'session', null);

            $reconciliation->delete();
        });
    }

    /**
     * Tanggal rekening koran terakhir yang sudah direkonsiliasi, per akun.
     *
     * Satu query agregat untuk seluruh daftar akun, supaya halaman Akun dan
     * halaman Rekonsiliasi tidak memicu satu query per kartu.
     *
     * @param  array<int, int>  $accountIds
     * @return array<int, string> peta `account_id => tanggal (Y-m-d)`
     */
    public function lastReconciledDates(array $accountIds): array
    {
        if ($accountIds === []) {
            return [];
        }

        return Reconciliation::query()
            ->completed()
            ->whereIn('account_id', $accountIds)
            ->selectRaw('account_id, MAX(statement_date) as last_date')
            ->groupBy('account_id')
            ->pluck('last_date', 'account_id')
            ->map(fn (mixed $date): string => CarbonImmutable::parse((string) $date)->toDateString())
            ->all();
    }

    /**
     * Id sesi yang masih berjalan, per akun — dipakai tombol "Lanjutkan".
     *
     * @param  array<int, int>  $accountIds
     * @return array<int, int> peta `account_id => reconciliation_id`
     */
    public function inProgressIds(array $accountIds): array
    {
        if ($accountIds === []) {
            return [];
        }

        return Reconciliation::query()
            ->inProgress()
            ->whereIn('account_id', $accountIds)
            ->pluck('id', 'account_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    /**
     * Jumlah transaksi posted yang belum pernah direkonsiliasi, per akun.
     *
     * Dua query karena sebuah transfer "menyentuh" dua akun lewat dua kolom
     * berbeda; `involvingAccount()` tidak bisa dipakai di sini karena
     * hasilnya harus dikelompokkan per akun, bukan disaring ke satu akun.
     *
     * @param  array<int, int>  $accountIds
     * @return array<int, int> peta `account_id => jumlah`
     */
    public function unreconciledCounts(array $accountIds): array
    {
        if ($accountIds === []) {
            return [];
        }

        $counts = [];

        foreach (self::SIDES as $side) {
            $column = $side['account'];
            $rows = Transaction::query()
                ->posted()
                ->whereNull($side['locked_at'])
                ->whereIn($column, $accountIds)
                ->selectRaw("{$column} as account_id, COUNT(*) as total")
                ->groupBy($column)
                ->pluck('total', 'account_id');

            foreach ($rows as $accountId => $total) {
                $counts[(int) $accountId] = ($counts[(int) $accountId] ?? 0) + (int) $total;
            }
        }

        return $counts;
    }

    /*
     |--------------------------------------------------------------------------
     | Internal
     |--------------------------------------------------------------------------
     */

    /**
     * Saldo awal sesi: saldo akhir rekening koran yang terakhir disepakati.
     *
     * Urutannya memakai `statement_date` lalu `id` supaya dua sesi dengan
     * tanggal yang sama (koreksi sesi lama) tetap punya pemenang yang pasti:
     * yang dibuat belakangan.
     */
    private function openingBalanceFor(Account $account): string
    {
        $previous = Reconciliation::query()
            ->forAccount((int) $account->id)
            ->completed()
            ->orderByDesc('statement_date')
            ->orderByDesc('id')
            ->first();

        if ($previous === null) {
            return $account->initial_balance;
        }

        return $previous->statement_balance;
    }

    /**
     * Total dampak transaksi yang sudah tercentang di sebuah sesi.
     *
     * Dihitung di PHP lewat {@see Transaction::balanceDeltaFor()}, bukan
     * `SUM(amount)` di SQL, supaya aturan tanda per tipe transaksi (termasuk
     * transfer yang arahnya tergantung akun mana yang sedang dicocokkan)
     * tetap punya satu sumber kebenaran. Jumlah barisnya sebatas satu lembar
     * rekening koran, jadi tidak ada agregat berat di sini.
     */
    private function clearedTotal(Reconciliation $reconciliation): string
    {
        $accountId = (int) $reconciliation->account_id;
        $cents = 0;

        $rows = $this->transactionsOf($reconciliation)
            ->get(['id', 'type', 'amount', 'status', 'account_id', 'transfer_to_account_id']);

        foreach ($rows as $row) {
            $cents += $row->balanceDeltaFor($accountId);
        }

        return Money::fromCents($cents);
    }

    /**
     * Query kandidat lembar kerja — lihat {@see worksheet()}.
     *
     * @return Builder<Transaction>
     */
    private function candidateQuery(Reconciliation $reconciliation): Builder
    {
        return Transaction::query()
            ->where('workspace_id', $reconciliation->workspace_id)
            ->posted()
            ->involvingAccount((int) $reconciliation->account_id)
            ->where('occurred_at', '<=', $reconciliation->statement_date->endOfDay())
            ->where(fn (Builder $query) => $query
                ->claimedOnAccount((int) $reconciliation->account_id, null)
                ->orWhere(fn (Builder $query) => $query
                    ->claimedOnAccount((int) $reconciliation->account_id, (int) $reconciliation->id)));
    }

    /**
     * Transaksi yang tercentang di sebuah sesi.
     *
     * @return Builder<Transaction>
     */
    private function transactionsOf(Reconciliation $reconciliation): Builder
    {
        return Transaction::query()
            ->where('workspace_id', $reconciliation->workspace_id)
            ->claimedOnAccount((int) $reconciliation->account_id, (int) $reconciliation->id);
    }

    /**
     * Tulis satu penanda pada semua baris sesi ini, di sisi akunnya saja.
     *
     * @param  'session'|'locked_at'  $marker
     */
    private function updateLines(Reconciliation $reconciliation, string $marker, mixed $value): void
    {
        foreach (self::SIDES as $side) {
            Transaction::query()
                ->where('workspace_id', $reconciliation->workspace_id)
                ->where($side['account'], $reconciliation->account_id)
                ->where($side['session'], $reconciliation->id)
                ->update([$side[$marker] => $value]);
        }
    }

    private function lockTransactions(Reconciliation $reconciliation): void
    {
        $this->updateLines($reconciliation, 'locked_at', now());
    }

    private function unlockTransactions(Reconciliation $reconciliation): void
    {
        $this->updateLines($reconciliation, 'locked_at', null);
    }

    /**
     * Buat transaksi penyesuaian sebesar selisih, lalu masukkan ke sesi ini.
     *
     * Selisih positif berarti bank mencatat lebih banyak uang daripada
     * aplikasi, jadi penyesuaiannya `income`; negatif sebaliknya. `amount`
     * selalu magnitude positif — arahnya datang dari tipe, sesuai aturan
     * {@see TransactionType}.
     */
    private function createAdjustment(
        Reconciliation $reconciliation,
        string $difference,
        ?int $categoryId,
        ?int $actorId,
    ): Transaction {
        $cents = Money::toCents($difference);
        $type = $cents > 0 ? TransactionType::Income : TransactionType::Expense;

        $adjustment = $this->transactions->create([
            'account_id' => $reconciliation->account_id,
            'transfer_to_account_id' => null,
            'category_id' => $this->resolveAdjustmentCategory(
                (int) $reconciliation->workspace_id,
                $categoryId,
            )->id,
            'type' => $type,
            'amount' => Money::fromCents(abs($cents)),
            'note' => __('Penyesuaian rekonsiliasi :date', [
                'date' => $reconciliation->statement_date->toDateString(),
            ]),
            'occurred_at' => $reconciliation->statement_date->endOfDay(),
        ], $actorId);

        // Penyesuaian adalah bagian dari sesi ini: ikut tercentang supaya
        // selisihnya benar-benar tertutup, dan ikut terkunci oleh
        // `lockTransactions()` beberapa baris setelah ini.
        $adjustment->reconciliation_id = $reconciliation->id;
        $adjustment->save();

        $reconciliation->adjustment_transaction_id = $adjustment->id;

        return $adjustment;
    }

    /**
     * Hapus transaksi penyesuaian milik sebuah sesi, kalau ada.
     *
     * Tautan dan kuncinya dilepas lebih dulu: `TransactionManager::delete()`
     * menolak transaksi yang masih terkunci rekonsiliasi, dan penolakan itu
     * memang sengaja — hanya jalur ini yang boleh melewatinya.
     */
    private function removeAdjustment(Reconciliation $reconciliation): void
    {
        $adjustment = $reconciliation->adjustmentTransaction;

        $reconciliation->adjustment_transaction_id = null;

        if ($adjustment === null) {
            return;
        }

        $adjustment->reconciliation_id = null;
        $adjustment->reconciled_at = null;
        $adjustment->save();

        $this->transactions->delete($adjustment);
    }

    /**
     * Kategori untuk baris penyesuaian: pilihan user kalau ada, selain itu
     * kategori otomatis {@see ADJUSTMENT_CATEGORY_NAME}.
     *
     * Kategori pilihan diverifikasi ulang di sini (bukan hanya di FormRequest)
     * supaya service ini tetap aman dipanggil dari jalur lain; kategori asing
     * diabaikan dan jatuh ke kategori otomatis.
     */
    private function resolveAdjustmentCategory(int $workspaceId, ?int $categoryId): Category
    {
        if ($categoryId !== null) {
            /** @var Category|null $chosen */
            $chosen = Category::allWorkspaces()
                ->where('workspace_id', $workspaceId)
                ->whereKey($categoryId)
                ->first();

            if ($chosen !== null) {
                return $chosen;
            }
        }

        /** @var Category|null $category */
        $category = Category::allWorkspaces()
            ->where('workspace_id', $workspaceId)
            ->whereNull('parent_id')
            ->where('name', self::ADJUSTMENT_CATEGORY_NAME)
            ->lockForUpdate()
            ->first();

        if ($category !== null) {
            return $category;
        }

        $category = new Category([
            'name' => self::ADJUSTMENT_CATEGORY_NAME,
            'icon' => CategoryIcon::Other,
            'color' => self::ADJUSTMENT_CATEGORY_COLOR,
        ]);
        $category->workspace_id = $workspaceId;
        $category->save();

        return $category;
    }
}
