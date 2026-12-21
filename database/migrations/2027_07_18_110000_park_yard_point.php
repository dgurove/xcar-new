<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Точка парковки на карте (21.12.2026, владелец: «Маршрут в картах» с выбором Яндекс, 2ГИС, Google, Apple): по адресу
 * вроде «МКАД 106 км, внешняя сторона» карты ведут не туда — у парковки своя точка, вписывают в форме парковки. Пусто — по адресу.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('park_yards', function (Blueprint $table) {
            $table->decimal('lat', 9, 6)->nullable();
            $table->decimal('lng', 9, 6)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('park_yards', function (Blueprint $table) {
            $table->dropColumn(['lat', 'lng']);
        });
    }
};
