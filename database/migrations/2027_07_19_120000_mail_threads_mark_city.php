<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Признак города в письмах ветки парковки (21.12.2026, `Park\City::marks`): «СПб», Ленобласть, госномер 198, убыток
 * «78xx/046/» — ветку видит этот город, чья бы ни была ТС. Ставит разбор письма (`OnMessage`), прошлое —
 * `park:city-marks --apply`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mail_threads', fn (Blueprint $t) => $t->unsignedBigInteger('mark_city_id')->nullable());
    }

    public function down(): void
    {
        Schema::table('mail_threads', fn (Blueprint $t) => $t->dropColumn('mark_city_id'));
    }
};
