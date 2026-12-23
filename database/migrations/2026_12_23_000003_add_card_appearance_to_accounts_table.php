<?php

use App\Enums\CardDesign;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tampilan kartu akun: motif, warna, background, dan logo.
 *
 * `card_logo` dan `card_background` hanya menyimpan nama berkas; foldernya
 * selalu diturunkan dari workspace & id akun, jadi nilai kolom (mis. dari
 * backup yang diimpor) tidak bisa menunjuk berkas milik workspace lain.
 *
 * Akun lama diberi motif bergiliran supaya langsung berbeda satu sama lain.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table): void {
            $table->string('card_design', 20)->nullable()->after('notes');
            $table->string('card_color', 20)->nullable()->after('card_design');
            $table->string('card_logo', 100)->nullable()->after('card_color');
            $table->string('card_background', 100)->nullable()->after('card_logo');
        });

        $designs = array_column(CardDesign::cases(), 'value');
        $positions = [];

        foreach (DB::table('accounts')->orderBy('name')->get(['id', 'workspace_id']) as $account) {
            $position = $positions[$account->workspace_id] ?? 0;
            $positions[$account->workspace_id] = $position + 1;

            DB::table('accounts')->where('id', $account->id)->update([
                'card_design' => $designs[$position % count($designs)],
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('accounts', function (Blueprint $table): void {
            $table->dropColumn(['card_design', 'card_color', 'card_logo', 'card_background']);
        });
    }
};
