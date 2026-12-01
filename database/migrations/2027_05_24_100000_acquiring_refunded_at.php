<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Когда вернули деньги по ссылке — для ежедневного реестра возвратов бухгалтеру (`Billing\Registry\DailyRegistry`, 02.12.2026). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('billing_acquiring_payments', fn (Blueprint $t) => $t->timestamp('refunded_at')->nullable()->after('refunded'));
    }

    public function down(): void
    {
        Schema::table('billing_acquiring_payments', fn (Blueprint $t) => $t->dropColumn('refunded_at'));
    }
};
