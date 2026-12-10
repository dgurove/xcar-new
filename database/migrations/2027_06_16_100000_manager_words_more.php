<?php

use App\Workflow\Presets\ManagerWords;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Тексты маршрута менеджеру без «вы», второй проход (10.12.2026, владелец: «все сообщения с глаголами на „Вы“ переписать»):
 * этапы, блоки и открытые дела, только строки, равные `ManagerWords` (на проде — «назовите день», «подпишите…, оплатите…»).
 * Поправленное в редакторе руками не трогаем; закрытые дела — история.
 */
return new class extends Migration
{
    public function up(): void
    {
        $n = 0;
        foreach (ManagerWords::TITLES as $old => $new) {
            $n += DB::table('workflow_stages')->where('ask_title', $old)->update(['ask_title' => $new]);
            $n += DB::table('requirements')->whereNull('done_at')->where('title', $old)->update(['title' => $new]);
        }
        foreach (ManagerWords::TEXTS as $old => $new) {
            $n += DB::table('workflow_stages')->where('ask_text', $old)->update(['ask_text' => $new]);
            $n += DB::table('workflow_blocks')->where('text', $old)->update(['text' => $new]);
            $n += DB::table('requirements')->whereNull('done_at')->where('text', $old)->update(['text' => $new]);
        }
        echo "  тексты менеджеру: {$n} строк\n";
    }

    public function down(): void
    {
        // Назад «вы» не возвращаем.
    }
};
