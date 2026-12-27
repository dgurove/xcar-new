<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Один ответственный (27.12.2026, владелец): письма и ответы поставщиков, доп. просьбы, договоры — Алине, бумаги — Лизе («Документы
 * поставщику» — своим видом, у Альфы и Т-Страхования — как письма), «Разобрать письма» — Кате. Люди — по нынешней раскладке, а не по
 * именам. Строки видов, что больше не задачи (`Kind::DROPPED`), — убрать. Акт вывоза — задача, только когда акт прислали
 * (`PickupLetters::actArrived`): прежние «отправить акт» без акта сняты молча.
 */
return new class extends Migration
{
    public function up(): void
    {
        $of = fn (string $kind) => (json_decode((string) DB::table('task_owners')->where('kind', $kind)->whereNull('vendor_id')->value('user_ids'), true) ?: [null])[0];
        $set = function (string $kind, ?int $who, ?int $vendor = null) {
            if ($who) {
                DB::table('task_owners')->updateOrInsert(['kind' => $kind, 'vendor_id' => $vendor], ['user_ids' => json_encode([$who]), 'created_at' => now(), 'updated_at' => now()]);
            }
        };
        [$alina, $liza, $katya] = [$of('requisites'), $of('contact'), $of('pickup_assign')];
        foreach (['letter', 'reply', 'extra', 'contract'] as $kind) {
            $set($kind, $alina);
        }
        $set('docs', $liza);
        $set('unsorted', $katya);
        foreach (DB::table('task_owners')->where('kind', 'letter')->whereNotNull('vendor_id')->get() as $row) {
            $set('docs', (json_decode($row->user_ids, true) ?: [null])[0], (int) $row->vendor_id);
        }
        // Остальные строки на двоих — первый.
        foreach (DB::table('task_owners')->whereRaw('jsonb_array_length(user_ids) > 1')->get() as $row) {
            DB::table('task_owners')->where('id', $row->id)->update(['user_ids' => json_encode([json_decode($row->user_ids, true)[0]])]);
        }
        DB::table('task_owners')->whereIn('kind', ['payout', 'manager_payout', 'request', 'batch_unpriced', 'batch_estimates', 'batch_priced',
            'batch_done', 'batch_gallery', 'batch_auction'])->delete();
        DB::table('tasks')->whereNull('done_at')->where('origin', 'system')->where('key', 'like', 'deal:%:letter-pickup:act')
            ->update(['done_at' => now(), 'outcome' => 'moot', 'done_by' => null]);
    }

    public function down(): void {}
};
