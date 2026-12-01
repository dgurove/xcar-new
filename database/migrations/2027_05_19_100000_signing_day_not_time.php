<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Подписание у Альфы (01.12.2026, владелец: «сначала спрашиваем у менеджера дату, потом страховую — есть ли в этот день время, потом
 * говорим менеджеру время»): шаг «Время подписания» просит день, а не дату и время (`Presets\Alfa`).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('workflow_stages')->where('name', 'Время подписания')->where('ask_title', 'Когда покупатель сможет подписать договор?')
            ->update(['ask_title' => 'В какой день покупатель сможет подписать договор?', 'updated_at' => now()]);
        DB::table('workflow_stages')->where('name', 'Время подписания')->where('ask_text', 'Договор готов — нужны дата и время, запишем у поставщика')
            ->update(['ask_text' => 'Договор готов — назовите день, время спросим у поставщика', 'updated_at' => now()]);
    }

    public function down(): void {}
};
