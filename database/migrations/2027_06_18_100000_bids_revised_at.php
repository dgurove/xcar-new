<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Когда менеджер сам поменял своё подтверждение (11.12.2026, «Новые» во вкладке «Есть подтверждения»): правка цены или вида
 * (`ReviseBid`, админам — «как о новом подтверждении») и согласие на контрпредложение (`AnswerCounter`). Время подтверждения
 * при этом прежнее, а для админа это новость — «Новые» берут и его.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bids', fn (Blueprint $t) => $t->timestamp('revised_at')->nullable());
    }

    public function down(): void
    {
        Schema::table('bids', fn (Blueprint $t) => $t->dropColumn('revised_at'));
    }
};
