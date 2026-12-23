<?php

namespace App\Http\Controllers;

use App\Events\AccountUpdated;
use App\Http\Controllers\Concerns\AuthorizesWorkspaceData;
use App\Http\Requests\AccountRequest;
use App\Models\Account;
use App\Services\Accounts\AccountImageStore;
use App\Services\Reconciliation\ReconciliationService;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

class AccountController extends Controller
{
    use AuthorizesWorkspaceData;

    public function __construct(
        private readonly ReconciliationService $reconciliations,
        private readonly AccountImageStore $images,
    ) {}

    /**
     * Halaman master akun. Arsip ditampilkan terpisah agar tidak memenuhi
     * daftar utama tapi tetap bisa dipulihkan.
     */
    public function index(Request $request): Response
    {
        $this->authorizeViewData();

        $includeArchived = $request->boolean('archived');

        $accounts = Account::query()
            ->when($includeArchived, fn ($query) => $query->archived(), fn ($query) => $query->active())
            ->orderBy('name')
            ->get();

        // Dua query agregat kecil untuk seluruh daftar, bukan satu per kartu:
        // kartu akun hanya perlu tahu kapan terakhir dicocokkan dan apakah
        // ada sesi yang masih bisa dilanjutkan.
        $accountIds = $accounts->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
        $lastReconciled = $this->reconciliations->lastReconciledDates($accountIds);
        $inProgress = $this->reconciliations->inProgressIds($accountIds);

        return Inertia::render('accounts/Index', [
            'accounts' => $accounts
                ->map(fn (Account $account): array => $this->present($account) + [
                    'last_reconciled_at' => $lastReconciled[(int) $account->id] ?? null,
                    'reconciliation_in_progress_id' => $inProgress[(int) $account->id] ?? null,
                ])
                ->values()
                ->all(),
            'filters' => [
                'archived' => $includeArchived,
            ],
            'totalBalance' => $this->sumBalance($accounts),
        ]);
    }

    public function store(AccountRequest $request): RedirectResponse
    {
        $this->authorizeEditData();

        $attributes = $request->accountAttributes();

        $account = new Account($attributes);
        $account->cached_balance = $attributes['initial_balance'];
        $account->save();
        $this->saveImages($request, $account);

        AccountUpdated::dispatch($account, 'created', $request->user()?->id);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => __('Akun :name berhasil ditambahkan.', ['name' => $account->name]),
        ]);

        return to_route('accounts.index');
    }

    public function update(AccountRequest $request, Account $account): RedirectResponse
    {
        $this->authorizeEditData();

        $attributes = $request->accountAttributes();

        // Saldo terkini hanya boleh berubah lewat transaksi (Fase 3). Jadi
        // koreksi `initial_balance` ikut menggeser `cached_balance` sebesar
        // selisihnya, bukan menimpa saldo yang sudah berjalan.
        if ($attributes['initial_balance'] !== $account->initial_balance) {
            $account->cached_balance = Money::add(
                $account->cached_balance,
                Money::subtract($attributes['initial_balance'], $account->initial_balance),
            );
        }
        $account->fill($attributes)->save();
        $this->saveImages($request, $account);

        AccountUpdated::dispatch($account, 'updated', $request->user()?->id);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => __('Akun :name berhasil diperbarui.', ['name' => $account->name]),
        ]);

        return to_route('accounts.index');
    }

    /**
     * Arsipkan akun (PRD.md §3.2). Akun tidak pernah dihapus supaya histori
     * transaksi tetap utuh.
     */
    public function archive(Request $request, Account $account): RedirectResponse
    {
        $this->authorizeEditData();

        $account->archive();

        AccountUpdated::dispatch($account, 'archived', $request->user()?->id);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => __('Akun :name diarsipkan.', ['name' => $account->name]),
        ]);

        return to_route('accounts.index');
    }

    public function restore(Request $request, Account $account): RedirectResponse
    {
        $this->authorizeEditData();

        $account->restore();

        AccountUpdated::dispatch($account, 'restored', $request->user()?->id);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => __('Akun :name dipulihkan.', ['name' => $account->name]),
        ]);

        return to_route('accounts.index');
    }

    private function saveImages(AccountRequest $request, Account $account): void
    {
        foreach ($request->imageChanges() as $kind => $file) {
            $this->images->replace($account, $kind, $file);
        }
    }

    /**
     * Bentuk payload untuk Inertia. Nilai uang dikirim sebagai string desimal
     * agar presisi DECIMAL(15,2) tidak hilang di sisi JavaScript.
     *
     * @return array<string, mixed>
     */
    private function present(Account $account): array
    {
        return [
            'id' => $account->id,
            'name' => $account->name,
            'type' => $account->type->value,
            'type_label' => $account->type->label(),
            'type_icon' => $account->type->icon(),
            'is_credit' => $account->isCredit(),
            'initial_balance' => $account->initial_balance,
            'cached_balance' => $account->cached_balance,
            'credit_limit' => $account->credit_limit,
            'available_credit' => $account->availableCredit(),
            'credit_usage_percent' => $account->creditUsagePercent(),
            'billing_day' => $account->billing_day,
            'due_day' => $account->due_day,
            'next_billing_date' => $account->nextBillingDate()?->toDateString(),
            'next_due_date' => $account->nextDueDate()?->toDateString(),
            'notes' => $account->notes,
            'card_design' => $account->card_design?->value,
            'card_color' => $account->card_color?->value,
            'logo_url' => $this->images->url($account, 'logo'),
            'background_url' => $this->images->url($account, 'background'),
            'archived_at' => $account->archived_at?->toDateString(),
            'is_archived' => $account->isArchived(),
        ];
    }

    /**
     * Total saldo seluruh akun aktif yang boleh dibelanjakan.
     *
     * Kartu kredit adalah kewajiban dan akun tabungan sengaja disisihkan, jadi
     * keduanya tidak ikut total: hanya tipe dengan `countsInTotalBalance()`
     * yang dihitung.
     *
     * Ini bukan agregat berat: jumlahnya kecil dan sudah dimuat di memori
     * pada request yang sama, jadi aman dihitung langsung. Agregat berat
     * (dashboard, report) tidak pernah dihitung on-the-fly — itu dibaca
     * lewat cache di Fase 5/6.
     *
     * @param  Collection<int, Account>  $accounts
     */
    private function sumBalance(Collection $accounts): string
    {
        $total = Money::fromCents(0);

        foreach ($accounts as $account) {
            if ($account->isArchived() || ! $account->type->countsInTotalBalance()) {
                continue;
            }

            $total = Money::add($total, $account->cached_balance);
        }

        return $total;
    }
}
