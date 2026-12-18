<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Поиск CRM (18.12.2026, прод: по VIN 1,5 с при 19 запросах). Два перебора целиком:
 * - город — «начинается с» по индексу или «регион, где слово в середине»: из-за второго Postgres читал весь справочник
 *   (155 тыс.), с частичным индексом регионов (их 86) он складывает два индекса — 150 → 19 мс;
 * - имя вложения письма `ilike '%…%'` — триграммами (с трёх знаков): VIN 111 → 4 мс.
 * Строятся без блокировки таблиц: почта пишет вложения всё время.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement("create index concurrently if not exists settlements_regions on settlements (id) where type = 'рег'");
        DB::statement('create index concurrently if not exists mail_attachments_filename_trgm on mail_attachments using gin (filename gin_trgm_ops)');
    }

    public function down(): void
    {
        DB::statement('drop index concurrently if exists settlements_regions');
        DB::statement('drop index concurrently if exists mail_attachments_filename_trgm');
    }
};
