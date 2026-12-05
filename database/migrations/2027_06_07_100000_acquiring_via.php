<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Что выбрал плательщик на `/pay` (05.12.2026, карта и SberPay через шлюз Сбера): `sbp` или `card` (карта и SberPay — один
 * заказ шлюза). «Оплатить» переиспользует свежую попытку только того же вида: у СБП и карты одна сумма счёта, а заказы разные.
 * Прежние попытки: СБП — по способу, остальное — карта.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('billing_acquiring_payments', fn (Blueprint $t) => $t->string('via', 8)->nullable()->after('provider'));
        DB::table('billing_acquiring_payments')->whereIn('provider', ['sber_ecom', 'sber_qr', 'sbp_link'])->update(['via' => 'sbp']);
        DB::table('billing_acquiring_payments')->where('provider', 'yookassa')->update(['via' => 'card']);
    }

    public function down(): void
    {
        Schema::table('billing_acquiring_payments', fn (Blueprint $t) => $t->dropColumn('via'));
    }
};
