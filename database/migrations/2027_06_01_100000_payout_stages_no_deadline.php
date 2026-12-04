<?php

use App\Workflow\Stage;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Нашей оплате поставщику срока нет (04.12.2026, владелец: «не надо писать, что у нас на это три дня, из-за этого куча просрочек;
 * сколько прошло с оплаты»): этапам `Stage::paysOut` («Оплата поставщику», «… в гараж», «Перевод поставщику») срок снимается,
 * у сделок на них — срок, напоминание и «просрочено». В «Историю» не пишем — сделок десятки, а смысл один.
 */
return new class extends Migration
{
    public function up(): void
    {
        $ids = Stage::query()->get()->filter->paysOut()->pluck('id')->all();
        if ($ids === []) {
            return;
        }
        DB::table('workflow_stages')->whereIn('id', $ids)->update(['limit_minutes' => null, 'limit_workdays' => false]);
        DB::table('offer_positions')->whereIn('stage_id', $ids)->update(['deadline_at' => null, 'reminded_at' => null, 'overdue_at' => null]);
        DB::table('requirements')->whereIn('stage_id', $ids)->whereNull('done_at')->update(['due_at' => null]);
    }

    public function down(): void {}
};
