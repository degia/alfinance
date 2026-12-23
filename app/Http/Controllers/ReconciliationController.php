<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\AuthorizesWorkspaceData;
use App\Http\Requests\ReconciliationCompletionRequest;
use App\Http\Requests\ReconciliationLineRequest;
use App\Http\Requests\ReconciliationRequest;
use App\Models\Account;
use App\Models\Category;
use App\Models\Reconciliation;
use App\Models\Transaction;
use App\Services\Reconciliation\ReconciliationService;
use App\Support\Money;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ReconciliationController extends Controller
{
    use AuthorizesWorkspaceData;

    public function __construct(
        private readonly ReconciliationService $reconciliations,
    ) {}

    /**
     * Ringkasan status rekonsiliasi per akun + riwayat sesi.
     *
     * Tiga query agregat kecil (tanggal terakhir, sesi berjalan, jumlah
     * transaksi belum dicocokkan) menggantikan satu query per kartu akun.
     * Semuanya bersandar pada index `(workspace_id, reconciled_at)` dan
     * `(workspace_id, status)` yang dibuat bersama fitur ini.
     */
    public function index(): Response
    {
        $this->authorizeViewData();

        $accounts = Account::query()
            ->active()
            ->orderBy('name')
            ->get(['id', 'name', 'type', 'cached_balance', 'initial_balance']);

        $accountIds = $accounts->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();

        $lastDates = $this->reconciliations->lastReconciledDates($accountIds);
        $inProgress = $this->reconciliations->inProgressIds($accountIds);
        $pendingCounts = $this->reconciliations->unreconciledCounts($accountIds);

        $history = Reconciliation::query()
            ->with(['account:id,workspace_id,name,type'])
            ->orderByDesc('statement_date')
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        return Inertia::render('reconciliations/Index', [
            'accounts' => $accounts
                ->map(fn (Account $account): array => [
                    'id' => (int) $account->id,
                    'name' => $account->name,
                    'type' => $account->type->value,
                    'type_label' => $account->type->label(),
                    'type_icon' => $account->type->icon(),
                    'cached_balance' => $account->cached_balance,
                    'last_reconciled_at' => $lastDates[(int) $account->id] ?? null,
                    'in_progress_id' => $inProgress[(int) $account->id] ?? null,
                    'unreconciled_count' => $pendingCounts[(int) $account->id] ?? 0,
                ])
                ->values()
                ->all(),
            'history' => $history
                ->map(fn (Reconciliation $reconciliation): array => $this->present($reconciliation))
                ->values()
                ->all(),
        ]);
    }

    public function store(ReconciliationRequest $request): RedirectResponse
    {
        $this->authorizeEditData();

        /** @var Account $account */
        $account = Account::query()->findOrFail($request->accountId());

        $reconciliation = $this->reconciliations->start(
            $account,
            $request->statementDate(),
            $request->statementBalance(),
            $request->notes(),
            $request->user()?->id,
        );

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => __('Sesi rekonsiliasi :name dimulai.', ['name' => $account->name]),
        ]);

        return to_route('reconciliations.show', $reconciliation);
    }

    /**
     * Lembar kerja: daftar transaksi yang bisa dicentang + ringkasan selisih.
     *
     * Baris dimuat sekali lalu dipakai dua kali (tabel dan ringkasan), jadi
     * tidak ada query kedua untuk data yang sama.
     */
    public function show(Reconciliation $reconciliation): Response
    {
        $this->authorizeViewData();

        $reconciliation->load(['account:id,workspace_id,name,type', 'adjustmentTransaction:id,workspace_id,type,amount,occurred_at']);

        $rows = $this->reconciliations->worksheet($reconciliation);

        return Inertia::render('reconciliations/Show', [
            'reconciliation' => $this->present($reconciliation),
            'summary' => $this->reconciliations->summarize($reconciliation, $rows),
            'rows' => $this->presentRows($reconciliation, $rows),
            'categories' => $this->categoryOptions(),
        ]);
    }

    /**
     * Centang / lepas transaksi. Saldo tidak tersentuh di sini — mencocokkan
     * hanya menandai, tidak memindahkan uang.
     */
    public function mark(ReconciliationLineRequest $request, Reconciliation $reconciliation): RedirectResponse
    {
        $this->authorizeEditData();

        $changed = $this->reconciliations->mark(
            $reconciliation,
            $request->transactionIds(),
            $request->matched(),
        );

        if ($changed > 0) {
            Inertia::flash('toast', [
                'type' => 'success',
                'message' => $request->matched()
                    ? __(':count transaksi ditandai cocok.', ['count' => $changed])
                    : __(':count transaksi dilepas dari sesi ini.', ['count' => $changed]),
            ]);
        }

        return to_route('reconciliations.show', $reconciliation);
    }

    public function complete(ReconciliationCompletionRequest $request, Reconciliation $reconciliation): RedirectResponse
    {
        $this->authorizeEditData();

        $this->reconciliations->complete(
            $reconciliation,
            $request->createAdjustment(),
            $request->adjustmentCategoryId(),
            $request->user()?->id,
        );

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => __('Rekonsiliasi selesai. Saldo akun sudah cocok dengan rekening koran.'),
        ]);

        return to_route('reconciliations.show', $reconciliation);
    }

    /**
     * Buka kembali sesi yang sudah ditutup: kuncinya dilepas dan transaksi
     * penyesuaiannya ditarik ulang supaya saldo kembali seperti sebelumnya.
     */
    public function reopen(Request $request, Reconciliation $reconciliation): RedirectResponse
    {
        $this->authorizeEditData();

        $this->reconciliations->reopen($reconciliation, $request->user()?->id);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => __('Sesi rekonsiliasi dibuka kembali.'),
        ]);

        return to_route('reconciliations.show', $reconciliation);
    }

    public function destroy(Reconciliation $reconciliation): RedirectResponse
    {
        $this->authorizeEditData();

        $this->reconciliations->discard($reconciliation);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => __('Sesi rekonsiliasi dibatalkan.'),
        ]);

        return to_route('reconciliations.index');
    }

    /*
     |--------------------------------------------------------------------------
     | Payload Inertia
     |--------------------------------------------------------------------------
     */

    /**
     * Nilai uang dikirim sebagai string desimal agar presisi DECIMAL(15,2)
     * tidak hilang di sisi JavaScript.
     *
     * @return array<string, mixed>
     */
    private function present(Reconciliation $reconciliation): array
    {
        return [
            'id' => (int) $reconciliation->id,
            'status' => $reconciliation->status->value,
            'status_label' => $reconciliation->status->label(),
            'is_completed' => $reconciliation->isCompleted(),
            'statement_date' => $reconciliation->statement_date->toDateString(),
            'opening_balance' => $reconciliation->opening_balance,
            'statement_balance' => $reconciliation->statement_balance,
            'cleared_total' => $reconciliation->cleared_total,
            'difference' => $reconciliation->difference,
            'notes' => $reconciliation->notes,
            'completed_at' => $reconciliation->completed_at?->toDateString(),
            'account' => [
                'id' => (int) $reconciliation->account_id,
                'name' => $reconciliation->account?->name,
                'type_icon' => $reconciliation->account?->type->icon(),
                'type_label' => $reconciliation->account?->type->label(),
            ],
            'adjustment' => $reconciliation->adjustmentTransaction === null ? null : [
                'id' => (int) $reconciliation->adjustmentTransaction->id,
                'type' => $reconciliation->adjustmentTransaction->type->value,
                'amount' => $reconciliation->adjustmentTransaction->amount,
            ],
        ];
    }

    /**
     * Baris lembar kerja.
     *
     * `signed_amount` dihitung dari sudut pandang akun yang sedang
     * direkonsiliasi — sebuah transfer bisa berarti uang masuk di satu akun
     * dan uang keluar di akun lain, dan kolom nominal harus mengikuti itu.
     *
     * @param  Collection<int, Transaction>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function presentRows(Reconciliation $reconciliation, Collection $rows): array
    {
        $accountId = (int) $reconciliation->account_id;

        return $rows
            ->map(fn (Transaction $row): array => [
                'id' => (int) $row->id,
                'type' => $row->type->value,
                'type_label' => $row->type->label(),
                'amount' => $row->amount,
                'signed_amount' => Money::fromCents($row->balanceDeltaFor($accountId)),
                'note' => $row->note,
                'occurred_at' => $row->occurred_at->toDateString(),
                'is_matched' => $row->reconciliationIdOn($accountId) === (int) $reconciliation->id,
                'is_transfer' => $row->isTransfer(),
                'counterparty' => $row->isTransfer()
                    ? ($row->account_id === $accountId
                        ? $row->transferToAccount?->name
                        : $row->account?->name)
                    : null,
                'category' => $row->category?->only(['id', 'name', 'color']),
                'is_adjustment' => (int) $row->id === (int) $reconciliation->adjustment_transaction_id,
            ])
            ->values()
            ->all();
    }

    /**
     * Kategori untuk select "kategori penyesuaian". Bentuknya sama dengan
     * `TransactionController::categoryOptions()` supaya komponen select bisa
     * dipakai ulang.
     *
     * @return array<int, array{id: int, name: string, color: string, parent_id: int|null}>
     */
    private function categoryOptions(): array
    {
        return Category::query()
            ->orderBy('name')
            ->get(['id', 'name', 'parent_id', 'color'])
            ->map(fn (Category $category): array => [
                'id' => (int) $category->id,
                'name' => $category->name,
                'color' => $category->color,
                'parent_id' => $category->parent_id === null ? null : (int) $category->parent_id,
            ])
            ->values()
            ->all();
    }
}
