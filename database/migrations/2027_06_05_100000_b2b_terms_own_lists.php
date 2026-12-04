<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * У каждого варианта B2B свой перечень (04.12.2026, начальник: «у каждого сценария свой набор диапазонов», «свой перечень
 * условий»): свои условия вендора (`b2b_conditions`, отметки — `b2b_terms.extras` по id) переезжают в варианты, где отмечены, —
 * списком `[{name, value}]`; неотмеченные нигде не стояли и уходят вместе с таблицей. Вариант, у которого все диапазоны с одной
 * надбавкой («Отказные» у Альфы: везде +0), — одной строкой «Любая оценка»: закупочная та же.
 */
return new class extends Migration
{
    public function up(): void
    {
        $conditions = Schema::hasTable('b2b_conditions')
            ? DB::table('b2b_conditions')->orderBy('position')->orderBy('id')->get()->keyBy('id') : collect();
        foreach (DB::table('b2b_terms')->orderBy('id')->get() as $term) {
            $update = [];
            $marks = json_decode((string) $term->extras, true);
            if (is_array($marks) && ! array_is_list($marks)) {
                $own = [];
                foreach ($conditions as $id => $c) {
                    $mark = $marks[(string) $id] ?? null;
                    if ($c->vendor_id === $term->vendor_id && $mark !== null && $mark !== false && $mark !== '') {
                        $own[] = ['name' => $c->name, 'value' => $c->kind === 'value' && is_string($mark) ? $mark : null];
                    }
                }
                $update['extras'] = $own ? json_encode($own, JSON_UNESCAPED_UNICODE) : null;
            }
            $rules = json_decode((string) $term->floor_rules, true);
            if (is_array($rules) && count($rules) > 1) {
                $steps = array_unique(array_map(fn ($r) => json_encode(array_slice($r, 1)), $rules));
                if (count($steps) === 1) {
                    $update['floor_rules'] = json_encode([[null, ...array_slice($rules[0], 1)]]);
                }
            }
            if ($update) {
                DB::table('b2b_terms')->where('id', $term->id)->update($update);
            }
        }
        Schema::dropIfExists('b2b_conditions');
    }

    public function down(): void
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
    }
};
