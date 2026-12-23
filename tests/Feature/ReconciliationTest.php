<?php

namespace Tests\Feature;

use App\Enums\ReconciliationStatus;
use App\Enums\TransactionType;
use App\Enums\WorkspaceRole;
use App\Models\Account;
use App\Models\Reconciliation;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Reconciliation\ReconciliationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReconciliationTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_are_redirected_to_login(): void
    {
        $this->get(route('reconciliations.index'))->assertRedirect(route('login'));
    }

    public function test_the_index_lists_accounts_with_their_reconciliation_status(): void
    {
        $user = $this->signedIn();
        $workspace = $user->workspaces()->sole();
        $account = Account::factory()->forWorkspace($workspace)->bank('BCA', '1000000.00')->create();

        Transaction::factory()->from($account)->expense('50000.00')->create();

        $this->get(route('reconciliations.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('reconciliations/Index')
                ->has('accounts', 1)
                ->where('accounts.0.name', 'BCA')
                ->where('accounts.0.last_reconciled_at', null)
                ->where('accounts.0.in_progress_id', null)
                ->where('accounts.0.unreconciled_count', 1)
                ->where('history', []));
    }

    public function test_starting_a_session_freezes_the_initial_balance_as_its_opening_balance(): void
    {
        $user = $this->signedIn();
        $workspace = $user->workspaces()->sole();
        $account = Account::factory()->forWorkspace($workspace)->bank('BCA', '1000000.00')->create();

        $this->post(route('reconciliations.store'), [
            'account_id' => $account->id,
            'statement_date' => now()->toDateString(),
            'statement_balance' => '1250000.00',
        ])->assertRedirect();

        $reconciliation = Reconciliation::allWorkspaces()->sole();

        $this->assertSame('1000000.00', $reconciliation->opening_balance);
        $this->assertSame('1250000.00', $reconciliation->statement_balance);
        $this->assertSame(ReconciliationStatus::InProgress, $reconciliation->status);
        $this->assertSame($user->id, $reconciliation->created_by);
    }

    public function test_an_account_can_only_have_one_running_session(): void
    {
        $user = $this->signedIn();
        $workspace = $user->workspaces()->sole();
        $account = Account::factory()->forWorkspace($workspace)->bank('BCA')->create();

        Reconciliation::factory()->forAccount($account)->create();

        $this->post(route('reconciliations.store'), [
            'account_id' => $account->id,
            'statement_date' => now()->toDateString(),
            'statement_balance' => '0',
        ])->assertStatus(422);

        $this->assertSame(1, Reconciliation::allWorkspaces()->count());
    }

    public function test_statement_dates_in_the_future_are_rejected(): void
    {
        $user = $this->signedIn();
        $workspace = $user->workspaces()->sole();
        $account = Account::factory()->forWorkspace($workspace)->bank('BCA')->create();

        $this->from(route('reconciliations.index'))
            ->post(route('reconciliations.store'), [
                'account_id' => $account->id,
                'statement_date' => now()->addDay()->toDateString(),
                'statement_balance' => '0',
            ])
            ->assertSessionHasErrors('statement_date');

        $this->assertSame(0, Reconciliation::allWorkspaces()->count());
    }

    public function test_the_worksheet_excludes_pending_rows_and_rows_after_the_statement_date(): void
    {
        $user = $this->signedIn();
        $workspace = $user->workspaces()->sole();
        $account = Account::factory()->forWorkspace($workspace)->bank('BCA', '1000000.00')->create();

        Transaction::factory()->from($account)->expense('50000.00')->on('2026-01-10')->create();
        // Pending belum menyentuh saldo, jadi tidak ada yang bisa dicocokkan.
        Transaction::factory()->from($account)->expense('70000.00')->on('2026-01-11')->pending()->create();
        // Sesudah tanggal rekening koran.
        Transaction::factory()->from($account)->expense('90000.00')->on('2026-02-05')->create();

        $reconciliation = Reconciliation::factory()
            ->forAccount($account)
            ->statement('2026-01-31', '950000.00')
            ->create();

        $this->get(route('reconciliations.show', $reconciliation))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('reconciliations/Show')
                ->has('rows', 1)
                ->where('rows.0.signed_amount', '-50000.00')
                ->where('rows.0.is_matched', false)
                ->where('summary.difference', '-50000.00'));
    }

    public function test_marking_rows_moves_the_difference_to_zero(): void
    {
        $user = $this->signedIn();
        $workspace = $user->workspaces()->sole();
        $account = Account::factory()->forWorkspace($workspace)->bank('BCA', '1000000.00')->create();

        $expense = Transaction::factory()->from($account)->expense('50000.00')->on('2026-01-10')->create();

        $reconciliation = Reconciliation::factory()
            ->forAccount($account)
            ->statement('2026-01-31', '950000.00')
            ->create();

        $this->post(route('reconciliations.mark', $reconciliation), [
            'transaction_ids' => [$expense->id],
            'matched' => true,
        ])->assertRedirect(route('reconciliations.show', $reconciliation));

        $this->assertSame($reconciliation->id, $expense->fresh()->reconciliation_id);
        // Mencentang tidak mengunci apa pun: kunci baru dipasang saat sesi ditutup.
        $this->assertNull($expense->fresh()->reconciled_at);

        $this->get(route('reconciliations.show', $reconciliation))
            ->assertInertia(fn ($page) => $page
                ->where('summary.cleared_total', '-50000.00')
                ->where('summary.reconciled_balance', '950000.00')
                ->where('summary.difference', '0.00')
                ->where('summary.is_balanced', true)
                ->where('summary.matched_count', 1));
    }

    public function test_a_transfer_is_signed_from_the_perspective_of_the_reconciled_account(): void
    {
        $user = $this->signedIn();
        $workspace = $user->workspaces()->sole();
        $source = Account::factory()->forWorkspace($workspace)->bank('BCA', '1000000.00')->create();
        $target = Account::factory()->forWorkspace($workspace)->cash('Dompet', '0.00')->create();

        Transaction::factory()->from($source)->transfer($target, '200000.00')->on('2026-01-10')->create();

        $onTarget = Reconciliation::factory()
            ->forAccount($target)
            ->statement('2026-01-31', '200000.00')
            ->create();

        // Akun tujuan menerima uang, jadi transfernya positif di sini walaupun
        // tipe transaksinya `transfer`.
        $this->get(route('reconciliations.show', $onTarget))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('rows.0.signed_amount', '200000.00'));
    }

    public function test_a_session_cannot_be_completed_while_a_difference_remains(): void
    {
        $user = $this->signedIn();
        $workspace = $user->workspaces()->sole();
        $account = Account::factory()->forWorkspace($workspace)->bank('BCA', '1000000.00')->create();

        $reconciliation = Reconciliation::factory()
            ->forAccount($account)
            ->statement('2026-01-31', '900000.00')
            ->create();

        $this->post(route('reconciliations.complete', $reconciliation))->assertStatus(422);

        $this->assertTrue($reconciliation->fresh()->isInProgress());
    }

    public function test_completing_a_balanced_session_locks_its_transactions(): void
    {
        $user = $this->signedIn();
        $workspace = $user->workspaces()->sole();
        $account = Account::factory()->forWorkspace($workspace)->bank('BCA', '1000000.00')->create();

        $expense = Transaction::factory()->from($account)->expense('50000.00')->on('2026-01-10')->create();

        $reconciliation = Reconciliation::factory()
            ->forAccount($account)
            ->statement('2026-01-31', '950000.00')
            ->create();

        $this->post(route('reconciliations.mark', $reconciliation), [
            'transaction_ids' => [$expense->id],
            'matched' => true,
        ]);

        $this->post(route('reconciliations.complete', $reconciliation))
            ->assertRedirect(route('reconciliations.show', $reconciliation));

        $reconciliation->refresh();

        $this->assertTrue($reconciliation->isCompleted());
        $this->assertSame('-50000.00', $reconciliation->cleared_total);
        $this->assertSame('0.00', $reconciliation->difference);
        $this->assertNotNull($reconciliation->completed_at);
        $this->assertNull($reconciliation->adjustment_transaction_id);
        $this->assertTrue($expense->fresh()->isReconciled());
    }

    public function test_the_adjustment_transaction_closes_the_remaining_difference(): void
    {
        $user = $this->signedIn();
        $workspace = $user->workspaces()->sole();
        $account = Account::factory()->forWorkspace($workspace)->bank('BCA', '1000000.00')->create();

        // Bank mencatat 1.020.000 padahal aplikasi mencatat 1.000.000: ada
        // pemasukan 20.000 yang belum pernah dicatat.
        $reconciliation = Reconciliation::factory()
            ->forAccount($account)
            ->statement('2026-01-31', '1020000.00')
            ->create();

        $this->post(route('reconciliations.complete', $reconciliation), [
            'create_adjustment' => true,
        ])->assertRedirect(route('reconciliations.show', $reconciliation));

        $reconciliation->refresh();
        $adjustment = $this->findTransaction($reconciliation->adjustment_transaction_id);

        $this->assertNotNull($adjustment);
        $this->assertSame(TransactionType::Income, $adjustment->type);
        $this->assertSame('20000.00', $adjustment->amount);
        // Saldo akun kini persis sama dengan saldo menurut bank.
        $this->assertSame('1020000.00', $account->fresh()->cached_balance);
        $this->assertSame('0.00', $reconciliation->difference);
        $this->assertSame('20000.00', $reconciliation->cleared_total);
        // Penyesuaian ikut terkunci bersama sesinya.
        $this->assertTrue($this->findTransaction($adjustment->id)->isReconciled());
    }

    public function test_a_negative_difference_is_closed_with_an_expense(): void
    {
        $user = $this->signedIn();
        $workspace = $user->workspaces()->sole();
        $account = Account::factory()->forWorkspace($workspace)->bank('BCA', '1000000.00')->create();

        $reconciliation = Reconciliation::factory()
            ->forAccount($account)
            ->statement('2026-01-31', '985000.00')
            ->create();

        $this->post(route('reconciliations.complete', $reconciliation), ['create_adjustment' => true]);

        $adjustment = $this->findTransaction($reconciliation->fresh()->adjustment_transaction_id);

        $this->assertNotNull($adjustment);
        $this->assertSame(TransactionType::Expense, $adjustment->type);
        $this->assertSame('15000.00', $adjustment->amount);
        $this->assertSame('985000.00', $account->fresh()->cached_balance);
    }

    public function test_reconciled_transactions_cannot_be_edited_or_deleted(): void
    {
        $user = $this->signedIn();
        $workspace = $user->workspaces()->sole();
        $account = Account::factory()->forWorkspace($workspace)->bank('BCA', '1000000.00')->create();

        $expense = Transaction::factory()->from($account)->expense('50000.00')->on('2026-01-10')->create();

        $this->completeSessionFor($account, '2026-01-31', '950000.00', [$expense->id]);

        $this->put(route('transactions.update', $expense), [
            'account_id' => $account->id,
            'type' => TransactionType::Expense->value,
            'amount' => '999999.00',
            'occurred_at' => '2026-01-10',
        ])->assertStatus(422);

        $this->delete(route('transactions.destroy', $expense))->assertStatus(422);

        $this->assertSame('50000.00', $expense->fresh()->amount);
    }

    public function test_reopening_removes_the_adjustment_and_restores_the_balance(): void
    {
        $user = $this->signedIn();
        $workspace = $user->workspaces()->sole();
        $account = Account::factory()->forWorkspace($workspace)->bank('BCA', '1000000.00')->create();

        $reconciliation = Reconciliation::factory()
            ->forAccount($account)
            ->statement('2026-01-31', '1020000.00')
            ->create();

        $this->post(route('reconciliations.complete', $reconciliation), ['create_adjustment' => true]);

        $adjustmentId = $reconciliation->fresh()->adjustment_transaction_id;
        $this->assertNotNull($adjustmentId);

        $this->post(route('reconciliations.reopen', $reconciliation))
            ->assertRedirect(route('reconciliations.show', $reconciliation));

        $reconciliation->refresh();

        $this->assertTrue($reconciliation->isInProgress());
        $this->assertNull($reconciliation->adjustment_transaction_id);
        $this->assertNull($reconciliation->cleared_total);
        $this->assertNull($reconciliation->completed_at);
        // Penyesuaiannya benar-benar hilang dan saldo kembali seperti semula.
        $this->assertNull(Transaction::allWorkspaces()->find($adjustmentId));
        $this->assertSame('1000000.00', $account->fresh()->cached_balance);
    }

    public function test_reopening_unlocks_the_transactions_but_keeps_them_ticked(): void
    {
        $user = $this->signedIn();
        $workspace = $user->workspaces()->sole();
        $account = Account::factory()->forWorkspace($workspace)->bank('BCA', '1000000.00')->create();

        $expense = Transaction::factory()->from($account)->expense('50000.00')->on('2026-01-10')->create();

        $reconciliation = $this->completeSessionFor($account, '2026-01-31', '950000.00', [$expense->id]);

        $this->post(route('reconciliations.reopen', $reconciliation));

        $expense->refresh();

        $this->assertFalse($expense->isReconciled());
        $this->assertSame($reconciliation->id, $expense->reconciliation_id);
    }

    public function test_the_next_session_starts_from_the_previous_statement_balance(): void
    {
        $user = $this->signedIn();
        $workspace = $user->workspaces()->sole();
        $account = Account::factory()->forWorkspace($workspace)->bank('BCA', '1000000.00')->create();

        $expense = Transaction::factory()->from($account)->expense('50000.00')->on('2026-01-10')->create();

        $this->completeSessionFor($account, '2026-01-31', '950000.00', [$expense->id]);

        $this->post(route('reconciliations.store'), [
            'account_id' => $account->id,
            'statement_date' => '2026-02-28',
            'statement_balance' => '900000.00',
        ])->assertRedirect();

        $second = Reconciliation::allWorkspaces()->inProgress()->sole();

        $this->assertSame('950000.00', $second->opening_balance);
    }

    public function test_discarding_a_running_session_releases_its_transactions(): void
    {
        $user = $this->signedIn();
        $workspace = $user->workspaces()->sole();
        $account = Account::factory()->forWorkspace($workspace)->bank('BCA', '1000000.00')->create();

        $expense = Transaction::factory()->from($account)->expense('50000.00')->on('2026-01-10')->create();

        $reconciliation = Reconciliation::factory()
            ->forAccount($account)
            ->statement('2026-01-31', '950000.00')
            ->create();

        $this->post(route('reconciliations.mark', $reconciliation), [
            'transaction_ids' => [$expense->id],
            'matched' => true,
        ]);

        $this->delete(route('reconciliations.destroy', $reconciliation))
            ->assertRedirect(route('reconciliations.index'));

        $this->assertSame(0, Reconciliation::allWorkspaces()->count());
        $this->assertNull($expense->fresh()->reconciliation_id);
        // Sesi berjalan tidak pernah menyentuh saldo.
        $this->assertSame('1000000.00', $account->fresh()->cached_balance);
    }

    public function test_a_completed_session_cannot_be_marked_or_discarded(): void
    {
        $user = $this->signedIn();
        $workspace = $user->workspaces()->sole();
        $account = Account::factory()->forWorkspace($workspace)->bank('BCA', '1000000.00')->create();

        $expense = Transaction::factory()->from($account)->expense('50000.00')->on('2026-01-10')->create();

        $reconciliation = $this->completeSessionFor($account, '2026-01-31', '950000.00', [$expense->id]);

        $this->post(route('reconciliations.mark', $reconciliation), [
            'transaction_ids' => [$expense->id],
            'matched' => false,
        ])->assertStatus(422);

        $this->delete(route('reconciliations.destroy', $reconciliation))->assertStatus(422);

        $this->assertTrue($reconciliation->fresh()->isCompleted());
    }

    public function test_a_transaction_claimed_by_one_session_is_invisible_to_another(): void
    {
        $user = $this->signedIn();
        $workspace = $user->workspaces()->sole();
        $bca = Account::factory()->forWorkspace($workspace)->bank('BCA', '1000000.00')->create();
        $cash = Account::factory()->forWorkspace($workspace)->cash('Dompet', '0.00')->create();

        $expense = Transaction::factory()->from($bca)->expense('50000.00')->on('2026-01-10')->create();

        $first = Reconciliation::factory()->forAccount($bca)->statement('2026-01-31', '950000.00')->create();
        $second = Reconciliation::factory()->forAccount($cash)->statement('2026-01-31', '0.00')->create();

        $this->post(route('reconciliations.mark', $first), [
            'transaction_ids' => [$expense->id],
            'matched' => true,
        ]);

        // Id yang tidak layak diabaikan diam-diam, bukan dipindah paksa.
        $this->post(route('reconciliations.mark', $second), [
            'transaction_ids' => [$expense->id],
            'matched' => true,
        ])->assertRedirect();

        $this->assertSame($first->id, $expense->fresh()->reconciliation_id);
    }

    public function test_transactions_can_be_filtered_by_reconciliation_status(): void
    {
        $user = $this->signedIn();
        $workspace = $user->workspaces()->sole();
        $account = Account::factory()->forWorkspace($workspace)->bank('BCA', '1000000.00')->create();

        $locked = Transaction::factory()->from($account)->expense('50000.00', 'Sudah cocok')->on('2026-01-10')->create();
        Transaction::factory()->from($account)->expense('20000.00', 'Belum cocok')->on('2026-02-10')->create();

        $this->completeSessionFor($account, '2026-01-31', '950000.00', [$locked->id]);

        $this->get(route('transactions.index', ['reconciled' => '1']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('transactions', 1)
                ->where('transactions.0.note', 'Sudah cocok')
                ->where('transactions.0.is_reconciled', true));

        $this->get(route('transactions.index', ['reconciled' => '0']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('transactions', 1)
                ->where('transactions.0.note', 'Belum cocok')
                ->where('transactions.0.is_reconciled', false));
    }

    public function test_the_accounts_page_shows_the_last_reconciliation_date(): void
    {
        $user = $this->signedIn();
        $workspace = $user->workspaces()->sole();
        $account = Account::factory()->forWorkspace($workspace)->bank('BCA', '1000000.00')->create();

        $expense = Transaction::factory()->from($account)->expense('50000.00')->on('2026-01-10')->create();

        $this->completeSessionFor($account, '2026-01-31', '950000.00', [$expense->id]);

        $this->get(route('accounts.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('accounts.0.last_reconciled_at', '2026-01-31')
                ->where('accounts.0.reconciliation_in_progress_id', null));
    }

    public function test_viewers_can_read_but_not_write_reconciliations(): void
    {
        $owner = User::factory()->create();
        $workspace = Workspace::factory()->create(['owner_id' => $owner->id]);
        $workspace->addUser($owner, WorkspaceRole::Owner);

        $viewer = User::factory()->create();
        $workspace->addUser($viewer, WorkspaceRole::Viewer);

        $account = Account::factory()->forWorkspace($workspace)->bank('BCA', '1000000.00')->create();
        $reconciliation = Reconciliation::factory()->forAccount($account)->statement('2026-01-31', '1000000.00')->create();

        $this->actingAs($viewer)
            ->withSession(['workspace_id' => $workspace->id])
            ->get(route('reconciliations.index'))
            ->assertOk();

        $this->get(route('reconciliations.show', $reconciliation))->assertOk();

        $this->post(route('reconciliations.store'), [
            'account_id' => $account->id,
            'statement_date' => '2026-02-28',
            'statement_balance' => '0',
        ])->assertForbidden();

        $this->post(route('reconciliations.complete', $reconciliation))->assertForbidden();
        $this->delete(route('reconciliations.destroy', $reconciliation))->assertForbidden();
    }

    public function test_reconciliations_from_another_workspace_are_not_reachable(): void
    {
        $this->signedIn();

        $foreignWorkspace = Workspace::factory()->create();
        $foreignAccount = Account::factory()->forWorkspace($foreignWorkspace)->bank('Bank Orang')->create();
        $foreign = Reconciliation::factory()->forAccount($foreignAccount)->create();

        $this->get(route('reconciliations.show', $foreign))->assertNotFound();
        $this->post(route('reconciliations.complete', $foreign))->assertNotFound();
        $this->delete(route('reconciliations.destroy', $foreign))->assertNotFound();
    }

    public function test_reconciliations_require_an_active_workspace(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('reconciliations.index'))
            ->assertRedirect(route('workspaces.index'));
    }

    /**
     * Di luar siklus request tidak ada workspace aktif, jadi global scope
     * `WorkspaceScope` sengaja mengembalikan nol baris (fail-closed). Assertion
     * yang membaca transaksi langsung dari DB harus memakai `allWorkspaces()`.
     */
    public function test_a_transfer_is_reconciled_separately_on_both_accounts(): void
    {
        $user = $this->signedIn();
        $workspace = $user->workspaces()->sole();
        $source = Account::factory()->forWorkspace($workspace)->bank('Danamon', '1000000.00')->create();
        $target = Account::factory()->forWorkspace($workspace)->bank('BCA', '0.00')->create();
        $transfer = Transaction::factory()->from($source)->transfer($target, '200000.00')->on('2026-01-10')->create();

        $onSource = $this->completeSessionFor($source, '2026-01-31', '800000.00', [$transfer->id]);
        $this->assertTrue($onSource->isCompleted());

        // Masih terhitung dan tetap ditawarkan di akun tujuannya.
        $this->get(route('reconciliations.index'))
            ->assertInertia(fn ($page) => $page
                ->where('accounts.0.name', 'BCA')
                ->where('accounts.0.unreconciled_count', 1)
                ->where('accounts.1.unreconciled_count', 0));

        $onTarget = $this->completeSessionFor($target, '2026-01-31', '200000.00', [$transfer->id]);
        $this->assertTrue($onTarget->isCompleted());
        $this->assertNull($onTarget->adjustment_transaction_id);
        $this->get(route('reconciliations.show', $onTarget))
            ->assertInertia(fn ($page) => $page->has('rows', 1)->where('rows.0.is_matched', true));

        $transfer->refresh();
        $this->assertSame($onSource->id, $transfer->reconciliation_id);
        $this->assertSame($onTarget->id, $transfer->transfer_reconciliation_id);

        // Membuka satu sesi tidak melepas sisi satunya, jadi tetap terkunci.
        $this->post(route('reconciliations.reopen', $onSource));
        $transfer->refresh();
        $this->assertNull($transfer->reconciled_at);
        $this->assertNotNull($transfer->transfer_reconciled_at);
        $this->assertTrue($transfer->isReconciled());

        $this->delete(route('reconciliations.destroy', $onSource));
        $transfer->refresh();
        $this->assertNull($transfer->reconciliation_id);
        $this->assertSame($onTarget->id, $transfer->transfer_reconciliation_id);
    }

    public function test_false_adjustments_from_hidden_transfers_are_repaired(): void
    {
        [$target, $session, $transfer] = $this->falseAdjustment('200000.00');
        $adjustmentId = $session->adjustment_transaction_id;

        $this->assertSame('400000.00', $target->fresh()->cached_balance);

        // Tanpa --apply tidak ada yang berubah.
        $this->artisan('reconciliations:repair-transfers')->assertSuccessful();
        $this->assertSame('400000.00', $target->fresh()->cached_balance);

        $this->artisan('reconciliations:repair-transfers', ['--apply' => true])->assertSuccessful();

        $repaired = Reconciliation::allWorkspaces()->findOrFail($session->id);
        $this->assertSame('200000.00', $target->fresh()->cached_balance);
        $this->assertTrue($repaired->isCompleted());
        $this->assertNull($repaired->adjustment_transaction_id);
        $this->assertSame('200000.00', $repaired->cleared_total);
        $this->assertNull($this->findTransaction($adjustmentId));
        $this->assertSame($session->id, $this->findTransaction($transfer->id)?->transfer_reconciliation_id);

        // Aman dijalankan ulang.
        $this->artisan('reconciliations:repair-transfers', ['--apply' => true])->assertSuccessful();
        $this->assertSame('200000.00', $target->fresh()->cached_balance);
    }

    public function test_adjustments_not_fully_explained_by_transfers_are_left_alone(): void
    {
        [$target, $session] = $this->falseAdjustment('250000.00');

        $this->artisan('reconciliations:repair-transfers', ['--apply' => true])->assertSuccessful();

        $this->assertNotNull(Reconciliation::allWorkspaces()->findOrFail($session->id)->adjustment_transaction_id);
        $this->assertSame('450000.00', $target->fresh()->cached_balance);
    }

    /**
     * Keadaan yang ditinggalkan bug lama: transfer 200.000 sudah terkunci di
     * akun sumber, lalu sesi akun tujuan ditutup dengan penyesuaian.
     *
     * @return array{0: Account, 1: Reconciliation, 2: Transaction}
     */
    private function falseAdjustment(string $statementBalance): array
    {
        $workspace = $this->signedIn()->workspaces()->sole();
        $source = Account::factory()->forWorkspace($workspace)->bank('Danamon', '1000000.00')->create();
        $target = Account::factory()->forWorkspace($workspace)->bank('BCA', '0.00')->create();
        $transfer = Transaction::factory()->from($source)->transfer($target, '200000.00')->on('2026-01-10')->create();
        $target->applyBalanceDelta('200000.00');
        $this->completeSessionFor($source, '2026-01-31', '800000.00', [$transfer->id]);

        $session = Reconciliation::factory()->forAccount($target)->statement('2026-01-31', $statementBalance)->create();
        $this->post(route('reconciliations.complete', $session), ['create_adjustment' => true]);

        return [$target, $session->fresh(), $transfer];
    }

    private function findTransaction(?int $id): ?Transaction
    {
        return $id === null ? null : Transaction::allWorkspaces()->find($id);
    }

    /**
     * Buat sesi, centang transaksinya, lalu tutup — jalur yang sama dengan
     * yang dipakai UI, supaya test ikut melewati guard di setiap langkah.
     *
     * @param  array<int, int>  $transactionIds
     */
    private function completeSessionFor(
        Account $account,
        string $statementDate,
        string $statementBalance,
        array $transactionIds,
    ): Reconciliation {
        $reconciliation = app(ReconciliationService::class)->start(
            $account,
            $statementDate,
            $statementBalance,
        );

        $this->post(route('reconciliations.mark', $reconciliation), [
            'transaction_ids' => $transactionIds,
            'matched' => true,
        ]);

        $this->post(route('reconciliations.complete', $reconciliation));

        return $reconciliation->fresh();
    }

    private function signedIn(): User
    {
        $user = User::factory()->withWorkspace('Rumah Tangga', WorkspaceRole::Owner)->create();

        $this->actingAs($user)
            ->withSession(['workspace_id' => $user->workspaces()->sole()->id]);

        return $user;
    }
}
