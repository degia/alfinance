<?php

use App\Enums\ReconciliationStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        /*
         * Sesi rekonsiliasi: mencocokkan catatan sebuah akun dengan rekening
         * koran / mutasi resminya sampai tanggal tertentu.
         *
         * Satu baris = satu lembar rekening koran. Transaksi yang dicocokkan
         * menunjuk balik lewat `transactions.reconciliation_id` (migration
         * berikutnya), jadi tidak ada tabel pivot: satu transaksi hanya boleh
         * masuk ke satu sesi, dan itu memang sifat rekonsiliasi.
         *
         * Tiga nominal yang disimpan punya peran berbeda:
         * - `opening_balance`   titik awal yang disepakati = `statement_balance`
         *                       sesi sebelumnya, atau `initial_balance` akun
         *                       untuk sesi pertama. Dibekukan saat sesi dibuat
         *                       supaya riwayat tidak berubah ketika saldo awal
         *                       akun dikoreksi belakangan.
         * - `statement_balance` saldo akhir menurut bank (diketik user).
         * - `cleared_total`     jumlah dampak transaksi yang tercocokkan.
         *   `difference`        `statement_balance - (opening + cleared)`.
         *
         * Dua yang terakhir hanya terisi saat sesi ditutup — selama sesi masih
         * berjalan keduanya dihitung ulang dari baris transaksi di setiap
         * request. Dibekukan di DB supaya halaman riwayat bisa menampilkan
         * belasan sesi tanpa menghitung ulang satu per satu.
         *
         * `adjustment_transaction_id` menunjuk transaksi "Penyesuaian
         * rekonsiliasi" yang dibuat otomatis ketika user memilih menutup
         * selisih. Tautan ini yang membuat penyesuaian bisa ditarik kembali
         * saat sesi dibuka ulang.
         */
        Schema::create('reconciliations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('account_id')->constrained('accounts')->restrictOnDelete();

            $table->enum('status', ReconciliationStatus::values())
                ->default(ReconciliationStatus::InProgress->value);

            $table->date('statement_date');
            $table->decimal('opening_balance', 15, 2)->default('0.00');
            $table->decimal('statement_balance', 15, 2)->default('0.00');
            $table->decimal('cleared_total', 15, 2)->nullable();
            $table->decimal('difference', 15, 2)->nullable();

            $table->foreignId('adjustment_transaction_id')
                ->nullable()
                ->constrained('transactions')
                ->nullOnDelete();

            $table->text('notes')->nullable();
            $table->timestamp('completed_at')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamps();

            // Riwayat per akun (halaman detail akun & daftar sesi) dan
            // pencarian sesi yang masih berjalan (tombol "Lanjutkan").
            $table->index(['workspace_id', 'account_id', 'statement_date']);
            $table->index(['workspace_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reconciliations');
    }
};
