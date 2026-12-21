<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Анкеты и QR стоянки (21.12.2026, владелец): на заявку на приём страховой сразу уходит ссылка для собственника, на
 * «продано» — для покупателя; оба получают пропуск с QR. Вендору — не «выдача по QR» галкой, а с какого момента анкеты
 * включены (`qr_since`): на прежние заявки и продажи не отвечаем, проданные до включения выдаются как раньше. Альфам —
 * сразу, временем выкладки. Пропуск — двух видов (`kind`: сдача и получение), у сдачи ещё водитель.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vendors', function (Blueprint $table) {
            $table->timestamp('qr_since')->nullable();
        });
        DB::table('vendors')->where('release_by_qr', true)->update(['qr_since' => now()]);
        DB::table('vendors')->whereIn('name', ['АльфаСтрахование', 'АльфаСтрахование Москва', 'АльфаСтрахование СПб'])->whereNull('qr_since')->update(['qr_since' => now()]);
        // `release_by_qr` больше не читается; снимем следующей выкладкой — старый код до переключения ещё ходит в него.

        Schema::table('park_passes', function (Blueprint $table) {
            $table->string('kind', 8)->default('release');
            $table->string('driver_name', 160)->nullable();
            $table->string('driver_phone', 20)->nullable();
        });

        Schema::table('park_vehicles', function (Blueprint $table) {
            $table->string('dropoff_code', 20)->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('vendors', function (Blueprint $table) {
            $table->dropColumn('qr_since');
        });
        Schema::table('park_passes', function (Blueprint $table) {
            $table->dropColumn(['kind', 'driver_name', 'driver_phone']);
        });
        Schema::table('park_vehicles', function (Blueprint $table) {
            $table->dropUnique(['dropoff_code']);
            $table->dropColumn('dropoff_code');
        });
    }
};
