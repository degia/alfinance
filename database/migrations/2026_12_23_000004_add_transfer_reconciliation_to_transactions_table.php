<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pencocokan sebuah transfer dari sisi akun tujuannya.
 *
 * Satu transfer muncul di dua rekening koran, jadi harus bisa dicocokkan dua
 * kali. `reconciliation_id`/`reconciled_at` kini khusus sisi `account_id`;
 * pasangan kolom baru ini untuk sisi `transfer_to_account_id`.
 *
 * Tanda lama yang berasal dari sesi akun tujuan dipindahkan ke kolom baru.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table): void {
            $table->foreignId('transfer_reconciliation_id')
                ->nullable()
                ->after('reconciliation_id')
                ->constrained('reconciliations')
                ->nullOnDelete();
            $table->timestamp('transfer_reconciled_at')->nullable()->after('reconciled_at');
        });

        $this->move('reconciliation_id', 'reconciled_at', 'transfer_reconciliation_id', 'transfer_reconciled_at');
    }

    public function down(): void
    {
        // Transfer yang cocok di kedua sisi hanya bisa menyimpan sisi sumber.
        $this->move('transfer_reconciliation_id', 'transfer_reconciled_at', 'reconciliation_id', 'reconciled_at');

        Schema::table('transactions', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('transfer_reconciliation_id');
            $table->dropColumn('transfer_reconciled_at');
        });
    }

    private function move(string $fromId, string $fromAt, string $toId, string $toAt): void
    {
        $rows = DB::table('transactions')
            ->join('reconciliations', 'reconciliations.id', '=', "transactions.{$fromId}")
            ->whereColumn('reconciliations.account_id', 'transactions.transfer_to_account_id')
            ->whereNull("transactions.{$toId}")
            ->get(['transactions.id', "transactions.{$fromId} as session_id", "transactions.{$fromAt} as locked_at"]);

        foreach ($rows as $row) {
            DB::table('transactions')->where('id', $row->id)->update([
                $toId => $row->session_id,
                $toAt => $row->locked_at,
                $fromId => null,
                $fromAt => null,
            ]);
        }
    }
};
