<?php

use App\Workflow\Presets\ManagerWords;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Тексты шагов без тире (11.12.2026, владелец: «тире это нейрослоп, ищи где ещё»): этапы, блоки и открытые дела, только строки,
 * равные `ManagerWords::UNDASH` (как с «вы», `2027_06_16_100000_manager_words_more`). Поправленное руками не трогаем; закрытые дела — история.
 */
return new class extends Migration
{
    public function up(): void
    {
        $n = 0;
        foreach (ManagerWords::UNDASH as $old => $new) {
            $n += DB::table('workflow_stages')->where('ask_text', $old)->update(['ask_text' => $new]);
            $n += DB::table('workflow_blocks')->where('text', $old)->update(['text' => $new]);
            $n += DB::table('requirements')->whereNull('done_at')->where('text', $old)->update(['text' => $new]);
        }
        echo "  тексты шагов без тире: {$n} строк\n";
    }

    public function down(): void
    {
        // Тире назад не возвращаем.
    }
};
