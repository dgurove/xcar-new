<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Просьбы менеджеру в чате (`Chats\Needs`, 11.12.2026): напоминание помечено, что оно просит (`ask` = `need:…`), и когда это
 * сделано (`need_done_at`) — иначе «Нужно заполнить покупателя» висело, хотя покупателя уже заполнили за менеджера.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chat_messages', function (Blueprint $table) {
            $table->string('ask', 40)->nullable()->change();
            $table->timestamp('need_done_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('chat_messages', function (Blueprint $table) {
            $table->dropColumn('need_done_at');
        });
    }
};
