<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 12.12.2026, ГАЗ 2824NE: схема сделки расходится со словом поставщика, а сама смениться не может (`SchemeFollowsVat::alert`);
 * по чеку заявки деньги ушли не продавцу счёта (`Billing\SlipPayee`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deals', fn (Blueprint $t) => $t->string('scheme_alert', 300)->nullable());
        Schema::table('billing_payments', fn (Blueprint $t) => $t->string('payee_alert', 300)->nullable());
    }

    public function down(): void
    {
        Schema::table('deals', fn (Blueprint $t) => $t->dropColumn('scheme_alert'));
        Schema::table('billing_payments', fn (Blueprint $t) => $t->dropColumn('payee_alert'));
    }
};
