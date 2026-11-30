<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Сделка через поставщика (30.11.2026, владелец: «даже если поставщик назвал своего покупателя, даже если отдали на аукцион — всё
 * через нас, как в сделке»; «формально менеджер — это Совком»): `via` — `supplier` (покупатель от поставщика), `auction` (продана на
 * аукционе); менеджера нет, покупатель — по договору, шаги менеджера ждут поставщика (`Deal::staffLed`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deals', function (Blueprint $t) {
            $t->string('via', 16)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('deals', function (Blueprint $t) {
            $t->dropColumn('via');
        });
    }
};
