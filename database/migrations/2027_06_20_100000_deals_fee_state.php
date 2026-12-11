<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Оплата подбора сделки (11.12.2026, `Billing\FeeState`): чип «Подбор» во вкладках и вкладка «Нет оплаты подбора». Заполняет
 * `deals:fee-state` (и раз в 10 минут планировщик), дальше — запись счёта и денег сделки.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deals', function (Blueprint $t) {
            $t->string('fee_state', 12)->nullable();
            $t->boolean('fee_link')->default(false);
            $t->index(['fee_link', 'fee_state']);
        });
    }

    public function down(): void
    {
        Schema::table('deals', function (Blueprint $t) {
            $t->dropIndex(['fee_link', 'fee_state']);
            $t->dropColumn(['fee_state', 'fee_link']);
        });
    }
};
