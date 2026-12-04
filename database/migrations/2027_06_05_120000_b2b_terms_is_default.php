<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * «По умолчанию» — своя отметка варианта B2B, а не «первый по порядку» (04.12.2026, начальник попросил менять порядок вариантов;
 * владелец: порядок только для показа, перестановка цены не меняет). Нынешнее умолчание — первый показанный, иначе первый.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('b2b_terms', function (Blueprint $t) {
            $t->boolean('is_default')->default(false);
        });
        DB::statement(<<<'SQL'
            update b2b_terms set is_default = true where id in (
                select distinct on (vendor_id) id from b2b_terms order by vendor_id, active desc, position, id
            )
        SQL);
    }

    public function down(): void
    {
        Schema::table('b2b_terms', fn (Blueprint $t) => $t->dropColumn('is_default'));
    }
};
