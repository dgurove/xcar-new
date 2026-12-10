<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Вводная закупки (10.12.2026, владелец: «при первом заходе красивой анимацией показать, что появился новый раздел оптовых
 * закупок, просим проставить оценки»): `users.purchase_intro` — номер закупки, вводную которой человек уже видел. Новая
 * закупка — номер больше, вводная снова.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->unsignedInteger('purchase_intro')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('purchase_intro'));
    }
};
