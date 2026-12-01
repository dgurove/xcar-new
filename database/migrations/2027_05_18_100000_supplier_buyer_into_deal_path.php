<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Аукцион — свойство сделки (01.12.2026, владелец по 770985/2026: «та же самая сделка, просто менеджером выступает Совком»): шаг
 * «Запрос покупателя у поставщика» стоит в сделке (`SellToOutsideBuyer::open`), и «Поставщик назвал покупателя» ведёт на обычный
 * путь сделки — «Забрать автомобиль», — а не в прежние «Оформление сделки с покупателем поставщика» и «Передачу». Путь сделки
 * (`Workflow\Path::ladder`) идёт по этому выходу: впереди видны получение, оплата, договор, расчёт с поставщиком.
 */
return new class extends Migration
{
    public function up(): void
    {
        $asks = DB::table('workflow_stages')->where('name', 'Запрос покупателя у поставщика')->get(['id', 'workflow_id', 'block_id']);
        foreach ($asks as $ask) {
            $pickup = DB::table('workflow_stages')->where('workflow_id', $ask->workflow_id)->where('name', 'Забрать автомобиль')->value('id');
            if ($pickup) {
                DB::table('workflow_exits')->where('stage_id', $ask->id)->where('label', 'Поставщик назвал покупателя')->update(['to_stage_id' => $pickup, 'updated_at' => now()]);
            }
            // Прежние шаги после него больше не нужны (на проде на них не стояло ни одной машины, 01.12.2026).
            $old = DB::table('workflow_stages')->where('workflow_id', $ask->workflow_id)
                ->whereIn('name', ['Оформление сделки с покупателем поставщика', 'Передача автомобиля покупателю поставщика'])->pluck('id');
            $used = DB::table('offer_positions')->whereIn('stage_id', $old)->exists() || DB::table('deals')->whereIn('shadow_stage_id', $old)->exists();
            if ($old->isNotEmpty() && ! $used) {
                DB::table('workflow_exits')->whereIn('to_stage_id', $old)->delete();
                DB::table('workflow_stages')->whereIn('id', $old)->delete();
            }
            // Блок «Покупатель от поставщика» — перед «Получением»: лестница пути не идёт в блок, что стоит раньше текущего
            // (`Path::ladder`), и с него впереди было пусто.
            $pickupBlock = DB::table('workflow_stages')->where('id', $pickup)->value('block_id');
            $at = $pickupBlock ? DB::table('workflow_blocks')->where('id', $pickupBlock)->value('position') : null;
            $was = DB::table('workflow_blocks')->where('id', $ask->block_id)->value('position');
            if ($at !== null && $was > $at) {
                DB::table('workflow_blocks')->where('workflow_id', $ask->workflow_id)->where('position', '>=', $at)->where('position', '<', $was)->increment('position');
                DB::table('workflow_blocks')->where('id', $ask->block_id)->update(['position' => $at]);
            }
            DB::table('workflow_blocks')->where('id', $ask->block_id)->where('text', 'like', 'Срок истёк%')
                ->update(['text' => 'Покупателя называет поставщик: свой или с аукциона', 'updated_at' => now()]);
        }
    }

    public function down(): void {}
};
