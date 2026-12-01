<?php

namespace Database\Factories;

use App\Enums\ReconciliationStatus;
use App\Models\Account;
use App\Models\Reconciliation;
use App\Models\Workspace;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Reconciliation>
 */
class ReconciliationFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'workspace_id' => Workspace::factory(),
            'account_id' => Account::factory(),
            'status' => ReconciliationStatus::InProgress->value,
            'statement_date' => now()->toDateString(),
            'opening_balance' => '0.00',
            'statement_balance' => '0.00',
            'cleared_total' => null,
            'difference' => null,
            'adjustment_transaction_id' => null,
            'notes' => null,
            'completed_at' => null,
        ];
    }

    public function forAccount(Account $account): static
    {
        return $this->state(fn (): array => [
            'workspace_id' => $account->workspace_id,
            'account_id' => $account->id,
            'opening_balance' => $account->initial_balance,
        ]);
    }

    public function statement(string $date, string $balance): static
    {
        return $this->state(fn (): array => [
            'statement_date' => $date,
            'statement_balance' => $balance,
        ]);
    }

    /**
     * Sesi yang sudah ditutup tanpa selisih. Hanya untuk menyiapkan riwayat di
     * test — penutupan yang sebenarnya selalu lewat `ReconciliationService`
     * supaya transaksinya ikut terkunci.
     */
    public function completed(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => ReconciliationStatus::Completed->value,
            'cleared_total' => '0.00',
            'difference' => '0.00',
            'completed_at' => now(),
        ]);
    }
}
