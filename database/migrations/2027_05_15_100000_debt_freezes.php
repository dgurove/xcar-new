<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Заморозка доступа менеджера за долг по сделке (01.12.2026, владелец: «накопилось очень много долгов… пока вручную»;
 * `Offers\Debts`). Строка — одна сделка и что от него ждём (`key`, отпечаток ожидания `anchor`): пока по сделке ждём именно
 * этого, аккаунт заморожен. Сделал — снимается сама (`lift_reason` `done`), сделка закрыта — `closed`, снял поставивший админ —
 * `admin`. На сделку и вид ожидания — одна открытая.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('debt_freezes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('manager_id')->constrained('users')->cascadeOnDelete();
            $t->foreignId('deal_id')->constrained()->cascadeOnDelete();
            $t->foreignId('offer_id')->constrained()->cascadeOnDelete();
            $t->string('key', 16);
            $t->string('anchor', 64);
            $t->string('task', 200);
            $t->timestamp('waiting_since')->nullable();
            $t->foreignId('frozen_by')->constrained('users')->cascadeOnDelete();
            $t->timestamp('frozen_at');
            $t->timestamp('lifted_at')->nullable();
            $t->foreignId('lifted_by')->nullable()->constrained('users')->nullOnDelete();
            $t->string('lift_reason', 12)->nullable();
            $t->timestamps();
            $t->index(['manager_id', 'lifted_at']);
        });
        DB::statement('create unique index debt_freezes_one_open on debt_freezes (deal_id, key) where lifted_at is null');
    }

    public function down(): void
    {
        Schema::dropIfExists('debt_freezes');
    }
};
