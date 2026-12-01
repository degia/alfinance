<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tautan transaksi ke sesi rekonsiliasi yang mencocokkannya.
 *
 * Dua kolom, bukan satu, karena keduanya menjawab pertanyaan berbeda:
 * - `reconciliation_id` = transaksi ini sedang / sudah ikut sebuah sesi.
 *   Terisi begitu user mencentangnya, jadi sesi lain tidak bisa ikut
 *   mengklaim transaksi yang sama.
 * - `reconciled_at` = sesi itu sudah DITUTUP. Baru di titik ini transaksi
 *   dianggap terkunci: saldo akun sudah dinyatakan cocok dengan bank, jadi
 *   nominal/tanggal/akunnya tidak boleh lagi diubah diam-diam
 *   (dijaga `TransactionManager`).
 *
 * `nullOnDelete` hanya jaring pengaman; pelepasan tautan yang sah selalu
 * lewat `ReconciliationService` yang juga mengosongkan `reconciled_at`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table): void {
            $table->foreignId('reconciliation_id')
                ->nullable()
                ->after('parent_transaction_id')
                ->constrained('reconciliations')
                ->nullOnDelete();

            $table->timestamp('reconciled_at')->nullable()->after('status');

            // Daftar kandidat sebuah sesi: "transaksi akun X yang belum
            // diklaim sesi mana pun". Kolom pemilik datang lebih dulu supaya
            // index yang sama juga melayani filter "belum direkonsiliasi" di
            // halaman Transaksi.
            $table->index(['workspace_id', 'reconciliation_id']);
            $table->index(['workspace_id', 'reconciled_at']);
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table): void {
            $table->dropIndex(['workspace_id', 'reconciliation_id']);
            $table->dropIndex(['workspace_id', 'reconciled_at']);
            $table->dropConstrainedForeignId('reconciliation_id');
            $table->dropColumn('reconciled_at');
        });
    }
};
