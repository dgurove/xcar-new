<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Прежняя колонка `deals.state` снята (04.12.2026). Её оставили на одну выкладку 16.11.2026 (`deal_state_into_offer`), а
 * она пережила их несколько и разошлась с фактами: сделка 432 отменена 18.11 (`cancelled_at`), а в колонке `active`.
 * Состояние сделки — только факты: `closed_at`, `cancelled_at`, `parallel` (`Deal::state`). Индексы колонки уходят с ней.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('deals', 'state')) {
            Schema::table('deals', fn (Blueprint $t) => $t->dropColumn('state'));
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('deals', 'state')) {
            Schema::table('deals', fn (Blueprint $t) => $t->string('state', 16)->default('active')->index());
            DB::statement("update deals set state = case when cancelled_at is not null then 'cancelled' when closed_at is not null then 'done'
                when parallel then 'parallel' else 'active' end");
        }
    }
};
