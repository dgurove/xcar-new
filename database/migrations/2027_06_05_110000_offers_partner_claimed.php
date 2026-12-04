<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * На b2b страховая видит только номера, что добавили её сотрудники (04.12.2026, начальник: «не отображать номера, которые они
 * сами не добавляли; добавили тот, что у нас есть, — пусть подтягивается»; список общий у вендора): `offers.partner_claimed_at`
 * — номер в её списке (`Offers\Partner\FindClaim`). Прежние — заведённые ими самими.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('offers', fn (Blueprint $t) => $t->timestamp('partner_claimed_at')->nullable());
        DB::table('offers')->where('created_via', 'partner')->update(['partner_claimed_at' => DB::raw('created_at')]);
    }

    public function down(): void
    {
        Schema::table('offers', fn (Blueprint $t) => $t->dropColumn('partner_claimed_at'));
    }
};
