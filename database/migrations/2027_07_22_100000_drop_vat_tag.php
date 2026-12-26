<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Метки «С НДС» больше нет (26.12.2026, владелец: «писать „с НДС“ и „без НДС“ не как метки, а в тексте после суммы»): слово у цены
 * берётся со ставки (`Offer::vatWord`). Запросом мимо моделей: ни уведомлений, ни дат, ни «Истории»; ставки не трогаются.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("update offers set tags = tags - 'С НДС' where tags @> '[\"С НДС\"]'::jsonb");
        DB::table('tags')->where('name', 'С НДС')->delete();
    }

    public function down(): void
    {
        DB::table('tags')->insertOrIgnore(['name' => 'С НДС', 'color' => 'blue', 'sort' => (int) DB::table('tags')->max('sort') + 1, 'created_at' => now(), 'updated_at' => now()]);
        DB::statement("update offers set tags = coalesce(tags, '[]'::jsonb) || '[\"С НДС\"]'::jsonb where supplier_vat > 0 and not coalesce(tags, '[]'::jsonb) @> '[\"С НДС\"]'::jsonb");
    }
};
