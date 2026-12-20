<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Шаг «Новая цена продажи» (20.12.2026, владелец по VW Tayron 0760/046/16831/26: менеджер отказался по новой закупочной, и машина
 * ушла всем по прежней цене продажи, ниже закупочной на 176 402): `offers.new_price_at` — машина снята с витрины и ждёт новую цену
 * (`AskNewPrice`), и этап маршрута в блоке приёма каждого маршрута продажи, после «Выбора подтверждения»: ход наш, 2 часа;
 * выходы «Подтверждение принято» (как у выбора), «Новая цена назначена» (в приём), «Отказаться» (в архив маршрута).
 * Маршрут, где этап уже есть, пропускается.
 */
return new class extends Migration
{
    private const NAME = 'Новая цена продажи';

    public function up(): void
    {
        Schema::table('offers', function (Blueprint $t) {
            $t->timestamp('new_price_at')->nullable();
        });

        $now = now();
        $open = DB::table('workflow_stages')->where('offer_state', 'open')->get();
        foreach ($open->groupBy('workflow_id') as $workflowId => $stages) {
            $bidding = $stages->sortBy('position')->first();
            $stagesOf = DB::table('workflow_stages')->where('workflow_id', $workflowId)->get();
            if ($stagesOf->contains('name', self::NAME)) {
                continue;
            }
            $archived = $stagesOf->firstWhere('offer_state', 'archived');
            if (! $archived) {
                continue;
            }
            // Выбор подтверждения — тот, куда ведёт таймер приёма; его нет — ставим сразу за приёмом.
            $timer = DB::table('workflow_exits')->where('stage_id', $bidding->id)->where('actor', 'timer')->first();
            $choosing = $timer ? $stagesOf->firstWhere('id', $timer->to_stage_id) : null;
            $after = $choosing && $choosing->block_id === $bidding->block_id ? $choosing : $bidding;
            DB::table('workflow_stages')->where('block_id', $after->block_id)->where('position', '>', $after->position)->increment('position');
            $id = DB::table('workflow_stages')->insertGetId([
                'workflow_id' => $workflowId, 'block_id' => $after->block_id, 'name' => self::NAME, 'position' => $after->position + 1,
                'waits_for' => 'us', 'limit_minutes' => 120, 'deadline_source' => 'own', 'offer_state' => null, 'asks' => 'nothing',
                'fields' => '[]', 'staff_fields' => '[]', 'limit_workdays' => false, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $exits = [];
            $accepts = $choosing ? DB::table('workflow_exits')->where('stage_id', $choosing->id)->where('label', 'Подтверждение принято')->orderBy('position')->get() : collect();
            foreach ($accepts as $x) {
                $exits[] = ['to_stage_id' => $x->to_stage_id, 'label' => $x->label, 'actor' => $x->actor, 'branch' => $x->branch];
            }
            $exits[] = ['to_stage_id' => $bidding->id, 'label' => 'Новая цена назначена', 'actor' => 'staff', 'branch' => null];
            $exits[] = ['to_stage_id' => $archived->id, 'label' => 'Отказаться', 'actor' => 'staff', 'branch' => null];
            foreach ($exits as $i => $x) {
                DB::table('workflow_exits')->insert($x + ['stage_id' => $id, 'confirm' => null, 'position' => $i, 'created_at' => $now, 'updated_at' => $now]);
            }
        }
    }

    public function down(): void
    {
        $ids = DB::table('workflow_stages')->where('name', self::NAME)->pluck('id');
        foreach (DB::table('workflow_stages')->whereIn('id', $ids)->get() as $s) {
            DB::table('workflow_exits')->where('stage_id', $s->id)->orWhere('to_stage_id', $s->id)->delete();
            DB::table('offer_positions')->where('stage_id', $s->id)->delete();
            DB::table('workflow_stages')->where('id', $s->id)->delete();
            DB::table('workflow_stages')->where('block_id', $s->block_id)->where('position', '>', $s->position)->decrement('position');
        }
        Schema::table('offers', function (Blueprint $t) {
            $t->dropColumn('new_price_at');
        });
    }
};
