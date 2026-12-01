<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Условия B2B (01.12.2026, владелец: «диапазоны и условия выставляем МЫ для страховых, а не наоборот — они, вводя оценку,
 * выбирают условия и получают разные преимущества»; `Vendors\B2bTerm`). У вендора несколько условий: наценка ступенями и что
 * за неё (цена окончательная, без торгов, сроки, текст). Страховая на b2b.xcar.ru выбирает одно у каждой цены, предложение
 * хранит снимок (`offers.b2b_term`). Свои ступени вендора (у Альфы) переезжают в его первое условие «Стандарт».
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('b2b_terms', function (Blueprint $t) {
            $t->id();
            $t->foreignId('vendor_id')->constrained()->cascadeOnDelete();
            $t->string('name', 60);
            $t->unsignedSmallInteger('position')->default(0);
            $t->boolean('active')->default(true);
            $t->jsonb('floor_rules');
            $t->boolean('final_price')->default(false);
            $t->boolean('no_auction')->default(false);
            $t->unsignedSmallInteger('binding_days')->nullable();
            $t->unsignedSmallInteger('pay_days')->nullable();
            $t->unsignedSmallInteger('pickup_days')->nullable();
            $t->text('note')->nullable();
            $t->timestamps();
            $t->index(['vendor_id', 'position']);
        });

        Schema::table('offers', function (Blueprint $t) {
            $t->foreignId('b2b_term_id')->nullable()->constrained('b2b_terms')->nullOnDelete();
            $t->jsonb('b2b_term')->nullable();
        });

        // Вендоры со своими ступенями или со своими поставщиками — условие «Стандарт» как сейчас.
        $rules = [[500_000, 50_000, 0], [2_000_000, 0, 10], [null, 200_000, 0]];
        $vendors = DB::table('vendors')->whereNull('crm_vendor_id')
            ->where(fn ($q) => $q->whereNotNull('floor_rules')
                ->orWhereExists(fn ($e) => $e->from('users')->whereColumn('users.vendor_id', 'vendors.id')->whereJsonContains('roles', 'supplier')))
            ->get(['id', 'floor_rules', 'floor_by_value']);
        foreach ($vendors as $v) {
            $own = $v->floor_rules ? json_decode($v->floor_rules, true) : null;
            DB::table('b2b_terms')->insert([
                'vendor_id' => $v->id, 'name' => 'Стандарт', 'position' => 0, 'active' => true,
                'floor_rules' => json_encode($own ?: ($v->floor_by_value ? $rules : [[null, 0, 0]])),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        DB::table('vendors')->whereIn('id', $vendors->pluck('id'))->update(['floor_rules' => null]);
    }

    public function down(): void
    {
        foreach (DB::table('b2b_terms')->orderBy('position')->orderBy('id')->get()->unique('vendor_id') as $t) {
            DB::table('vendors')->where('id', $t->vendor_id)->whereNull('floor_rules')->update(['floor_rules' => $t->floor_rules]);
        }
        Schema::table('offers', function (Blueprint $t) {
            $t->dropConstrainedForeignId('b2b_term_id');
            $t->dropColumn('b2b_term');
        });
        Schema::dropIfExists('b2b_terms');
    }
};
