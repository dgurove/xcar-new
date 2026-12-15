<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Галка доп. запроса — проверка до решения (15.12.2026, Sitrak C7H 7806/046/03674/26: «Просьба записать на подписание документов
 * в Москве перед принятием решения» по оплаченной машине; владелец: «он прав»). Хвост «перед принятием решения» — только когда все
 * отмеченные галки такие (ПТС, лизинг, фото, осмотр); подписание, вывоз, ДКП, залог и оплата говорят, что решение уже принято.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mail_templates', function (Blueprint $table) {
            $table->boolean('before_decision')->default(false);
        });
        DB::table('mail_templates')->where('kind', 'request')
            ->whereIn('name', ['Запросить ПТС', 'Справка о закрытии лизинга', 'Доп. фото с приёма', 'Согласовать осмотр'])
            ->update(['before_decision' => true]);
    }

    public function down(): void
    {
        Schema::table('mail_templates', function (Blueprint $table) {
            $table->dropColumn('before_decision');
        });
    }
};
