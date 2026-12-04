<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Документы страховой по ЭДО (04.12.2026, владелец: Москву Сергей подписывает по ЭДО): финальные счёт и акт не письмом, а
 * «Подписали в ЭДО»; у счёта — как ушёл (`sent_via`). Альфе Москва — сразу.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vendors', fn (Blueprint $t) => $t->boolean('billing_edo')->default(false));
        Schema::table('billing_invoices', fn (Blueprint $t) => $t->string('sent_via', 8)->nullable());
        DB::table('vendors')->where('name', 'АльфаСтрахование')->update(['billing_edo' => true]);
    }

    public function down(): void
    {
        Schema::table('vendors', fn (Blueprint $t) => $t->dropColumn('billing_edo'));
        Schema::table('billing_invoices', fn (Blueprint $t) => $t->dropColumn('sent_via'));
    }
};
