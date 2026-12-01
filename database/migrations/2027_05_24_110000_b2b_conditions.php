<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Свои условия B2B строками матрицы (01.12.2026, владелец: «как удобнее сделать ввод всяких дополнительных приколюх текстовых»;
 * `Vendors\B2bCondition`): у вендора список условий — галочка («Документы курьером») или со значением («Хранение за счёт страховой»
 * → «30 дней»), у варианта — какие отмечены и с чем (`b2b_terms.extras`). Прежнее поле «Ещё условия» (`note`) — в условие-галочку
 * с этим текстом, отмеченное у своего варианта.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('b2b_conditions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('vendor_id')->constrained()->cascadeOnDelete();
            $t->string('name', 80);
            $t->string('kind', 10)->default('check');
            $t->unsignedSmallInteger('position')->default(0);
            $t->timestamps();
            $t->index(['vendor_id', 'position']);
        });
        Schema::table('b2b_terms', fn (Blueprint $t) => $t->jsonb('extras')->nullable());

        foreach (DB::table('b2b_terms')->whereNotNull('note')->where('note', '!=', '')->orderBy('id')->get() as $term) {
            $position = (int) DB::table('b2b_conditions')->where('vendor_id', $term->vendor_id)->max('position') + 1;
            $id = DB::table('b2b_conditions')->insertGetId(['vendor_id' => $term->vendor_id, 'name' => mb_substr(trim($term->note), 0, 80),
                'kind' => 'check', 'position' => $position, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('b2b_terms')->where('id', $term->id)->update(['extras' => json_encode([(string) $id => true]), 'note' => null]);
        }
    }

    public function down(): void
    {
        Schema::table('b2b_terms', fn (Blueprint $t) => $t->dropColumn('extras'));
        Schema::dropIfExists('b2b_conditions');
    }
};
