<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * «Отдавать менеджеру только после письма поставщика» (27.12.2026, `SupplierLetterWait::OFFER_SQL`): группа «Ждём поставщика» в «Есть
 * подтверждения». Кому — список владельца 15.11.2026 (шаг «Ждём письмо поставщика»): Т-Страхование, ПСБ, РСХБ, ЗЕСТ.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vendors', fn (Blueprint $t) => $t->boolean('waits_letter')->default(false));
        DB::table('vendors')->where(fn ($q) => $q->where('name', 'Т-Страхование')->orWhere('name', 'like', 'ПСБ%')->orWhere('name', 'like', 'РСХБ%')->orWhere('name', 'ЗЕСТ'))
            ->update(['waits_letter' => true]);
    }

    public function down(): void
    {
        Schema::table('vendors', fn (Blueprint $t) => $t->dropColumn('waits_letter'));
    }
};
