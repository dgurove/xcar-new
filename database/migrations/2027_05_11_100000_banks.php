<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Справочник БИК ЦБ (ED807, 30.11.2026, распознавание карточки организации): по БИК — название банка и корр. счёт без запросов
 * наружу на каждый файл. Пополняет `banks:import` раз в сутки (`Billing\Requisites\Banks`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('banks', function (Blueprint $t) {
            $t->string('bik', 9)->primary();
            $t->string('name', 200);
            $t->string('corr_account', 20)->nullable();
            $t->string('city', 100)->nullable();
            $t->timestamp('updated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('banks');
    }
};
