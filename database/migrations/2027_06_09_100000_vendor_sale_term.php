<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Срок продажи по поставщику (06.12.2026, владелец по Belgee X50 Альфы): `sale_days` — приём по умолчанию (пусто — общие 3 дня),
// `sale_park_open` — машина на нашей стоянке продаётся без срока, до заявки на выдачу; `refusal_not_actual` — после отказа
// менеджера сутки в продаже и «не актуально» (так только Т-Страхованию, остальным письма нет).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vendors', function (Blueprint $table) {
            $table->unsignedSmallInteger('sale_days')->nullable();
            $table->boolean('sale_park_open')->default(false);
            $table->boolean('refusal_not_actual')->default(false);
        });
        DB::table('vendors')->whereIn('name', ['АльфаСтрахование', 'АльфаСтрахование СПб'])->update(['sale_days' => 7, 'sale_park_open' => true]);
        DB::table('vendors')->where('name', 'Т-Страхование')->update(['refusal_not_actual' => true]);
    }

    public function down(): void
    {
        Schema::table('vendors', fn (Blueprint $table) => $table->dropColumn(['sale_days', 'sale_park_open', 'refusal_not_actual']));
    }
};
