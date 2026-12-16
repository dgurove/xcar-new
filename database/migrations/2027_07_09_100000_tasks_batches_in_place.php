<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Пачки на месте (16.12.2026, владелец: «Во вкладках» — «неудобно и непонятно»; «у Андрея 1 вознаграждение, а во вкладке 53»):
 * «Назначить вознаграждение» — пачкой на всю вкладку, прежние задачи по одной сделке (`deal:*:gap:commission`) — сняты молча;
 * «Завести из писем» больше не задача (с 14.12 неуверенное — «Неразобранное») — снята, строки «Кто что делает» нет.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('tasks')->whereNull('done_at')->where(fn ($q) => $q->where('kind', 'batch_mail')
            ->orWhere(fn ($w) => $w->where('origin', 'system')->where('key', 'like', 'deal:%:gap:commission')))
            ->update(['done_at' => now(), 'outcome' => 'moot', 'done_by' => null]);
        DB::table('task_owners')->where('kind', 'batch_mail')->delete();
    }

    public function down(): void {}
};
