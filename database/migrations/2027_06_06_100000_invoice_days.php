<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Номер счёта ПРАЙМ и Р.О.С. — по дате, как у договоров (04.12.2026, владелец: «с праймом единая система — если 3 счёта по прайму
 * выставили в этот же день, то по росу не первый, а четвёртый»): «ГГГГММДД-NN», очередь дня одна на обоих. `invoice_days` — счётчик
 * дня (`Billing\Numbering::dated`), своя от договоров (`contract_days`). Выставленные счета не меняются.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoice_days', function (Blueprint $table) {
            $table->date('day')->primary();
            $table->unsignedInteger('last');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_days');
    }
};
