<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Файл чата сделки — в сделку (10.12.2026, владелец: менеджер прислал паспорт фотками в чат, сотрудник качал и грузил руками):
 * чем файл лёг в сделку (`Chats\Actions\FileToDeal`: passport, reg, card, contract, payment) и когда — плашка «Паспорт в сделке»
 * на фото и «Уже в сделке» при повторе.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chat_files', function (Blueprint $t) {
            $t->string('deal_as', 12)->nullable();
            $t->timestamp('deal_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('chat_files', function (Blueprint $t) {
            $t->dropColumn(['deal_as', 'deal_at']);
        });
    }
};
