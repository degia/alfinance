<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Utang yang ditagih oleh transaksi pending ini.
 *
 * Terisi hanya selama tagihan menunggu konfirmasi; setelah dikonfirmasi
 * tautannya pindah ke `debt_payments.transaction_id`.
 *
 * Sengaja tanpa foreign key: restore backup menulis `transactions` sebelum
 * `debts`, jadi constraint di sini akan menggagalkan restore. Tagihan milik
 * utang yang dihapus dibersihkan `DebtService::delete()`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table): void {
            $table->unsignedBigInteger('bill_debt_id')->nullable()->after('recurring_rule_id');
            $table->index('bill_debt_id');
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table): void {
            $table->dropIndex(['bill_debt_id']);
            $table->dropColumn('bill_debt_id');
        });
    }
};
