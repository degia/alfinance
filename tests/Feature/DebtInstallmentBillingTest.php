<?php

namespace Tests\Feature;

use App\Enums\DebtDirection;
use App\Enums\DebtMethod;
use App\Enums\DebtStatus;
use App\Enums\TransactionStatus;
use App\Enums\TransactionType;
use App\Jobs\DebtInstallmentJob;
use App\Models\Account;
use App\Models\Debt;
use App\Models\DebtPayment;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Workspace\ActiveWorkspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Tests\TestCase;

/**
 * Metode utang & tagihan iuran bulanan otomatis.
 */
class DebtInstallmentBillingTest extends TestCase
{
    use RefreshDatabase;

    private Workspace $workspace;

    private Account $account;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-10 09:00:00');

        $user = User::factory()->withWorkspace()->create();
        $this->workspace = $user->workspaces()->sole();
        $this->actingAs($user)->withSession(['workspace_id' => $this->workspace->id]);

        $this->account = Account::factory()->forWorkspace($this->workspace)->cash()->create([
            'initial_balance' => '5000000.00',
            'cached_balance' => '5000000.00',
        ]);
    }

    public function test_the_form_offers_both_methods(): void
    {
        $this->get(route('debts.create'))->assertInertia(fn ($page) => $page
            ->where('options.methods.0', ['value' => 'flexible', 'label' => 'Metode Bebas Tenor'])
            ->where('options.methods.1', ['value' => 'tenor', 'label' => 'Metode Tenor']));
    }

    public function test_the_tenor_method_requires_terms_day_and_account(): void
    {
        $this->post(route('debts.store'), [
            ...$this->payload(),
            'term_count' => '',
            'bill_day' => '',
            'account_id' => '',
        ])->assertSessionHasErrors(['term_count', 'bill_day', 'account_id']);

        $this->post(route('debts.store'), [...$this->payload(), 'bill_day' => 32])
            ->assertSessionHasErrors('bill_day');

        $this->assertSame(0, Debt::allWorkspaces()->count());
    }

    public function test_the_flexible_method_has_no_terms_and_is_never_billed(): void
    {
        $debt = $this->createDebt(['method' => DebtMethod::Flexible->value, 'account_id' => '']);

        $this->assertNull($debt->term_count);
        $this->assertNull($debt->bill_day);
        $this->assertNull($debt->next_bill_on);

        $this->runJobOn('2027-06-30');

        $this->assertCount(0, $this->transactions());
    }

    public function test_the_first_bill_is_the_next_billing_day(): void
    {
        // Tanggal 5 bulan ini sudah lewat: tidak ada tagihan mundur.
        $debt = $this->createDebt(['bill_day' => 5]);

        $this->assertSame('2027-01-05', $debt->next_bill_on->toDateString());
        // Jatuh tempo kosong mengikuti iuran terakhir (3 kali).
        $this->assertSame('2027-03-05', $debt->due_date->toDateString());
        $this->assertCount(0, $this->transactions());
    }

    public function test_a_bill_due_today_is_created_immediately(): void
    {
        $debt = $this->createDebt(['bill_day' => 10]);

        $this->assertCount(1, $this->transactions());
        $this->assertSame('2027-01-10', $debt->next_bill_on->toDateString());
    }

    public function test_a_loan_that_starts_on_the_billing_day_is_billed_next_month(): void
    {
        $debt = $this->createDebt(['bill_day' => 10, 'start_date' => '2026-12-10']);

        $this->assertCount(0, $this->transactions());
        $this->assertSame('2027-01-10', $debt->next_bill_on->toDateString());
    }

    public function test_the_bill_waits_for_confirmation_without_touching_anything(): void
    {
        $debt = $this->createDebt(['bill_day' => 15]);

        $this->runJobOn('2026-12-14');
        $this->assertCount(0, $this->transactions());

        $this->runJobOn('2026-12-15');
        // Dijalankan ulang di hari yang sama tidak menggandakan.
        $this->runJobOn('2026-12-15');

        $bill = $this->transactions()->sole();

        $this->assertSame(TransactionStatus::Pending, $bill->status);
        $this->assertSame(TransactionType::Expense, $bill->type);
        $this->assertSame('300000.00', $bill->amount);
        $this->assertSame('2026-12-15', $bill->occurred_at->toDateString());
        $this->assertSame($debt->id, $bill->bill_debt_id);
        $this->assertSame('900000.00', $debt->fresh()->remaining);
        $this->assertSame('5000000.00', $this->account->fresh()->cached_balance);

        $this->get(route('debts.show', $debt))->assertInertia(fn ($page) => $page
            ->where('bills', [['id' => $bill->id, 'amount' => '300000.00', 'due_on' => '2026-12-15']])
            ->where('debt.next_bill_on', '2027-01-15')
            ->where('debt.needs_billing_setup', false));

        $this->get(route('transactions.index'))->assertInertia(fn ($page) => $page
            ->where('transactions.0.is_debt_bill', true)
            ->where('transactions.0.debt.counterparty', 'Bank Uji'));
    }

    public function test_confirming_a_bill_pays_the_debt(): void
    {
        $debt = $this->createDebt(['bill_day' => 10]);
        $bill = $this->transactions()->sole();

        $this->post(route('transactions.confirm', $bill), ['from_debt' => true])
            ->assertRedirect(route('debts.show', $debt));

        $this->assertSame(TransactionStatus::Posted, $bill->fresh()->status);
        $this->assertNull($bill->fresh()->bill_debt_id);
        $this->assertSame('600000.00', $debt->fresh()->remaining);
        $this->assertSame('4700000.00', $this->account->fresh()->cached_balance);

        $payment = DebtPayment::allWorkspaces()->sole();
        $this->assertSame($bill->id, $payment->transaction_id);
        $this->assertSame('2026-12-10', $payment->paid_at->toDateString());
    }

    public function test_discarding_a_bill_leaves_the_debt_and_does_not_bill_the_month_again(): void
    {
        $debt = $this->createDebt(['bill_day' => 10]);

        $this->post(route('transactions.discard', $this->transactions()->sole()))
            ->assertRedirect(route('transactions.index'));

        $this->runJobOn('2026-12-10');

        $this->assertCount(0, $this->transactions());
        $this->assertSame('900000.00', $debt->fresh()->remaining);
        $this->assertSame('5000000.00', $this->account->fresh()->cached_balance);
    }

    public function test_a_receivable_is_billed_as_income(): void
    {
        $debt = $this->createDebt(['bill_day' => 10, 'direction' => DebtDirection::Receivable->value]);
        $bill = $this->transactions()->sole();

        $this->assertSame(TransactionType::Income, $bill->type);

        $this->post(route('transactions.confirm', $bill))->assertRedirect(route('transactions.index'));

        $this->assertSame('600000.00', $debt->fresh()->remaining);
        $this->assertSame('5300000.00', $this->account->fresh()->cached_balance);
    }

    public function test_billing_stops_once_everything_is_billed_and_includes_the_rounding(): void
    {
        $debt = $this->createDebt(['bill_day' => 10, 'principal' => '1000000.00']);

        // Scheduler mati lama: semua bulan yang terlewat menyusul sekaligus.
        $this->runJobOn('2027-12-31');

        $this->assertSame(
            ['333333.33', '333333.33', '333333.34'],
            $this->transactions()->pluck('amount')->all(),
        );
        $this->assertSame(
            ['2026-12-10', '2027-01-10', '2027-02-10'],
            $this->transactions()->map(fn (Transaction $t): string => $t->occurred_at->toDateString())->all(),
        );

        foreach ($this->transactions() as $bill) {
            $this->post(route('transactions.confirm', $bill))->assertSessionHasNoErrors();
        }

        $this->assertSame('0.00', $debt->fresh()->remaining);
        $this->assertSame(DebtStatus::Settled, $debt->fresh()->status);
    }

    public function test_day_31_uses_the_last_day_of_short_months(): void
    {
        $this->createDebt(['bill_day' => 31]);

        $this->runJobOn('2027-04-01');

        $this->assertSame(
            ['2026-12-31', '2027-01-31', '2027-02-28'],
            $this->transactions()->map(fn (Transaction $t): string => $t->occurred_at->toDateString())->all(),
        );
    }

    public function test_changing_the_billing_day_does_not_bill_the_same_month_twice(): void
    {
        $debt = $this->createDebt(['bill_day' => 10]);

        $this->put(route('debts.update', $debt), [...$this->payload(), 'bill_day' => 20])
            ->assertRedirect(route('debts.show', $debt));

        $this->assertSame('2027-01-20', $debt->fresh()->next_bill_on->toDateString());
    }

    public function test_editing_other_fields_keeps_the_schedule_and_switching_method_stops_it(): void
    {
        $debt = $this->createDebt(['bill_day' => 15]);

        $this->put(route('debts.update', $debt), [...$this->payload(), 'bill_day' => 15, 'note' => 'Catatan'])
            ->assertSessionHasNoErrors();
        $this->assertSame('2026-12-15', $debt->fresh()->next_bill_on->toDateString());

        $this->put(route('debts.update', $debt), [...$this->payload(), 'method' => DebtMethod::Flexible->value])
            ->assertSessionHasNoErrors();
        $this->assertNull($debt->fresh()->next_bill_on);

        $this->runJobOn('2027-03-01');
        $this->assertCount(0, $this->transactions());
    }

    public function test_a_payment_recorded_on_the_billing_day_replaces_the_bill(): void
    {
        $debt = $this->createDebt(['bill_day' => 15]);
        $this->travelTo('2026-12-15 08:00:00');

        $this->post(route('debts.payments.store', $debt), ['amount' => '300000.00', 'paid_at' => '2026-12-15'])
            ->assertSessionHasNoErrors();
        $this->runJobOn('2026-12-15');

        $this->assertCount(0, $this->transactions());
        $this->assertSame('2027-01-15', $debt->fresh()->next_bill_on->toDateString());
    }

    public function test_a_bill_above_the_remaining_amount_cannot_be_confirmed(): void
    {
        $debt = $this->createDebt(['bill_day' => 10]);
        $bill = $this->transactions()->sole();

        $this->post(route('debts.payments.store', $debt), ['amount' => '800000.00', 'paid_at' => '2026-12-09']);
        $this->post(route('transactions.confirm', $bill))->assertSessionHasErrors('amount');

        $this->post(route('debts.payments.store', $debt), ['amount' => '100000.00', 'paid_at' => '2026-12-09']);
        $this->post(route('transactions.confirm', $bill))->assertSessionHasErrors('debt_id');

        $this->assertTrue($bill->fresh()->isPending());
        $this->assertSame('5000000.00', $this->account->fresh()->cached_balance);
    }

    public function test_editing_a_waiting_bill_keeps_it_linked_without_paying(): void
    {
        $debt = $this->createDebt(['bill_day' => 10]);
        $bill = $this->transactions()->sole();

        $this->get(route('transactions.edit', $bill))->assertInertia(fn ($page) => $page
            ->where('transaction.debt_id', $debt->id));

        $this->put(route('transactions.update', $bill), [
            'account_id' => $this->account->id,
            'type' => TransactionType::Expense->value,
            'amount' => '250000.00',
            'debt_id' => $debt->id,
            'occurred_at' => '2026-12-10',
        ])->assertSessionHasNoErrors();

        $this->assertSame('900000.00', $debt->fresh()->remaining);

        $this->post(route('transactions.confirm', $bill->fresh()))->assertSessionHasNoErrors();
        $this->assertSame('650000.00', $debt->fresh()->remaining);
    }

    public function test_deleting_a_debt_removes_its_waiting_bills(): void
    {
        $debt = $this->createDebt(['bill_day' => 10]);

        $this->delete(route('debts.destroy', $debt))->assertRedirect(route('debts.index'));

        $this->assertCount(0, $this->transactions());
        $this->assertNull($debt->fresh());
    }

    public function test_an_older_tenor_debt_without_a_billing_day_asks_for_setup(): void
    {
        $debt = Debt::factory()->forWorkspace($this->workspace)->create(['method' => DebtMethod::Tenor]);

        $this->runJobOn('2027-06-01');

        $this->assertCount(0, $this->transactions());
        $this->get(route('debts.show', $debt))->assertInertia(fn ($page) => $page
            ->where('debt.needs_billing_setup', true));
    }

    public function test_the_job_bills_every_workspace_into_its_own_account(): void
    {
        $this->createDebt(['bill_day' => 15]);

        $other = Workspace::factory()->create();
        $otherAccount = Account::factory()->forWorkspace($other)->cash()->create();
        $otherDebt = Debt::factory()->fromAccount($otherAccount)->create([
            'method' => DebtMethod::Tenor,
            'bill_day' => 15,
        ]);
        $otherDebt->next_bill_on = '2026-12-15';
        $otherDebt->save();

        $this->runJobOn('2026-12-15');

        $this->assertCount(2, $this->transactions());
        $bill = $this->transactions()->firstWhere('bill_debt_id', $otherDebt->id);
        $this->assertSame($other->id, $bill->workspace_id);
        $this->assertSame($otherAccount->id, $bill->account_id);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(): array
    {
        return [
            'direction' => DebtDirection::Payable->value,
            'method' => DebtMethod::Tenor->value,
            'counterparty' => 'Bank Uji',
            'principal' => '900000.00',
            'term_count' => 3,
            'bill_day' => 5,
            'account_id' => $this->account->id,
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createDebt(array $overrides = []): Debt
    {
        $this->post(route('debts.store'), [...$this->payload(), ...$overrides])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('debts.index'));

        return Debt::allWorkspaces()->latest('id')->firstOrFail();
    }

    private function runJobOn(string $date): void
    {
        $this->travelTo($date.' 00:15:00');

        // Scheduler berjalan tanpa workspace aktif.
        ActiveWorkspace::set(null);
        app()->call([new DebtInstallmentJob, 'handle']);
    }

    /**
     * @return Collection<int, Transaction>
     */
    private function transactions(): Collection
    {
        return Transaction::allWorkspaces()->orderBy('occurred_at')->orderBy('id')->get()->toBase();
    }
}
