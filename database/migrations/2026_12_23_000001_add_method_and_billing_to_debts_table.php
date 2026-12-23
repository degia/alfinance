<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Metode cicilan utang: bebas tenor, atau tenor dengan tanggal iuran tetap.
 *
 * `next_bill_on` adalah tanggal tagihan berikutnya (null = tidak ada tagihan
 * otomatis) dan `last_billed_on` mencegah satu bulan ditagih dua kali ketika
 * tanggal iurannya diubah.
 *
 * Utang lama yang punya jumlah cicilan ditandai tenor, tetapi tanpa tanggal
 * iuran: tagihan otomatisnya baru jalan setelah user mengisinya.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('debts', function (Blueprint $table): void {
            $table->string('method', 20)->default('flexible')->after('direction');
            $table->unsignedTinyInteger('bill_day')->nullable()->after('installment_amount');
            $table->date('next_bill_on')->nullable()->after('bill_day');
            $table->date('last_billed_on')->nullable()->after('next_bill_on');

            $table->index('next_bill_on');
        });

        DB::table('debts')->whereNotNull('term_count')->update(['method' => 'tenor']);
    }

    public function down(): void
    {
        Schema::table('debts', function (Blueprint $table): void {
            $table->dropIndex(['next_bill_on']);
            $table->dropColumn(['method', 'bill_day', 'next_bill_on', 'last_billed_on']);
        });
    }
};
