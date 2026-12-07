<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Откуда НДС поставщика словами (07.12.2026, владелец: «писать, судя по такому-то источнику с НДС или без»): у источника `owner`
 * — тип собственника («Описание лота на Мигторге: собственник ЮЛ»), его показывает переспрос при передаче в сделку.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('offers', function (Blueprint $t) {
            $t->string('supplier_vat_note', 200)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('offers', function (Blueprint $t) {
            $t->dropColumn('supplier_vat_note');
        });
    }
};
