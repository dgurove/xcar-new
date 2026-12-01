<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Время поставщика покупателю не подходит (01.12.2026, владелец: «Альфа ответила „на 13:00 занято, можем в 14:00“ — спросить
 * менеджера; нет — пишем, чтобы предложили другое»): `deals.signing_declined` — какие времена отклонил менеджер
 * (`DeclineSigningSlots`); письмо — `Template::otherTime` (`SendSigningLetter`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deals', fn (Blueprint $t) => $t->jsonb('signing_declined')->nullable());
    }

    public function down(): void
    {
        Schema::table('deals', fn (Blueprint $t) => $t->dropColumn('signing_declined'));
    }
};
