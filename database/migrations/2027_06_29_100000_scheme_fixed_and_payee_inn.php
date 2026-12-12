<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 12.12.2026, владелец: «при отправке реквизитов Альфе — выбор, Р.О.С. или покупателя, и что выбрали — железно в сделке»
 * (`ChooseRequisites`, `deals.scheme_fixed_at`); получатель по чеку — серой строкой без ИНН, ИНН отдельно (`SlipPayee`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deals', fn (Blueprint $t) => $t->timestamp('scheme_fixed_at')->nullable());
        Schema::table('billing_payments', fn (Blueprint $t) => $t->string('payee_inn', 12)->nullable());
    }

    public function down(): void
    {
        Schema::table('deals', fn (Blueprint $t) => $t->dropColumn('scheme_fixed_at'));
        Schema::table('billing_payments', fn (Blueprint $t) => $t->dropColumn('payee_inn'));
    }
};
