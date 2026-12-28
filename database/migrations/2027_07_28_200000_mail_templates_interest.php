<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Доп. запрос в письме «Выражаем интерес…» (28.12.2026, владелец: «тут многое неактуально при проявлении интереса», «комплектность и
 * подмены вверх», «включи по умолчанию, с возможностью отключить»): `interest` — `list` в списке письма, `on` — ещё и отмечен
 * сразу, пусто — только в обычном доп. запросе.
 */
return new class extends Migration
{
    private const FIRST = 'Комплектность и подмены';

    public function up(): void
    {
        Schema::table('mail_templates', fn (Blueprint $t) => $t->string('interest', 8)->nullable());

        $requests = fn () => DB::table('mail_templates')->where('scope', 'offers')->where('kind', 'request');
        if (! $requests()->where('name', self::FIRST)->exists()) {
            DB::table('mail_templates')->insert(['name' => self::FIRST, 'scope' => 'offers', 'kind' => 'request', 'created_at' => now(), 'updated_at' => now(),
                'body' => 'сообщить о полной комплектности и отсутствии подмен согласно акту приёма-передачи на стоянку']);
        }
        $requests()->whereNotIn('name', ['Справка о закрытии лизинга', 'Контакты филиала для вывоза', 'Готовность ДКП', 'Снять залог', 'Ограничения рег. действий', 'Подписание в городе', 'Подтвердить оплату'])
            ->update(['interest' => 'list']);
        $requests()->where('name', self::FIRST)->update(['interest' => 'on']);

        $ids = $requests()->orderByRaw('(name = ?) desc', [self::FIRST])->orderByRaw('position nulls last')->orderBy('id')->pluck('id');
        foreach ($ids as $i => $id) {
            DB::table('mail_templates')->where('id', $id)->update(['position' => $i + 1]);
        }
    }

    public function down(): void
    {
        Schema::table('mail_templates', fn (Blueprint $t) => $t->dropColumn('interest'));
    }
};
