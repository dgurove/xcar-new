<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Поделиться» покупателю менеджера — галкой у человека (17.12.2026, владелец по Давиду Зайцева: «виден VIN и доступен шеринг,
 * закупочные и заявленные нигде, только продажные»): ставят менеджер в «Что видит» и админ в CRM (`User::canShare`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->boolean('buyer_share')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->dropColumn('buyer_share');
        });
    }
};
