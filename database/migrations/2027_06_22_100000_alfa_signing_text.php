<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Шаг «Подписание» у Альфы (11.12.2026): «в назначенное время» — неправда, когда подписание не в Москве (без записи, в рабочее время).
 * Заголовок шага и так говорит, когда («по записи на …» / «в г. …, в рабочее время без записи»). Только где текст — прежний из пресета.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('workflow_stages')->where('name', 'Подписание')
            ->where('ask_text', 'Покупатель подписывает договор у поставщика в назначенное время')
            ->update(['ask_text' => 'Покупатель подписывает договор у поставщика']);
    }

    public function down(): void
    {
        DB::table('workflow_stages')->where('name', 'Подписание')
            ->where('ask_text', 'Покупатель подписывает договор у поставщика')
            ->update(['ask_text' => 'Покупатель подписывает договор у поставщика в назначенное время']);
    }
};
