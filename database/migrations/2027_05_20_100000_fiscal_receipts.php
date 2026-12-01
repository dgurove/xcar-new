<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Чеки 54-ФЗ своей кассой (01.12.2026, владелец: СБП напрямую через «Плати QR» Сбера, «оплачена на год цифровая онлайн-касса
 * Эвотор»): Сбер чеков не бьёт, ЮKassa бьёт свои сама. Строка — один документ кассы: приход по оплате или возврат прихода.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_receipts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('attempt_id')->constrained('billing_acquiring_payments')->cascadeOnDelete();
            $t->string('operation', 12);                                   // sell | sell_refund
            $t->decimal('amount', 12, 2);
            $t->string('external_id', 64)->unique();                       // наш id документа у кассы: повтор не пробьёт второй
            $t->string('uuid', 128)->nullable();                           // id документа у Эвотора
            $t->string('status', 8)->default('new');                       // new | wait | done | fail
            $t->string('error', 255)->nullable();
            $t->jsonb('payload')->nullable();                              // фискальные данные чека
            $t->timestamps();
            $t->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_receipts');
    }
};
