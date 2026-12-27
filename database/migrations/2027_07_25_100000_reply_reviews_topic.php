<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Письма поставщиков по теме (27.12.2026, `Offers\LetterTopic`): тему, что поправил сотрудник («Это про другое…»), — на разборе письма.
 * Кому какая тема (владелец: «по теме, на троих»): отказ и цена — кто выбирает подтверждения (Андрей), вывоз — кто показывает контакты
 * (Лиза), остальное — Алина; исключения «ответы Альфы и Т-Страхования — Андрей» сняты: закрывала их Алина. Люди — по нынешней раскладке.
 * Открытые задачи по письмам сменили ключ (`reply:<тема>`) — прежние сняты молча, сверка заведёт их по теме.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reply_reviews', function (Blueprint $t) {
            $t->string('topic', 16)->nullable();
            $t->foreignId('topic_by')->nullable()->constrained('users')->nullOnDelete();
        });
        $of = fn (string $kind) => DB::table('task_owners')->where('kind', $kind)->whereNull('vendor_id')->value('user_ids');
        foreach (['letter_decide' => $of('batch_bids'), 'letter_pickup' => $of('contact')] as $kind => $who) {
            $who && DB::table('task_owners')->updateOrInsert(['kind' => $kind, 'vendor_id' => null], ['user_ids' => $who, 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('task_owners')->where('kind', 'reply')->whereNotNull('vendor_id')->delete();
        DB::table('tasks')->whereNull('done_at')->where('origin', 'system')->where('key', 'like', 'deal:%:reply:%')
            ->update(['done_at' => now(), 'outcome' => 'moot', 'done_by' => null]);
    }

    public function down(): void
    {
        Schema::table('reply_reviews', function (Blueprint $t) {
            $t->dropConstrainedForeignId('topic_by');
            $t->dropColumn('topic');
        });
    }
};
