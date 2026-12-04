<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Вознаграждение в сумме сделки или сверху (04.12.2026, владелец по 235: «815 это ТС + подбор, 85 это вознаграждение»; тумблер
 * «Вознаграждение в сумме»). Пусто — умолчание вида сделки (`Deal::rewardOnTop`). У сделок с ценой цена вписана в сумме, как
 * считали до сих пор, — `false`; Sitrak 536849 (счёт 735 000 и 65 000 сверху, вписан сегодня) — сверху.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deals', function (Blueprint $table) {
            $table->boolean('reward_on_top')->nullable()->after('commission');
        });
        DB::table('deals')->whereNotNull('amount')->update(['reward_on_top' => false]);
        DB::table('deals')->where('id', 169)->where('amount', 800000)->where('commission', 65000)->update(['reward_on_top' => true]);
    }

    public function down(): void
    {
        Schema::table('deals', function (Blueprint $table) {
            $table->dropColumn('reward_on_top');
        });
    }
};
